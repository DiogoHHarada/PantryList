DELIMITER $$
CREATE TABLE IF NOT EXISTS wp_pl_historico (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			item_id BIGINT UNSIGNED NOT NULL,
			usuario_id BIGINT UNSIGNED NOT NULL,
			qtd_anterior INT NULL,
			qtd_nova INT NOT NULL,
			alterado_em DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY item_data (item_id, alterado_em),
			KEY usuario_data (usuario_id, alterado_em)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci$$
ALTER TABLE wp_posts ADD INDEX IF NOT EXISTS pl_tipo_autor (post_type, post_author, post_status)$$
DROP PROCEDURE IF EXISTS pl_resumo_painel$$
CREATE PROCEDURE pl_resumo_painel(IN p_usuario BIGINT UNSIGNED, IN p_hoje DATE)
			READS SQL DATA SQL SECURITY INVOKER
			COMMENT 'PantryList: números do painel inicial (vencidos, vencendo, em falta, baixo estoque)'
			BEGIN
				SELECT
					COALESCE(SUM(qtd > 0 AND tem_validade AND validade < p_hoje), 0) AS vencidos,
					COALESCE(SUM(qtd > 0 AND tem_validade AND validade BETWEEN p_hoje AND p_hoje + INTERVAL 5 DAY), 0) AS vencendo,
					COALESCE(SUM(qtd <= 0), 0) AS sem,
					COALESCE(SUM(qtd > 0 AND qtd <= minimo), 0) AS baixo,
					COUNT(*) AS itens
				FROM (
					SELECT CAST(IF(q.meta_value REGEXP '^-?[0-9]+$', q.meta_value, '0') AS SIGNED) AS qtd,
						CAST(IF(m.meta_value REGEXP '^-?[0-9]+$', m.meta_value, '0') AS SIGNED) AS minimo,
						COALESCE(v.meta_value, '') REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' AS tem_validade,
						v.meta_value AS validade
					FROM wp_posts p
					LEFT JOIN wp_postmeta q ON q.post_id = p.ID AND q.meta_key = 'quantidade'
					LEFT JOIN wp_postmeta m ON m.post_id = p.ID AND m.meta_key = 'estoque_minimo'
					LEFT JOIN wp_postmeta v ON v.post_id = p.ID AND v.meta_key = 'validade'
					WHERE p.post_type = 'pl_item' AND p.post_author = p_usuario AND p.post_status = 'publish'
				) AS itens;
			END$$
DROP PROCEDURE IF EXISTS pl_historico_item$$
CREATE PROCEDURE pl_historico_item(IN p_usuario BIGINT UNSIGNED, IN p_item BIGINT UNSIGNED, IN p_limite INT)
			READS SQL DATA SQL SECURITY INVOKER
			COMMENT 'PantryList: últimas mudanças de quantidade de um item do usuário'
			BEGIN
				SELECT h.qtd_anterior, h.qtd_nova, h.alterado_em
				FROM wp_pl_historico h
				JOIN wp_posts p ON p.ID = h.item_id AND p.post_author = p_usuario AND p.post_type = 'pl_item'
				WHERE h.item_id = p_item
				ORDER BY h.alterado_em DESC, h.id DESC
				LIMIT p_limite;
			END$$
DROP PROCEDURE IF EXISTS pl_enviar_ao_estoque$$
CREATE PROCEDURE pl_enviar_ao_estoque(IN p_usuario BIGINT UNSIGNED, IN p_hoje DATE, IN p_historico TINYINT)
			MODIFIES SQL DATA SQL SECURITY INVOKER
			COMMENT 'PantryList: soma os itens comprados ao estoque (transação única)'
			BEGIN
				DECLARE v_linhas INT DEFAULT 0;
				DECLARE EXIT HANDLER FOR SQLEXCEPTION
				BEGIN
					ROLLBACK;
					DROP TEMPORARY TABLE IF EXISTS pl_tmp_compra, pl_tmp_soma;
					RESIGNAL;
				END;

				DROP TEMPORARY TABLE IF EXISTS pl_tmp_compra, pl_tmp_soma;
				START TRANSACTION;

				-- Bloqueia a lista do usuário: um segundo pedido simultâneo espera este terminar.
				SELECT COUNT(*) INTO v_linhas FROM wp_posts
				WHERE post_type = 'pl_compra' AND post_author = p_usuario AND post_status = 'publish'
				FOR UPDATE;

				-- 1. Comprados (marcados) e o item do estoque de mesmo nome (o que vence antes).
				CREATE TEMPORARY TABLE pl_tmp_compra AS
				SELECT c.ID AS compra_id, c.post_title AS nome,
					GREATEST(1, CAST(IF(q.meta_value REGEXP '^-?[0-9]+$', q.meta_value, '1') AS SIGNED)) AS qtd,
					(SELECT i.ID FROM wp_posts i
						LEFT JOIN wp_postmeta iv ON iv.post_id = i.ID AND iv.meta_key = 'validade'
						WHERE i.post_type = 'pl_item' AND i.post_author = p_usuario AND i.post_status = 'publish'
							AND TRIM(REGEXP_REPLACE(LOWER(i.post_title), '[^\\p{L}\\p{N}]+', ' ')) = TRIM(REGEXP_REPLACE(LOWER(c.post_title), '[^\\p{L}\\p{N}]+', ' '))
						ORDER BY NOT (COALESCE(iv.meta_value, '') REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'), iv.meta_value, i.post_title, i.ID
						LIMIT 1) AS item_id
				FROM wp_posts c
				JOIN wp_postmeta f ON f.post_id = c.ID AND f.meta_key = 'feito' AND f.meta_value = '1'
				LEFT JOIN wp_postmeta q ON q.post_id = c.ID AND q.meta_key = 'qtd'
				WHERE c.post_type = 'pl_compra' AND c.post_author = p_usuario AND c.post_status = 'publish';

				-- 2. Nova quantidade de cada item: vencido ou em falta recomeça do zero.
				CREATE TEMPORARY TABLE pl_tmp_soma AS
				SELECT item_id, qtd_antes, vencido,
					IF(vencido, 0, GREATEST(0, qtd_antes)) + comprado AS qtd_nova
				FROM (
					SELECT t.item_id, SUM(t.qtd) AS comprado,
						CAST(IF(MAX(q.meta_value) REGEXP '^-?[0-9]+$', MAX(q.meta_value), '0') AS SIGNED) AS qtd_antes,
						(COALESCE(MAX(v.meta_value), '') REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' AND MAX(v.meta_value) < p_hoje)
							OR CAST(IF(MAX(q.meta_value) REGEXP '^-?[0-9]+$', MAX(q.meta_value), '0') AS SIGNED) <= 0 AS vencido
					FROM pl_tmp_compra t
					LEFT JOIN wp_postmeta q ON q.post_id = t.item_id AND q.meta_key = 'quantidade'
					LEFT JOIN wp_postmeta v ON v.post_id = t.item_id AND v.meta_key = 'validade'
					WHERE t.item_id IS NOT NULL
					GROUP BY t.item_id
				) AS s;

				-- 3. Grava quantidade, data de compra e (se vencido) apaga a validade antiga.
				UPDATE wp_postmeta m JOIN pl_tmp_soma s ON m.post_id = s.item_id AND m.meta_key = 'quantidade'
				SET m.meta_value = s.qtd_nova;
				INSERT INTO wp_postmeta (post_id, meta_key, meta_value)
				SELECT s.item_id, 'quantidade', s.qtd_nova FROM pl_tmp_soma s
				WHERE NOT EXISTS (SELECT 1 FROM wp_postmeta m WHERE m.post_id = s.item_id AND m.meta_key = 'quantidade');
				UPDATE wp_postmeta m JOIN pl_tmp_soma s ON m.post_id = s.item_id AND m.meta_key = 'data_compra'
				SET m.meta_value = DATE_FORMAT(p_hoje, '%Y-%m-%d');
				INSERT INTO wp_postmeta (post_id, meta_key, meta_value)
				SELECT s.item_id, 'data_compra', DATE_FORMAT(p_hoje, '%Y-%m-%d') FROM pl_tmp_soma s
				WHERE NOT EXISTS (SELECT 1 FROM wp_postmeta m WHERE m.post_id = s.item_id AND m.meta_key = 'data_compra');
				UPDATE wp_postmeta m JOIN pl_tmp_soma s ON m.post_id = s.item_id AND m.meta_key = 'validade'
				SET m.meta_value = '' WHERE s.vencido;

				-- Sem gatilhos instalados, o próprio procedimento registra o histórico.
				IF p_historico THEN
					INSERT INTO wp_pl_historico (item_id, usuario_id, qtd_anterior, qtd_nova, alterado_em)
					SELECT item_id, p_usuario, qtd_antes, qtd_nova, UTC_TIMESTAMP() FROM pl_tmp_soma
					WHERE qtd_antes <> qtd_nova;
				END IF;

				-- 4. Tira da lista os itens que foram para o estoque (os sem cadastro continuam marcados).
				DELETE m FROM wp_postmeta m JOIN pl_tmp_compra t ON m.post_id = t.compra_id WHERE t.item_id IS NOT NULL;
				DELETE c FROM wp_posts c JOIN pl_tmp_compra t ON c.ID = t.compra_id WHERE t.item_id IS NOT NULL;

				COMMIT;
				SELECT compra_id, nome, item_id FROM pl_tmp_compra ORDER BY compra_id;
				DROP TEMPORARY TABLE IF EXISTS pl_tmp_compra, pl_tmp_soma;
			END$$
DROP TRIGGER IF EXISTS pl_trg_historico_insere$$
CREATE TRIGGER pl_trg_historico_insere AFTER INSERT ON wp_postmeta FOR EACH ROW
			BEGIN
				IF NEW.meta_key = 'quantidade' THEN
					INSERT INTO wp_pl_historico (item_id, usuario_id, qtd_anterior, qtd_nova, alterado_em)
			SELECT p.ID, p.post_author, NULL, CAST(IF(NEW.meta_value REGEXP '^-?[0-9]+$', NEW.meta_value, '0') AS SIGNED), UTC_TIMESTAMP()
			FROM wp_posts p WHERE p.ID = NEW.post_id AND p.post_type = 'pl_item';
				END IF;
			END$$
DROP TRIGGER IF EXISTS pl_trg_historico_altera$$
CREATE TRIGGER pl_trg_historico_altera AFTER UPDATE ON wp_postmeta FOR EACH ROW
			BEGIN
				IF NEW.meta_key = 'quantidade' AND NOT (OLD.meta_value <=> NEW.meta_value) THEN
					INSERT INTO wp_pl_historico (item_id, usuario_id, qtd_anterior, qtd_nova, alterado_em)
			SELECT p.ID, p.post_author, CAST(IF(OLD.meta_value REGEXP '^-?[0-9]+$', OLD.meta_value, '0') AS SIGNED), CAST(IF(NEW.meta_value REGEXP '^-?[0-9]+$', NEW.meta_value, '0') AS SIGNED), UTC_TIMESTAMP()
			FROM wp_posts p WHERE p.ID = NEW.post_id AND p.post_type = 'pl_item';
				END IF;
			END$$
DROP TRIGGER IF EXISTS pl_trg_historico_limpa$$
CREATE TRIGGER pl_trg_historico_limpa AFTER DELETE ON wp_posts FOR EACH ROW
			BEGIN
				IF OLD.post_type = 'pl_item' THEN
					DELETE FROM wp_pl_historico WHERE item_id = OLD.ID;
				END IF;
			END$$
DROP TRIGGER IF EXISTS pl_trg_limite_lista$$
CREATE TRIGGER pl_trg_limite_lista BEFORE INSERT ON wp_posts FOR EACH ROW
			BEGIN
				IF NEW.post_type = 'pl_compra' AND (
					SELECT COUNT(*) FROM wp_posts
					WHERE post_type = 'pl_compra' AND post_author = NEW.post_author AND post_status = 'publish'
				) >= 200 THEN
					SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PantryList: a lista de compras chegou ao limite de 200 itens.';
				END IF;
			END$$
DELIMITER ;
