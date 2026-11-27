<?php
// Snippet #8 do plugin Code Snippets: "PantryList · 4 Acervo de fotos (Biblioteca de mídia)" (tabela wp_snippets, coluna code).

/**
 * PantryList · 4 Acervo de fotos: a foto de cada item vem da Biblioteca de mídia, pelo nome.
 *
 * - Cada imagem do acervo tem o campo "Termos do acervo (PantryList)" (ao abrir a imagem em Mídia),
 *   com os nomes que ela representa separados por vírgula: "leite, leite integral, leite desnatado".
 * - O item ganha a imagem cujo termo aparece no nome como palavra inteira; vale o termo mais
 *   longo ("leite condensado" ganha de "leite"). Sem termo => sem foto.
 * - Para um produto novo: envie a imagem em Mídia e preencha os termos. Nada de código.
 * - Usuários comuns não enviam arquivos; administradores podem enviar SVG.
 */

/** Texto comparável: minúsculas, sem acento, só letras/números separados por um espaço. */
function pantrylist_acervo_normalize( $text ) {
	$text = mb_strtolower( remove_accents( (string) $text ) );
	return trim( preg_replace( '/[^a-z0-9]+/', ' ', $text ) );
}

/** Índice do acervo: [termo normalizado => URL da imagem]. Em cache até alguma imagem mudar. */
function pantrylist_acervo_index() {
	$index = get_transient( 'pantrylist_acervo_index' );
	if ( is_array( $index ) ) {
		return $index;
	}
	$index = array();
	$ids   = get_posts( array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => '_pl_acervo_termos',
		'meta_compare'   => 'EXISTS',
	) );
	foreach ( $ids as $id ) {
		$url = wp_get_attachment_url( $id );
		foreach ( explode( ',', (string) get_post_meta( $id, '_pl_acervo_termos', true ) ) as $term ) {
			$term = pantrylist_acervo_normalize( $term );
			if ( '' !== $term && $url ) {
				$index[ $term ] = $url;
			}
		}
	}
	set_transient( 'pantrylist_acervo_index', $index, DAY_IN_SECONDS );
	return $index;
}

/** URL da foto do item pelo nome ('' se nenhum termo bater). */
function pantrylist_item_photo_url( $nome ) {
	$haystack = ' ' . pantrylist_acervo_normalize( $nome ) . ' ';
	$best     = '';
	$best_len = 0;
	foreach ( pantrylist_acervo_index() as $term => $url ) {
		$len = strlen( $term );
		if ( $len > $best_len && false !== strpos( $haystack, ' ' . $term . ' ' ) ) {
			$best     = $url;
			$best_len = $len;
		}
	}
	return $best;
}

/* ---------- Campo "Termos do acervo" na Biblioteca de mídia ---------- */

add_filter( 'attachment_fields_to_edit', function ( $fields, $post ) {
	if ( wp_attachment_is_image( $post->ID ) ) {
		$fields['pl_acervo_termos'] = array(
			'label' => 'Termos do acervo (PantryList)',
			'input' => 'textarea',
			'value' => (string) get_post_meta( $post->ID, '_pl_acervo_termos', true ),
			'helps' => 'Nomes de produto que usam esta foto, separados por vírgula. Vazio = não faz parte do acervo.',
		);
	}
	return $fields;
}, 10, 2 );

add_filter( 'attachment_fields_to_save', function ( $post, $attachment ) {
	if ( isset( $attachment['pl_acervo_termos'] ) ) {
		$terms = trim( sanitize_textarea_field( $attachment['pl_acervo_termos'] ) );
		if ( '' === $terms ) {
			delete_post_meta( $post['ID'], '_pl_acervo_termos' );
		} else {
			update_post_meta( $post['ID'], '_pl_acervo_termos', $terms );
		}
		delete_transient( 'pantrylist_acervo_index' );
	}
	return $post;
}, 10, 2 );

add_action( 'delete_attachment', function () {
	delete_transient( 'pantrylist_acervo_index' );
} );

/* ---------- Envio de arquivos ---------- */

add_filter( 'wp_handle_upload_prefilter', function ( $file ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		$file['error'] = 'O envio de arquivos está desativado.';
	}
	return $file;
} );

// Ilustrações do acervo e imagens das categorias são SVG: só administradores enviam.
add_filter( 'upload_mimes', function ( $mimes ) {
	if ( current_user_can( 'manage_options' ) ) {
		$mimes['svg'] = 'image/svg+xml';
	}
	return $mimes;
} );


