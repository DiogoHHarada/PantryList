<?php
// Snippet #10 do plugin Code Snippets: "PantryList · 6 Conta e notificações" (tabela wp_snippets, coluna code).

/**
 * PantryList · 6 Conta e notificações.
 *
 * - Mensagens de erro do cadastro (o formulário fica em "Criar conta", ação "PantryList: criar conta").
 * - Notificações: user meta pl_notificacoes ('1'/'0', padrão ligado), salvo pelo REST pantrylist/v1/notificacoes.
 * - Aviso diário por e-mail (WP-Cron, 8h) só com os itens que mudaram de situação desde o último aviso.
 */

function pantrylist_register_errors() {
	return array(
		'nome'     => 'Informe seu nome.',
		'email'    => 'Informe um e-mail válido.',
		'existe'   => 'Já existe uma conta com este e-mail. Tente entrar ou recupere a senha.',
		'senha'    => 'A senha precisa ter pelo menos 8 caracteres.',
		'confirma' => 'As senhas não conferem.',
		'termos'   => 'Para criar a conta, aceite os Termos de uso e a Política de privacidade.',
		'criar'    => 'Não foi possível criar a conta agora. Tente de novo em instantes.',
	);
}

function pantrylist_notifications_on( $user_id ) {
	return '0' !== get_user_meta( $user_id, 'pl_notificacoes', true );
}

/* -------------------------------------------------------------------------
 * Notificações
 * ---------------------------------------------------------------------- */

add_action( 'rest_api_init', function () {
	register_rest_route( 'pantrylist/v1', '/notificacoes', array(
		'methods'             => 'POST',
		'permission_callback' => 'is_user_logged_in',
		'callback'            => function ( WP_REST_Request $request ) {
			$on = rest_sanitize_boolean( $request->get_param( 'ativo' ) );
			update_user_meta( get_current_user_id(), 'pl_notificacoes', $on ? '1' : '0' );
			return array( 'ativo' => $on );
		},
	) );
} );

// Agenda o aviso diário (8h no fuso do site).
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'pantrylist_daily_alerts' ) ) {
		$next = new DateTime( 'tomorrow 08:00', wp_timezone() );
		wp_schedule_event( $next->getTimestamp(), 'daily', 'pantrylist_daily_alerts' );
	}
} );

/** Situação que gera aviso: sem (em falta) > vencido > vencendo > baixo > '' (nenhuma). */
function pantrylist_alert_state( $item ) {
	if ( $item['quantidade'] <= 0 ) {
		return 'sem';
	}
	$expiry = pantrylist_expiry_status( $item['validade'] );
	if ( 'emdia' !== $expiry[0] ) {
		return $expiry[0];
	}
	return $item['quantidade'] <= $item['minimo'] ? 'baixo' : '';
}

/** Envia (ou só calcula, com $send = false) o aviso de um usuário. Retorna as linhas do aviso. */
function pantrylist_user_alerts( $user, $send = true ) {
	$labels = array(
		'vencido'  => 'venceu',
		'vencendo' => 'vence em breve',
		'sem'      => 'acabou (em falta)',
		'baixo'    => 'está com estoque baixo',
	);
	$lines = array();
	foreach ( pantrylist_stock_items( $user->ID ) as $item ) {
		$state = pantrylist_alert_state( $item );
		$prev  = (string) get_post_meta( $item['id'], 'pl_alerta', true );
		if ( $state === $prev ) {
			continue;
		}
		if ( $send ) {
			update_post_meta( $item['id'], 'pl_alerta', $state );
		}
		if ( '' !== $state ) {
			$date    = $item['validade'] && in_array( $state, array( 'vencido', 'vencendo' ), true ) ? ' (validade ' . pantrylist_date_br( $item['validade'] ) . ')' : '';
			$lines[] = '- ' . $item['nome'] . ' ' . $labels[ $state ] . $date;
		}
	}

	if ( $send && $lines ) {
		$first = trim( (string) get_user_meta( $user->ID, 'first_name', true ) );
		wp_mail(
			$user->user_email,
			sprintf( 'PantryList: %d %s precisa%s da sua atenção', count( $lines ), 1 === count( $lines ) ? 'item' : 'itens', 1 === count( $lines ) ? '' : 'm' ),
			( $first ? "Olá, $first!" : 'Olá!' ) . "\n\n"
				. "Estes itens da sua despensa mudaram de situação:\n\n"
				. implode( "\n", $lines ) . "\n\n"
				. 'Veja tudo em ' . pantrylist_url( 'app' ) . "\n\n"
				. 'Para não receber mais estes avisos, desligue as notificações em ' . pantrylist_settings_url() . "\n"
		);
	}
	return $lines;
}

add_action( 'pantrylist_daily_alerts', function () {
	foreach ( get_users( array( 'fields' => array( 'ID', 'user_email' ) ) ) as $user ) {
		if ( pantrylist_notifications_on( $user->ID ) ) {
			pantrylist_user_alerts( $user );
		}
	}
} );


