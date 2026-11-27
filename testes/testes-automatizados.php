<?php
// Bateria de testes do PantryList (usuários temporários, apagados no fim). Saída: JSON com os resultados.
global $wpdb;
$res = array();
$t = function ( $id, $nome, $ok, $obs = '' ) use ( &$res ) { $res[] = array( $id, $nome, $ok ? 'Passou' : 'FALHOU', $obs ); };
$hoje = new DateTimeImmutable( 'today', wp_timezone() );
$d = function ( $dias ) use ( $hoje ) { return $hoje->modify( "$dias days" )->format( 'Y-m-d' ); };
$a = wp_insert_user( array( 'user_login' => 'pl_teste_a', 'user_pass' => 'Senha#Teste1', 'user_email' => 'pl_teste_a@exemplo.invalid', 'role' => 'subscriber' ) );
$b = wp_insert_user( array( 'user_login' => 'pl_teste_b', 'user_pass' => 'Senha#Teste2', 'user_email' => 'pl_teste_b@exemplo.invalid', 'role' => 'subscriber' ) );
try {
	$t( 'T01', 'Criar conta', ! is_wp_error( $a ) && $a > 0, 'usuário criado com papel assinante' );
	wp_set_current_user( $a );
	$cats = pantrylist_categories();
	$t( 'T02', 'Novo usuário vê as categorias padrão', count( $cats ) >= 3, count( $cats ) . ' categorias visíveis' );
	$ok = wp_authenticate( 'pl_teste_a', 'Senha#Teste1' ); $erro = wp_authenticate( 'pl_teste_a', 'errada' );
	$t( 'T03', 'Entrar com senha correta e recusar senha errada', ! is_wp_error( $ok ) && is_wp_error( $erro ) );
	$cat = $cats[0]['id'];
	$novo = function ( $nome, $qtd, $min, $val ) use ( $a, $cat ) {
		$id = wp_insert_post( array( 'post_type' => 'pl_item', 'post_status' => 'publish', 'post_title' => $nome, 'post_author' => $a ) );
		wp_set_object_terms( $id, array( $cat ), 'pl_categoria' );
		update_post_meta( $id, 'quantidade', $qtd ); update_post_meta( $id, 'estoque_minimo', $min ); update_post_meta( $id, 'validade', $val );
		return $id;
	};
	$i1 = $novo( 'Leite integral', 3, 1, $d( -2 ) ); $i2 = $novo( 'Iogurte', 2, 1, $d( 3 ) ); $i3 = $novo( 'Arroz', 0, 1, $d( 200 ) ); $i4 = $novo( 'Café', 1, 2, $d( 60 ) );
	$it = pantrylist_get_own_item( $i1 );
	$t( 'T04', 'Cadastrar item e ler pelo dono', $it && 'Leite integral' === $it['nome'] && 3 === $it['quantidade'] );
	$st = array_map( function ( $id ) { return pantrylist_item_state( pantrylist_get_own_item( $id ) )[0]; }, array( $i1, $i2, $i3 ) );
	$t( 'T05', 'Situação calculada: vencido, vencendo e em falta', array( 'vencido', 'vencendo', 'falta' ) === $st, implode( ', ', $st ) );
	$t( 'T06', 'Estoque baixo (quantidade ≤ mínimo)', 'Baixo estoque' === pantrylist_stock_status( pantrylist_get_own_item( $i4 ) )[0] );
	wp_set_current_user( $b );
	$t( 'T07', 'Outro usuário não acessa o item', null === pantrylist_get_own_item( $i1 ) );
	wp_set_current_user( $a );
	pantrylist_list_add( $a, 'Açúcar', 1 ); pantrylist_list_add( $a, 'acucar', 2 );
	$l = pantrylist_list_get( $a );
	$t( 'T08', 'Lista soma o mesmo nome sem diferenciar acento', 1 === count( $l ) && 3 === $l[0]['qtd'], 'Açúcar + acucar = ' . ( $l ? $l[0]['qtd'] : 0 ) );
	$sug = wp_list_pluck( pantrylist_list_suggestions( $a ), 'nome' );
	$t( 'T09', 'Sugestões trazem itens vencidos, em falta e com estoque baixo', in_array( 'Arroz', $sug, true ) && in_array( 'Leite integral', $sug, true ) && in_array( 'Café', $sug, true ), implode( ', ', $sug ) );
	pantrylist_list_add( $a, 'Café', 2 );
	foreach ( pantrylist_list_get( $a ) as $x ) { update_post_meta( (int) $x['id'], 'feito', '1' ); }
	$req = new WP_REST_Request( 'POST', '/pantrylist/v1/lista' ); $req->set_param( 'op', 'to_stock' );
	$r = pantrylist_list_handle( $req );
	$cafe = pantrylist_get_own_item( $i4 );
	$t( 'T10', 'Enviar comprados ao estoque (procedimento + transação)', 3 === $cafe['quantidade'] && in_array( 'Açúcar', $r['estoque']['sem_cadastro'], true ), 'Café 1 → 3; Açúcar fica como sem cadastro' );
	$h = pantrylist_bd_historico_item( $a, $i4 );
	$t( 'T11', 'Histórico de quantidade registrado', count( $h ) >= 2 && 3 === $h[0]['nova'], count( $h ) . ' registros' );
	$p = pantrylist_bd_resumo_painel( $a ); $q = pantrylist_dashboard_data( pantrylist_stock_items( $a, true ) );
	$t( 'T12', 'Painel: procedimento igual ao cálculo em PHP', $p['vencidos'] === $q['vencidos'] && $p['vencendo'] === $q['vencendo'] && $p['sem'] === $q['sem'] && $p['baixo'] === $q['baixo'], json_encode( array_slice( $p, 0, 4 ) ) );
	try { pantrylist_transacao( function () use ( $i1 ) { update_post_meta( $i1, 'observacao', 'não deve ficar' ); throw new Exception( 'falha simulada' ); } ); } catch ( Exception $e ) {}
	wp_cache_delete( $i1, 'post_meta' );
	$t( 'T13', 'Transação desfeita (ROLLBACK) em caso de erro', '' === get_post_meta( $i1, 'observacao', true ) );
	for ( $k = 0; $k < 205; $k++ ) { pantrylist_list_add( $a, "item $k", 1 ); }
	$t( 'T14', 'Limite de 200 itens na lista de compras', count( pantrylist_list_get( $a ) ) <= 200, count( pantrylist_list_get( $a ) ) . ' itens após 205 tentativas' );
	$rq = new WP_REST_Request( 'POST', '/pantrylist/v1/notificacoes' ); $rq->set_param( 'ativo', false );
	rest_do_request( $rq );
	$t( 'T15', 'Desligar avisos por e-mail (REST /notificacoes)', ! pantrylist_notifications_on( $a ) );
	update_user_meta( $a, 'pl_ai_usage', array( 'date' => wp_date( 'Y-m-d' ), 'count' => pantrylist_ai_limit() ) );
	$ra = new WP_REST_Request( 'POST', '/pantrylist/v1/assistente' ); $ra->set_param( 'messages', array( array( 'role' => 'user', 'content' => 'oi' ) ) );
	$e = pantrylist_ai_handle( $ra );
	$t( 'T16', 'Assistente bloqueia após o limite diário', is_wp_error( $e ) && 429 === $e->get_error_data()['status'], 'HTTP 429 sem chamar a API' );
	wp_set_current_user( 0 );
	$anon = rest_do_request( new WP_REST_Request( 'POST', '/pantrylist/v1/lista' ) );
	$t( 'T17', 'REST recusa visitante sem login', in_array( $anon->get_status(), array( 401, 403 ), true ), 'HTTP ' . $anon->get_status() );
	$foto = pantrylist_item_photo_url( 'Leite integral 1 L' );
	$t( 'T18', 'Foto do acervo escolhida pelo nome', '' !== (string) $foto, basename( (string) $foto ) );
	$t( 'T19', 'Aviso diário agendado no WP-Cron', (bool) wp_next_scheduled( 'pantrylist_daily_alerts' ), wp_date( 'd/m/Y H:i', wp_next_scheduled( 'pantrylist_daily_alerts' ) ) );
	$resp = wp_remote_head( 'http://naoagencia.com.br/leonan/pantrylist/', array( 'redirection' => 0, 'timeout' => 10 ) );
	$t( 'T20', 'Acesso por HTTP redirecionado para HTTPS', ! is_wp_error( $resp ) && 301 === wp_remote_retrieve_response_code( $resp ) && 0 === strpos( wp_remote_retrieve_header( $resp, 'location' ), 'https://' ) );
} finally {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( array( $a, $b ) as $u ) {
		if ( $u && ! is_wp_error( $u ) ) {
			foreach ( get_posts( array( 'post_type' => array( 'pl_item', 'pl_compra' ), 'author' => $u, 'posts_per_page' => -1, 'post_status' => 'any', 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }
			$wpdb->delete( $wpdb->prefix . 'pl_historico', array( 'usuario_id' => $u ) );
			wp_delete_user( $u );
		}
	}
}
echo json_encode( $res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
