<?php
// Snippet #14 do plugin Code Snippets: "PantryList · 10 Banco de dados (histórico, procedimentos, gatilhos)" (tabela wp_snippets, coluna code).

/**
 * PantryList · 10 Banco de dados: tabela de histórico, índice, procedimentos armazenados, gatilhos e transações.
 *
 * - Tabela {prefixo}pl_historico: cada mudança na quantidade de um item (anterior, nova, data em UTC).
 * - Índices da tabela: item_data (histórico de um item, já em ordem de data) e usuario_data (relatórios
 *   por usuário). Em wp_posts não foi criado índice: o type_status_author do WordPress já atende
 *   "itens (ou lista) do usuário X publicados" (conferido com EXPLAIN).
 * - Procedimentos: pl_resumo_painel (números do painel), pl_historico_item (últimas mudanças de um item) e
 *   pl_enviar_ao_estoque (soma os comprados ao estoque numa única transação, com bloqueio das linhas).
 * - Gatilhos: pl_trg_historico_insere / pl_trg_historico_altera (gravam o histórico quando a meta
 *   "quantidade" muda), pl_trg_historico_limpa (apaga o histórico do item excluído) e pl_trg_limite_lista
 *   (barra o 201º item da lista de compras).
 * - Com o log binário ligado, o MariaDB só aceita criar gatilhos com SUPER ou com
 *   log_bin_trust_function_creators = 1. Sem isso, os mesmos efeitos são feitos pelos hooks do WordPress
 *   (fallback) e a instalação dos gatilhos é tentada de novo uma vez por dia.
 * - Os objetos são criados (ou recriados) quando PANTRYLIST_BD_VERSAO muda.
 * - Transações: pantrylist_transacao() fica no snippet 1 (Núcleo), usada pelos snippets 2 e 3.
 */

define( 'PANTRYLIST_BD_VERSAO', '1' );

/** SQL de cada objeto do banco, com o prefixo das tabelas. Ordem = ordem de criação. */
function pantrylist_bd_objetos( $p ) {
	// Inteiro a partir de meta_value (texto); valor inválido vira 0 em vez de erro.
	$int = function ( $col, $padrao = '0' ) {
		return "CAST(IF({$col} REGEXP '^-?[0-9]+$', {$col}, '{$padrao}') AS SIGNED)";
	};
	// Nome comparável: minúsculas, só letras e números; o collation *_ci ignora acentos.
	$nome = function ( $col ) {
		return "TRIM(REGEXP_REPLACE(LOWER({$col}), '[^\\\\p{L}\\\\p{N}]+', ' '))";
	};
	$data_valida = "REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'";

	$tabela = array(
		'tabela' => "CREATE TABLE IF NOT EXISTS {$p}pl_historico (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			item_id BIGINT UNSIGNED NOT NULL,
			usuario_id BIGINT UNSIGNED NOT NULL,
			qtd_anterior INT NULL,
			qtd_nova INT NOT NULL,
			alterado_em DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY item_data (item_id, alterado_em),
			KEY usuario_data (usuario_id, alterado_em)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci",
	);

	$procedimentos = array(
		'pl_resumo_painel' => "CREATE PROCEDURE pl_resumo_painel(IN p_usuario BIGINT UNSIGNED, IN p_hoje DATE)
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
					SELECT {$int( 'q.meta_value' )} AS qtd,
						{$int( 'm.meta_value' )} AS minimo,
						COALESCE(v.meta_value, '') {$data_valida} AS tem_validade,
						v.meta_value AS validade
					FROM {$p}posts p
					LEFT JOIN {$p}postmeta q ON q.post_id = p.ID AND q.meta_key = 'quantidade'
					LEFT JOIN {$p}postmeta m ON m.post_id = p.ID AND m.meta_key = 'estoque_minimo'
					LEFT JOIN {$p}postmeta v ON v.post_id = p.ID AND v.meta_key = 'validade'
					WHERE p.post_type = 'pl_item' AND p.post_author = p_usuario AND p.post_status = 'publish'
				) AS itens;
			END",

		'pl_historico_item' => "CREATE PROCEDURE pl_historico_item(IN p_usuario BIGINT UNSIGNED, IN p_item BIGINT UNSIGNED, IN p_limite INT)
			READS SQL DATA SQL SECURITY INVOKER
			COMMENT 'PantryList: últimas mudanças de quantidade de um item do usuário'
			BEGIN
				SELECT h.qtd_anterior, h.qtd_nova, h.alterado_em
				FROM {$p}pl_historico h
				JOIN {$p}posts p ON p.ID = h.item_id AND p.post_author = p_usuario AND p.post_type = 'pl_item'
				WHERE h.item_id = p_item
				ORDER BY h.alterado_em DESC, h.id DESC
				LIMIT p_limite;
			END",

		'pl_enviar_ao_estoque' => "CREATE PROCEDURE pl_enviar_ao_estoque(IN p_usuario BIGINT UNSIGNED, IN p_hoje DATE, IN p_historico TINYINT)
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
				SELECT COUNT(*) INTO v_linhas FROM {$p}posts
				WHERE post_type = 'pl_compra' AND post_author = p_usuario AND post_status = 'publish'
				FOR UPDATE;

				-- 1. Comprados (marcados) e o item do estoque de mesmo nome (o que vence antes).
				CREATE TEMPORARY TABLE pl_tmp_compra AS
				SELECT c.ID AS compra_id, c.post_title AS nome,
					GREATEST(1, {$int( 'q.meta_value', '1' )}) AS qtd,
					(SELECT i.ID FROM {$p}posts i
						LEFT JOIN {$p}postmeta iv ON iv.post_id = i.ID AND iv.meta_key = 'validade'
						WHERE i.post_type = 'pl_item' AND i.post_author = p_usuario AND i.post_status = 'publish'
							AND {$nome( 'i.post_title' )} = {$nome( 'c.post_title' )}
						ORDER BY NOT (COALESCE(iv.meta_value, '') {$data_valida}), iv.meta_value, i.post_title, i.ID
						LIMIT 1) AS item_id
				FROM {$p}posts c
				JOIN {$p}postmeta f ON f.post_id = c.ID AND f.meta_key = 'feito' AND f.meta_value = '1'
				LEFT JOIN {$p}postmeta q ON q.post_id = c.ID AND q.meta_key = 'qtd'
				WHERE c.post_type = 'pl_compra' AND c.post_author = p_usuario AND c.post_status = 'publish';

				-- 2. Nova quantidade de cada item: vencido ou em falta recomeça do zero.
				CREATE TEMPORARY TABLE pl_tmp_soma AS
				SELECT item_id, qtd_antes, vencido,
					IF(vencido, 0, GREATEST(0, qtd_antes)) + comprado AS qtd_nova
				FROM (
					SELECT t.item_id, SUM(t.qtd) AS comprado,
						{$int( 'MAX(q.meta_value)' )} AS qtd_antes,
						(COALESCE(MAX(v.meta_value), '') {$data_valida} AND MAX(v.meta_value) < p_hoje)
							OR {$int( 'MAX(q.meta_value)' )} <= 0 AS vencido
					FROM pl_tmp_compra t
					LEFT JOIN {$p}postmeta q ON q.post_id = t.item_id AND q.meta_key = 'quantidade'
					LEFT JOIN {$p}postmeta v ON v.post_id = t.item_id AND v.meta_key = 'validade'
					WHERE t.item_id IS NOT NULL
					GROUP BY t.item_id
				) AS s;

				-- 3. Grava quantidade, data de compra e (se vencido) apaga a validade antiga.
				UPDATE {$p}postmeta m JOIN pl_tmp_soma s ON m.post_id = s.item_id AND m.meta_key = 'quantidade'
				SET m.meta_value = s.qtd_nova;
				INSERT INTO {$p}postmeta (post_id, meta_key, meta_value)
				SELECT s.item_id, 'quantidade', s.qtd_nova FROM pl_tmp_soma s
				WHERE NOT EXISTS (SELECT 1 FROM {$p}postmeta m WHERE m.post_id = s.item_id AND m.meta_key = 'quantidade');
				UPDATE {$p}postmeta m JOIN pl_tmp_soma s ON m.post_id = s.item_id AND m.meta_key = 'data_compra'
				SET m.meta_value = DATE_FORMAT(p_hoje, '%Y-%m-%d');
				INSERT INTO {$p}postmeta (post_id, meta_key, meta_value)
				SELECT s.item_id, 'data_compra', DATE_FORMAT(p_hoje, '%Y-%m-%d') FROM pl_tmp_soma s
				WHERE NOT EXISTS (SELECT 1 FROM {$p}postmeta m WHERE m.post_id = s.item_id AND m.meta_key = 'data_compra');
				UPDATE {$p}postmeta m JOIN pl_tmp_soma s ON m.post_id = s.item_id AND m.meta_key = 'validade'
				SET m.meta_value = '' WHERE s.vencido;

				-- Sem gatilhos instalados, o próprio procedimento registra o histórico.
				IF p_historico THEN
					INSERT INTO {$p}pl_historico (item_id, usuario_id, qtd_anterior, qtd_nova, alterado_em)
					SELECT item_id, p_usuario, qtd_antes, qtd_nova, UTC_TIMESTAMP() FROM pl_tmp_soma
					WHERE qtd_antes <> qtd_nova;
				END IF;

				-- 4. Tira da lista os itens que foram para o estoque (os sem cadastro continuam marcados).
				DELETE m FROM {$p}postmeta m JOIN pl_tmp_compra t ON m.post_id = t.compra_id WHERE t.item_id IS NOT NULL;
				DELETE c FROM {$p}posts c JOIN pl_tmp_compra t ON c.ID = t.compra_id WHERE t.item_id IS NOT NULL;

				COMMIT;
				SELECT compra_id, nome, item_id FROM pl_tmp_compra ORDER BY compra_id;
				DROP TEMPORARY TABLE IF EXISTS pl_tmp_compra, pl_tmp_soma;
			END",
	);

	$historico = function ( $anterior ) use ( $p, $int ) {
		return "INSERT INTO {$p}pl_historico (item_id, usuario_id, qtd_anterior, qtd_nova, alterado_em)
			SELECT p.ID, p.post_author, {$anterior}, {$int( 'NEW.meta_value' )}, UTC_TIMESTAMP()
			FROM {$p}posts p WHERE p.ID = NEW.post_id AND p.post_type = 'pl_item'";
	};
	$gatilhos = array(
		'pl_trg_historico_insere' => "CREATE TRIGGER pl_trg_historico_insere AFTER INSERT ON {$p}postmeta FOR EACH ROW
			BEGIN
				IF NEW.meta_key = 'quantidade' THEN
					{$historico( 'NULL' )};
				END IF;
			END",
		'pl_trg_historico_altera' => "CREATE TRIGGER pl_trg_historico_altera AFTER UPDATE ON {$p}postmeta FOR EACH ROW
			BEGIN
				IF NEW.meta_key = 'quantidade' AND NOT (OLD.meta_value <=> NEW.meta_value) THEN
					{$historico( $int( 'OLD.meta_value' ) )};
				END IF;
			END",
		'pl_trg_historico_limpa' => "CREATE TRIGGER pl_trg_historico_limpa AFTER DELETE ON {$p}posts FOR EACH ROW
			BEGIN
				IF OLD.post_type = 'pl_item' THEN
					DELETE FROM {$p}pl_historico WHERE item_id = OLD.ID;
				END IF;
			END",
		'pl_trg_limite_lista' => "CREATE TRIGGER pl_trg_limite_lista BEFORE INSERT ON {$p}posts FOR EACH ROW
			BEGIN
				IF NEW.post_type = 'pl_compra' AND (
					SELECT COUNT(*) FROM {$p}posts
					WHERE post_type = 'pl_compra' AND post_author = NEW.post_author AND post_status = 'publish'
				) >= 200 THEN
					SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PantryList: a lista de compras chegou ao limite de 200 itens.';
				END IF;
			END",
	);

	return array( 'tabela' => $tabela, 'procedimentos' => $procedimentos, 'gatilhos' => $gatilhos );
}

/* ---------- Instalação ---------- */

add_action( 'init', 'pantrylist_bd_instalar', 1 );

function pantrylist_bd_instalar() {
	global $wpdb;
	$obj = pantrylist_bd_objetos( $wpdb->prefix );

	if ( get_option( 'pantrylist_bd_versao' ) !== PANTRYLIST_BD_VERSAO ) {
		$ok = true;
		foreach ( $obj['tabela'] as $sql ) {
			$ok = false !== $wpdb->query( $sql ) && $ok;
		}
		foreach ( $obj['procedimentos'] as $nome => $sql ) {
			$wpdb->query( "DROP PROCEDURE IF EXISTS {$nome}" );
			$ok = false !== $wpdb->query( $sql ) && $ok;
		}
		if ( ! $ok ) {
			error_log( 'PantryList banco: falha ao criar objetos: ' . $wpdb->last_error );
			return;
		}
		update_option( 'pantrylist_bd_versao', PANTRYLIST_BD_VERSAO );
		update_option( 'pantrylist_bd_gatilhos', '0' );
		delete_transient( 'pantrylist_bd_tentativa' );
	}

	if ( '1' !== get_option( 'pantrylist_bd_gatilhos' ) && ! get_transient( 'pantrylist_bd_tentativa' ) ) {
		set_transient( 'pantrylist_bd_tentativa', 1, DAY_IN_SECONDS );
		update_option( 'pantrylist_bd_gatilhos', pantrylist_bd_criar_gatilhos( $obj['gatilhos'] ) ? '1' : '0' );
	}
}

/** Cria os gatilhos e confere que funcionam; se algo falhar, remove todos. */
function pantrylist_bd_criar_gatilhos( $gatilhos ) {
	global $wpdb;
	$mostrar = $wpdb->suppress_errors( true );
	$ok      = true;
	foreach ( $gatilhos as $nome => $sql ) {
		$wpdb->query( "DROP TRIGGER IF EXISTS {$nome}" );
		if ( $ok && false === $wpdb->query( $sql ) ) {
			$ok = false;
			error_log( 'PantryList banco: gatilhos não instalados (' . $wpdb->last_error . ')' );
		}
	}
	$ok = $ok && pantrylist_bd_testar_gatilhos();
	if ( ! $ok ) {
		foreach ( array_keys( $gatilhos ) as $nome ) {
			$wpdb->query( "DROP TRIGGER IF EXISTS {$nome}" );
		}
	}
	$wpdb->suppress_errors( $mostrar );
	return $ok;
}

/** Teste dentro de uma transação desfeita no fim: cria um item, muda a quantidade e confere o histórico. */
function pantrylist_bd_testar_gatilhos() {
	global $wpdb;
	$wpdb->query( 'START TRANSACTION' );
	$wpdb->insert( $wpdb->posts, array( 'post_type' => 'pl_item', 'post_title' => 'teste', 'post_status' => 'draft', 'post_author' => 0 ) );
	$id = (int) $wpdb->insert_id;
	$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => 'quantidade', 'meta_value' => '1' ) );
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '3' ), array( 'post_id' => $id, 'meta_key' => 'quantidade' ) );
	$linhas = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}pl_historico WHERE item_id = %d", $id ) );
	$wpdb->query( 'ROLLBACK' );
	return $id > 0 && 2 === $linhas && '' === $wpdb->last_error;
}

function pantrylist_bd_pronto() {
	return get_option( 'pantrylist_bd_versao' ) === PANTRYLIST_BD_VERSAO;
}

function pantrylist_bd_tem_gatilhos() {
	return '1' === get_option( 'pantrylist_bd_gatilhos' );
}

/* ---------- Chamadas ---------- */

/**
 * Executa CALL e devolve as linhas (ou null em erro). Descarta os resultados extras que o CALL
 * deixa na conexão, senão a próxima consulta falha com "Commands out of sync".
 */
function pantrylist_bd_call( $sql ) {
	global $wpdb;
	$linhas = $wpdb->get_results( $sql, ARRAY_A );
	$dbh    = $wpdb->dbh;
	while ( $dbh instanceof mysqli && mysqli_more_results( $dbh ) ) {
		mysqli_next_result( $dbh );
		$extra = mysqli_store_result( $dbh );
		if ( $extra ) {
			mysqli_free_result( $extra );
		}
	}
	if ( '' !== $wpdb->last_error ) {
		error_log( 'PantryList banco: ' . $wpdb->last_error );
		return null;
	}
	return is_array( $linhas ) ? $linhas : array();
}

/** Números do painel pelo procedimento pl_resumo_painel (null = usar o cálculo em PHP). */
function pantrylist_bd_resumo_painel( $user_id ) {
	global $wpdb;
	static $cache = array();
	if ( ! pantrylist_bd_pronto() || ! $user_id ) {
		return null;
	}
	if ( ! isset( $cache[ $user_id ] ) ) {
		$linhas             = pantrylist_bd_call( $wpdb->prepare( 'CALL pl_resumo_painel(%d, %s)', $user_id, wp_date( 'Y-m-d' ) ) );
		$cache[ $user_id ] = $linhas ? array_map( 'intval', $linhas[0] ) : null;
	}
	return $cache[ $user_id ];
}

/** Últimas mudanças de quantidade do item: [ ['anterior', 'nova', 'quando' (local)], ... ]. */
function pantrylist_bd_historico_item( $user_id, $item_id, $limite = 5 ) {
	global $wpdb;
	if ( ! pantrylist_bd_pronto() ) {
		return array();
	}
	$linhas = pantrylist_bd_call( $wpdb->prepare( 'CALL pl_historico_item(%d, %d, %d)', $user_id, $item_id, $limite ) );
	return array_map( function ( $l ) {
		return array(
			'anterior' => null === $l['qtd_anterior'] ? null : (int) $l['qtd_anterior'],
			'nova'     => (int) $l['qtd_nova'],
			'quando'   => get_date_from_gmt( $l['alterado_em'], 'Y-m-d H:i:s' ),
		);
	}, (array) $linhas );
}

/**
 * Envia os comprados ao estoque pelo procedimento pl_enviar_ao_estoque.
 * Devolve [ 'atualizados' => [nomes], 'sem_cadastro' => [nomes] ] ou null (usar a versão em PHP).
 */
function pantrylist_bd_enviar_ao_estoque( $user_id ) {
	global $wpdb;
	if ( ! pantrylist_bd_pronto() ) {
		return null;
	}
	$linhas = pantrylist_bd_call( $wpdb->prepare( 'CALL pl_enviar_ao_estoque(%d, %s, %d)', $user_id, wp_date( 'Y-m-d' ), pantrylist_bd_tem_gatilhos() ? 0 : 1 ) );
	if ( null === $linhas ) {
		return null;
	}
	$result = array( 'atualizados' => array(), 'sem_cadastro' => array() );
	foreach ( $linhas as $l ) {
		if ( $l['item_id'] ) {
			$result['atualizados'][] = $l['nome'];
			clean_post_cache( (int) $l['item_id'] );
			wp_cache_delete( (int) $l['compra_id'], 'posts' );
			wp_cache_delete( (int) $l['compra_id'], 'post_meta' );
		} else {
			$result['sem_cadastro'][] = $l['nome'];
		}
	}
	wp_cache_set_posts_last_changed();
	pantrylist_stock_items( $user_id, true );
	return $result;
}

/* ---------- Sem gatilhos: os mesmos efeitos pelos hooks do WordPress ---------- */

add_action( 'added_post_meta', function ( $meta_id, $post_id, $key, $value ) {
	if ( 'quantidade' === $key && ! pantrylist_bd_tem_gatilhos() ) {
		pantrylist_bd_registrar( $post_id, null, $value );
	}
}, 10, 4 );

add_action( 'update_post_meta', function ( $meta_id, $post_id, $key, $value ) {
	global $wpdb;
	if ( 'quantidade' === $key && ! pantrylist_bd_tem_gatilhos() ) {
		$antes = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $meta_id ) );
		if ( (string) $antes !== (string) $value ) {
			pantrylist_bd_registrar( $post_id, (int) $antes, $value );
		}
	}
}, 10, 4 );

add_action( 'deleted_post', function ( $post_id, $post ) {
	global $wpdb;
	if ( $post && 'pl_item' === $post->post_type && pantrylist_bd_pronto() && ! pantrylist_bd_tem_gatilhos() ) {
		$wpdb->delete( $wpdb->prefix . 'pl_historico', array( 'item_id' => $post_id ) );
	}
}, 10, 2 );

function pantrylist_bd_registrar( $post_id, $anterior, $nova ) {
	global $wpdb;
	$post = get_post( $post_id );
	if ( ! $post || 'pl_item' !== $post->post_type || ! pantrylist_bd_pronto() ) {
		return;
	}
	$wpdb->insert( $wpdb->prefix . 'pl_historico', array(
		'item_id'      => $post_id,
		'usuario_id'   => (int) $post->post_author,
		'qtd_anterior' => $anterior,
		'qtd_nova'     => (int) $nova,
		'alterado_em'  => current_time( 'mysql', true ),
	) );
}


