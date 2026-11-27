<?php
// Snippet #5 do plugin Code Snippets: "PantryList · 1 Núcleo (endereços, usuário, acesso)" (tabela wp_snippets, coluna code).

/**
 * PantryList · 1 Núcleo: endereços do app, dados do usuário logado e regras de acesso.
 *
 * - Área logada = página "Início" (/app, página inicial do site) e as páginas filhas dela.
 * - Visitantes que abrem a área logada vão para /entrar; usuários comuns não entram no wp-admin.
 * - A busca do Elementor (?s=) dentro do app leva para a tela de categoria com ?busca=.
 * - Imprime window.PantryListConfig (endereços REST e nonce) para o JS do Elementor > Código personalizado.
 * - pantrylist_transacao(): executa um bloco de gravações numa transação do banco (tudo ou nada).
 */

define( 'PANTRYLIST_VERSION', '3.1.0' );

/**
 * Executa $fn numa transação: COMMIT se terminar, ROLLBACK se lançar exceção.
 * Usada nas ações que mexem em vários registros de uma vez (as tabelas InnoDB são transacionais).
 */
function pantrylist_transacao( callable $fn ) {
	global $wpdb;
	$wpdb->query( 'START TRANSACTION' );
	try {
		$retorno = $fn();
		$wpdb->query( 'COMMIT' );
		return $retorno;
	} catch ( Throwable $e ) {
		$wpdb->query( 'ROLLBACK' );
		throw $e;
	}
}

/** Página raiz da área logada (/app). */
function pantrylist_app_page_id() {
	$page = get_page_by_path( 'app' );
	return $page ? (int) $page->ID : 0;
}

/** Está em /app ou em uma página filha (ou neta) dela? */
function pantrylist_is_app_area() {
	$app_id = pantrylist_app_page_id();
	if ( ! $app_id || ! is_page() ) {
		return false;
	}
	$id = get_queried_object_id();
	return $id === $app_id || in_array( $app_id, get_post_ancestors( $id ), true );
}

/** URL de uma tela do app, a partir do caminho (ex.: 'app/lista'). */
function pantrylist_url( $path = '' ) {
	$path = trim( $path, '/' );
	// /app é a página inicial do site: o WordPress redireciona /app/ para a raiz.
	if ( 'app' === $path && (int) get_option( 'page_on_front' ) === pantrylist_app_page_id() ) {
		return home_url( '/' );
	}
	return home_url( '/' . $path . '/' );
}

/** Página legal publicada (Termos de uso / Política de privacidade), ou '#' enquanto não existir. */
function pantrylist_legal_url( $slug ) {
	if ( 'politica-de-privacidade' === $slug && get_privacy_policy_url() ) {
		return get_privacy_policy_url();
	}
	$page = get_page_by_path( $slug );
	return $page && 'publish' === $page->post_status ? get_permalink( $page ) : '#';
}

function pantrylist_settings_url( $secao = '' ) {
	return pantrylist_url( 'app/configuracoes' . ( $secao ? '/' . $secao : '' ) );
}

/** Nome, primeiro nome, e-mail e iniciais de quem está logado. */
function pantrylist_user_data() {
	$user = wp_get_current_user();
	$name = $user->exists() ? trim( $user->display_name ) : '';
	if ( '' === $name && $user->exists() ) {
		$name = $user->user_login;
	}
	$parts    = preg_split( '/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY );
	$initials = $parts ? mb_substr( $parts[0], 0, 1 ) . ( count( $parts ) > 1 ? mb_substr( end( $parts ), 0, 1 ) : '' ) : '';
	return array(
		'name'       => $name,
		'first_name' => $parts ? $parts[0] : '',
		'email'      => $user->exists() ? $user->user_email : '',
		'initials'   => mb_strtoupper( $initials ),
	);
}

/* ---------- Acesso ---------- */

add_action( 'template_redirect', function () {
	// Área logada exige login.
	if ( pantrylist_is_app_area() && ! is_user_logged_in() ) {
		wp_safe_redirect( pantrylist_url( 'entrar' ) );
		exit;
	}
	// Logado em /entrar ou /criar-conta vai para o app (quem edita páginas continua vendo, para usar o Elementor).
	if ( is_user_logged_in() && is_page( array( 'entrar', 'criar-conta' ) ) && ! current_user_can( 'edit_pages' ) ) {
		wp_safe_redirect( pantrylist_url( 'app' ) );
		exit;
	}
	// Widget Busca do Elementor: ?s=termo => tela de categoria com todos os itens que batem.
	if ( is_search() && ! is_admin() && is_user_logged_in() ) {
		wp_safe_redirect( add_query_arg( array( 'cat' => 'todos', 'busca' => rawurlencode( get_search_query() ) ), pantrylist_url( 'app/categoria' ) ) );
		exit;
	}
} );

// Barra de administração só para quem gerencia o site.
add_filter( 'show_admin_bar', function ( $show ) {
	return $show && current_user_can( 'edit_pages' );
} );

// Usuários comuns não entram no wp-admin (admin-post e admin-ajax continuam liberados).
add_action( 'admin_init', function () {
	if ( wp_doing_ajax() || current_user_can( 'edit_posts' ) || 'admin-post.php' === $GLOBALS['pagenow'] ) {
		return;
	}
	wp_safe_redirect( pantrylist_url( 'app' ) );
	exit;
} );

// Sair volta para /entrar.
add_filter( 'logout_redirect', function ( $redirect, $requested ) {
	return $requested ? $redirect : pantrylist_url( 'entrar' );
}, 10, 2 );

/* ---------- Configuração do JavaScript (Elementor > Código personalizado) ---------- */

add_action( 'wp_head', function () {
	$rest = function ( $route ) {
		// ?rest_route= não depende do rewrite do servidor (o OpenLiteSpeed daqui falha às vezes com /wp-json/).
		return esc_url_raw( add_query_arg( 'rest_route', '/pantrylist/v1/' . $route, home_url( '/' ) ) );
	};
	$config = array(
		'nonce'  => wp_create_nonce( 'wp_rest' ),
		'rest'   => array(
			'lista'        => $rest( 'lista' ),
			'assistente'   => $rest( 'assistente' ),
			'notificacoes' => $rest( 'notificacoes' ),
			'categorias'   => $rest( 'categorias' ),
		),
		'acervo' => is_page( 'novo-item' ) && function_exists( 'pantrylist_acervo_index' ) ? pantrylist_acervo_index() : new stdClass(),
	);
	echo '<script>window.PantryListConfig = ' . wp_json_encode( $config ) . ';</script>' . "\n";
}, 1 );




