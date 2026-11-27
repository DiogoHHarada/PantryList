<?php
// Snippet #9 do plugin Code Snippets: "PantryList · 5 Assistente de IA" (tabela wp_snippets, coluna code).

/**
 * PantryList · 5 Assistente de IA: endpoint REST POST pantrylist/v1/assistente (só usuário logado).
 *
 * Chama uma API compatível com OpenAI (chat/completions), configurada no wp-config.php:
 *   PANTRYLIST_AI_URL, PANTRYLIST_AI_MODEL, PANTRYLIST_AI_KEY, PANTRYLIST_AI_DAILY_LIMIT (opcional).
 * O contexto enviado à IA tem só o estoque (nome, categoria, quantidade, validade) e a lista de compras.
 */

/** Situação do item em texto, no padrão do layout: [texto, classe de cor pl-c-*]. */
function pantrylist_item_status( $item ) {
	// Em falta primeiro: não adianta avisar validade de algo que acabou.
	if ( $item['quantidade'] <= 0 ) {
		return array( 'em falta (acabou)', 'pl-c-red' );
	}
	$days = pantrylist_days_to_expire( $item['validade'] );
	if ( null !== $days && $days < 0 ) {
		return array( sprintf( 'vencido há %d %s', -$days, -1 === $days ? 'dia' : 'dias' ), 'pl-c-red' );
	}
	if ( null !== $days && $days <= 5 ) {
		return array( 0 === $days ? 'vence hoje' : sprintf( 'vence em %d %s', $days, 1 === $days ? 'dia' : 'dias' ), 'pl-c-amber' );
	}
	if ( $item['quantidade'] <= $item['minimo'] ) {
		return array( sprintf( '%d un. (estoque baixo)', $item['quantidade'] ), 'pl-c-amber' );
	}
	return array( sprintf( '%d un.', $item['quantidade'] ), 'pl-c-green' );
}

/** Estoque em texto para o prompt (só nome, categoria, quantidade e validade; nada do usuário). */
function pantrylist_stock_prompt( $items ) {
	if ( ! $items ) {
		return 'O usuário ainda não cadastrou itens no estoque. Se ele citar ingredientes, responda direto com base neles, sem pedir validades antes; se não citar nenhum, pergunte o que ele tem em casa.';
	}
	$lines = array();
	foreach ( $items as $item ) {
		$status  = pantrylist_item_status( $item );
		$lines[] = sprintf(
			'- %s%s: %d un. (mínimo %d)%s — %s%s',
			$item['nome'],
			$item['categoria'] ? ' [' . $item['categoria'] . ']' : '',
			$item['quantidade'],
			$item['minimo'],
			$item['validade'] ? ', validade ' . mysql2date( 'd/m/Y', $item['validade'] ) : '',
			$status[0],
			! empty( $item['observacao'] ) ? ' (obs.: ' . $item['observacao'] . ')' : ''
		);
	}
	return "Estoque atual do usuário:\n" . implode( "\n", $lines );
}

/* -------------------------------------------------------------------------
 * Limite diário por usuário
 * ---------------------------------------------------------------------- */

function pantrylist_ai_limit() {
	return defined( 'PANTRYLIST_AI_DAILY_LIMIT' ) ? (int) PANTRYLIST_AI_DAILY_LIMIT : 30;
}

/** Perguntas já feitas hoje. */
function pantrylist_ai_used_today( $user_id ) {
	$usage = get_user_meta( $user_id, 'pl_ai_usage', true );
	return is_array( $usage ) && isset( $usage['date'] ) && wp_date( 'Y-m-d' ) === $usage['date'] ? (int) $usage['count'] : 0;
}

function pantrylist_ai_count_use( $user_id ) {
	update_user_meta( $user_id, 'pl_ai_usage', array(
		'date'  => wp_date( 'Y-m-d' ),
		'count' => pantrylist_ai_used_today( $user_id ) + 1,
	) );
}

/* -------------------------------------------------------------------------
 * Endpoint
 * ---------------------------------------------------------------------- */

/** Itens pendentes da lista de compras para o prompt. */
function pantrylist_list_prompt() {
	$pending = pantrylist_list_pending( pantrylist_list_get( get_current_user_id() ) );
	if ( ! $pending ) {
		return 'A lista de compras do usuário está vazia.';
	}
	return 'Lista de compras atual (ainda não comprado): ' . implode( ', ', array_map( function ( $i ) {
		return $i['nome'] . ( $i['qtd'] > 1 ? ' (' . $i['qtd'] . ')' : '' );
	}, $pending ) ) . '.';
}

function pantrylist_ai_system_prompt( $items ) {
	return implode( "\n", array(
		'Você é o assistente do PantryList, um app de controle de despensa, geladeira e lista de compras.',
		'Responda sempre em português do Brasil, de forma curta, simpática e prática.',
		'Ajude com receitas, ideias de refeição, conservação de alimentos e lista de compras.',
		'Priorize ingredientes que estão vencendo; nunca sugira usar itens já vencidos (alerte o usuário para descartá-los).',
		'Quando sugerir receitas, use este formato em Markdown simples: uma frase de introdução e, para cada receita, uma linha "### Nome da receita" seguida de 1 a 3 frases de modo de preparo.',
		'Use **negrito** para destacar avisos de validade. Não use tabelas, imagens nem HTML.',
		'Se a pergunta não tiver relação com comida, casa ou compras, explique gentilmente que só ajuda com esses assuntos.',
		'Hoje é ' . wp_date( 'd/m/Y' ) . '.',
		'',
		pantrylist_stock_prompt( $items ),
		'',
		pantrylist_list_prompt(),
	) );
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'pantrylist/v1', '/assistente', array(
		'methods'             => 'POST',
		'permission_callback' => 'is_user_logged_in',
		'callback'            => 'pantrylist_ai_handle',
		'args'                => array(
			'messages' => array( 'type' => 'array', 'required' => true ),
		),
	) );
} );

function pantrylist_ai_handle( WP_REST_Request $request ) {
	$user_id = get_current_user_id();

	if ( ! defined( 'PANTRYLIST_AI_URL' ) || ! defined( 'PANTRYLIST_AI_KEY' ) || ! defined( 'PANTRYLIST_AI_MODEL' ) ) {
		return new WP_Error( 'pl_ai_config', 'O assistente ainda não foi configurado.', array( 'status' => 503 ) );
	}

	$limit = pantrylist_ai_limit();
	if ( pantrylist_ai_used_today( $user_id ) >= $limit ) {
		return new WP_Error( 'pl_ai_limit', sprintf( 'Você atingiu o limite de %d perguntas por hoje. Volte amanhã!', $limit ), array( 'status' => 429 ) );
	}

	// Histórico enviado pelo navegador: só papéis válidos, últimas 10 mensagens, texto limitado.
	$messages = array();
	foreach ( (array) $request->get_param( 'messages' ) as $msg ) {
		if ( ! is_array( $msg ) || ! isset( $msg['role'], $msg['content'] ) || ! in_array( $msg['role'], array( 'user', 'assistant' ), true ) ) {
			continue;
		}
		$content = trim( mb_substr( sanitize_textarea_field( (string) $msg['content'] ), 0, 2000 ) );
		if ( '' !== $content ) {
			$messages[] = array( 'role' => $msg['role'], 'content' => $content );
		}
	}
	$messages = array_slice( $messages, -10 );
	if ( ! $messages || 'user' !== end( $messages )['role'] ) {
		return new WP_Error( 'pl_ai_empty', 'Escreva uma pergunta.', array( 'status' => 400 ) );
	}

	$items = pantrylist_stock_items( $user_id );
	array_unshift( $messages, array( 'role' => 'system', 'content' => pantrylist_ai_system_prompt( $items ) ) );

	// Groq responde em ~1 s; o plano gratuito do Gemini leva ~25-45 s.
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 120 );
	}

	$response = wp_remote_post( PANTRYLIST_AI_URL, array(
		'timeout' => 90,
		'headers' => array(
			'Authorization' => 'Bearer ' . PANTRYLIST_AI_KEY,
			'Content-Type'  => 'application/json',
		),
		'body'    => wp_json_encode( array(
			'model'    => PANTRYLIST_AI_MODEL,
			'messages' => $messages,
		) ),
	) );

	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	$text = isset( $body['choices'][0]['message']['content'] ) ? trim( (string) $body['choices'][0]['message']['content'] ) : '';

	if ( is_wp_error( $response ) || 200 !== $code || '' === $text ) {
		error_log( 'PantryList assistente: ' . ( is_wp_error( $response ) ? $response->get_error_message() : $code . ' ' . substr( wp_remote_retrieve_body( $response ), 0, 500 ) ) );
		$busy = 429 === $code;
		return new WP_Error(
			'pl_ai_provider',
			$busy ? 'O assistente está recebendo muitas perguntas agora. Tente de novo em um minuto.' : 'Não consegui responder agora. Tente de novo em instantes.',
			array( 'status' => $busy ? 429 : 502 )
		);
	}

	pantrylist_ai_count_use( $user_id );

	return array(
		'reply'     => $text,
		'remaining' => max( 0, $limit - pantrylist_ai_used_today( $user_id ) ),
	);
}


