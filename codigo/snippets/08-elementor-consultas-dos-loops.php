<?php
// Snippet #12 do plugin Code Snippets: "PantryList · 8 Elementor: consultas dos Loops" (tabela wp_snippets, coluna code).

/**
 * PantryList · 8 Elementor: consultas dos Loop Grids.
 *
 * No Loop Grid, em Consulta > "ID da consulta", use um destes IDs:
 *   pl_vencendo   — itens vencidos ou vencendo (até 5 dias), os 5 mais urgentes (painel inicial)
 *   pl_itens      — itens da tela de categoria com unidades, com os filtros da URL (?cat, ?busca, ?status, ?estoque)
 *   pl_itens_falta— itens da tela de categoria em falta
 *   pl_estoque    — os 8 itens que vencem antes (lateral do assistente)
 *   pl_lista      — itens da lista de compras
 *   pl_sugestoes  — itens do estoque para repor que ainda não estão na lista
 * Loop Grid de categorias ("Post Taxonomy"): ID da consulta pl_categorias.
 * Sempre só os dados de quem está logado.
 */

/**
 * Restringe a consulta do Loop Grid aos IDs devolvidos por $ids_fn, na ordem dada (vazio = nenhum).
 * $ids_fn roda com uma trava: as consultas internas dela não disparam este gancho de novo.
 */
function pantrylist_query_ids( $query, $post_type, $ids_fn, $limit = -1 ) {
	static $rodando = false;
	if ( $rodando ) {
		return;
	}
	$rodando = true;
	$ids     = array_map( 'intval', call_user_func( $ids_fn ) );
	$rodando = false;
	if ( $limit > 0 ) {
		$ids = array_slice( $ids, 0, $limit );
	}
	$query->set( 'post_type', $post_type );
	$query->set( 'post__in', $ids ? $ids : array( 0 ) );
	$query->set( 'orderby', 'post__in' );
	$query->set( 'posts_per_page', $ids ? count( $ids ) : 1 );
	$query->set( 'ignore_sticky_posts', true );
	$query->set( 'author', get_current_user_id() ? get_current_user_id() : -1 );
}

add_action( 'elementor/query/pl_vencendo', function ( $query ) {
	$items = array_filter( pantrylist_stock_items( get_current_user_id() ), function ( $item ) {
		$state = pantrylist_item_state( $item )[0];
		return 'vencido' === $state || 'vencendo' === $state;
	} );
	pantrylist_query_ids( $query, 'pl_item', function () use ( $items ) { return wp_list_pluck( $items, 'id' ); }, 5 );
} );

add_action( 'elementor/query/pl_itens', function ( $query ) {
	pantrylist_query_ids( $query, 'pl_item', function () { return wp_list_pluck( pantrylist_screen_items( 'presentes' ), 'id' ); } );
} );

add_action( 'elementor/query/pl_itens_falta', function ( $query ) {
	pantrylist_query_ids( $query, 'pl_item', function () { return wp_list_pluck( pantrylist_screen_items( 'falta' ), 'id' ); } );
} );

add_action( 'elementor/query/pl_estoque', function ( $query ) {
	pantrylist_query_ids( $query, 'pl_item', function () { return wp_list_pluck( pantrylist_stock_items( get_current_user_id() ), 'id' ); }, 8 );
} );

add_action( 'elementor/query/pl_lista', function ( $query ) {
	pantrylist_query_ids( $query, 'pl_compra', function () { return wp_list_pluck( pantrylist_list_get( get_current_user_id() ), 'id' ); } );
} );

add_action( 'elementor/query/pl_sugestoes', function ( $query ) {
	pantrylist_query_ids( $query, 'pl_item', function () { return wp_list_pluck( pantrylist_list_suggestions( get_current_user_id() ), 'id' ); } );
} );

// Loop Grid de categorias: só as categorias que o usuário vê (padrão + as dele), na ordem de criação.
add_filter( 'elementor/loop_taxonomy/args', function ( $args, $settings, $display_settings ) {
	// O Elementor passa o "ID da consulta" em term_taxonomy_id.
	if ( ! isset( $settings['term_taxonomy_id'] ) || 'pl_categorias' !== $settings['term_taxonomy_id'] ) {
		return $args;
	}
	$ids = wp_list_pluck( pantrylist_categories(), 'id' );
	return array(
		'taxonomy'   => 'pl_categoria',
		'hide_empty' => false,
		'include'    => $ids ? $ids : array( 0 ),
		'orderby'    => 'include',
	);
}, 20, 3 );


