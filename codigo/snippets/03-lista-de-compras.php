<?php
// Snippet #7 do plugin Code Snippets: "PantryList · 3 Lista de compras" (tabela wp_snippets, coluna code).

/**
 * PantryList · 3 Lista de compras: cada item da lista é um post pl_compra (autor = dono).
 *
 * - Metas: qtd (1 a 99) e feito ('1' = comprado). A tela usa um Loop Grid (consulta "pl_lista").
 * - REST POST pantrylist/v1/lista, op = add | toggle | qty | remove | to_stock | clear_all.
 * - to_stock: soma os comprados ao estoque (mesmo nome, sem diferenciar acento/maiúscula) pelo procedimento
 *   pl_enviar_ao_estoque (snippet 10); sem ele, pela versão em PHP abaixo, numa transação.
 * - Sugestões do estoque = itens vencidos, em falta ou com estoque baixo que ainda não estão na lista.
 * - Na primeira execução, migra a lista antiga (user meta pl_lista) para posts.
 */

define( 'PANTRYLIST_LIST_MAX', 200 );

add_action( 'init', function () {
	register_post_type( 'pl_compra', array(
		'labels'              => array(
			'name'          => 'Listas de compras',
			'singular_name' => 'Item da lista de compras',
			'menu_name'     => 'Lista de compras',
		),
		'public'              => true,
		'publicly_queryable'  => false,
		'exclude_from_search' => true,
		'show_in_nav_menus'   => false,
		'show_in_menu'        => 'edit.php?post_type=pl_item',
		'supports'            => array( 'title', 'author', 'custom-fields' ),
		'map_meta_cap'        => true,
	) );

	// Migração da lista antiga (guardada no perfil do usuário).
	if ( '1' !== get_option( 'pantrylist_lista_migrada' ) ) {
		foreach ( get_users( array( 'meta_key' => 'pl_lista', 'fields' => 'ID' ) ) as $user_id ) {
			$old = get_user_meta( $user_id, 'pl_lista', true );
			foreach ( is_array( $old ) ? $old : array() as $entry ) {
				$id = wp_insert_post( array( 'post_type' => 'pl_compra', 'post_status' => 'publish', 'post_title' => $entry['nome'], 'post_author' => $user_id ) );
				if ( $id && ! is_wp_error( $id ) ) {
					update_post_meta( $id, 'qtd', max( 1, (int) $entry['qtd'] ) );
					update_post_meta( $id, 'feito', empty( $entry['feito'] ) ? '0' : '1' );
				}
			}
			delete_user_meta( $user_id, 'pl_lista' );
		}
		update_option( 'pantrylist_lista_migrada', '1' );
	}
} );

/** Itens da lista do usuário: [ ['id', 'nome', 'qtd', 'feito'], ... ], na ordem em que entraram. */
function pantrylist_list_get( $user_id ) {
	if ( ! $user_id ) {
		return array();
	}
	$posts = get_posts( array(
		'post_type'      => 'pl_compra',
		'author'         => $user_id,
		'posts_per_page' => PANTRYLIST_LIST_MAX,
		'post_status'    => 'publish',
		'orderby'        => 'ID',
		'order'          => 'ASC',
	) );
	return array_map( function ( $post ) {
		return array(
			'id'    => (string) $post->ID,
			'nome'  => $post->post_title,
			'qtd'   => max( 1, (int) get_post_meta( $post->ID, 'qtd', true ) ),
			'feito' => '1' === get_post_meta( $post->ID, 'feito', true ),
		);
	}, $posts );
}

function pantrylist_list_pending( $list ) {
	return array_values( array_filter( $list, function ( $i ) {
		return empty( $i['feito'] );
	} ) );
}

/** Item da lista do usuário atual (post) ou null. */
function pantrylist_list_own( $id ) {
	$post = get_post( absint( $id ) );
	return $post && 'pl_compra' === $post->post_type && (int) $post->post_author === get_current_user_id() ? $post : null;
}

/** Adiciona (ou soma à quantidade, se já houver o mesmo nome pendente). */
function pantrylist_list_add( $user_id, $nome, $qtd = 1 ) {
	$nome = mb_substr( trim( sanitize_text_field( $nome ) ), 0, 80 );
	if ( '' === $nome ) {
		return false;
	}
	$list = pantrylist_list_get( $user_id );
	foreach ( $list as $item ) {
		if ( ! $item['feito'] && 0 === strcasecmp( remove_accents( $item['nome'] ), remove_accents( $nome ) ) ) {
			update_post_meta( (int) $item['id'], 'qtd', min( 99, $item['qtd'] + max( 1, (int) $qtd ) ) );
			return true;
		}
	}
	if ( count( $list ) >= PANTRYLIST_LIST_MAX ) {
		return false;
	}
	$id = wp_insert_post( array( 'post_type' => 'pl_compra', 'post_status' => 'publish', 'post_title' => $nome, 'post_author' => $user_id ) );
	if ( ! $id || is_wp_error( $id ) ) {
		return false;
	}
	update_post_meta( $id, 'qtd', min( 99, max( 1, (int) $qtd ) ) );
	update_post_meta( $id, 'feito', '0' );
	return true;
}

/** Nomes na lista (pendentes ou marcados), em minúsculas e sem acento, para comparar. */
function pantrylist_list_names( $user_id ) {
	return array_map( function ( $i ) {
		return mb_strtolower( remove_accents( $i['nome'] ) );
	}, pantrylist_list_get( $user_id ) );
}

/** Sugestões do estoque: [ ['id', 'nome', 'motivo', 'cor', 'qtd'], ... ]. */
function pantrylist_list_suggestions( $user_id ) {
	$listed = pantrylist_list_names( $user_id );
	$out    = array();
	foreach ( pantrylist_stock_items( $user_id ) as $item ) {
		if ( in_array( mb_strtolower( remove_accents( $item['nome'] ) ), $listed, true ) ) {
			continue;
		}
		$state = pantrylist_item_state( $item );
		if ( 'falta' === $state[0] ) {
			$reason = array( 'Em falta', 'red' );
		} elseif ( 'vencido' === $state[0] ) {
			$reason = array( 'Vencido', 'red' );
		} elseif ( $item['quantidade'] <= $item['minimo'] ) {
			$reason = array( 'Baixo estoque', 'amber' );
		} else {
			continue;
		}
		$out[] = array(
			'id'     => $item['id'],
			'nome'   => $item['nome'],
			'motivo' => $reason[0],
			'cor'    => $reason[1],
			// Quanto falta para voltar acima do mínimo.
			'qtd'    => max( 1, $item['minimo'] - max( 0, $item['quantidade'] ) + 1 ),
		);
	}
	return $out;
}

/**
 * Soma os itens marcados como comprados ao estoque. Os que entraram no estoque saem da lista;
 * os que não existem no estoque ficam marcados. Item vencido ou em falta: a validade antiga é apagada.
 * Devolve [ 'atualizados' => [nomes], 'sem_cadastro' => [nomes] ].
 */
function pantrylist_list_to_stock( $user_id ) {
	$stock = array();
	foreach ( pantrylist_stock_items( $user_id ) as $item ) {
		$key = pantrylist_acervo_normalize( $item['nome'] );
		if ( ! isset( $stock[ $key ] ) ) {
			$stock[ $key ] = $item;
		}
	}
	$today  = wp_date( 'Y-m-d' );
	$result = array( 'atualizados' => array(), 'sem_cadastro' => array() );
	foreach ( pantrylist_list_get( $user_id ) as $entry ) {
		if ( ! $entry['feito'] ) {
			continue;
		}
		$key = pantrylist_acervo_normalize( $entry['nome'] );
		if ( ! isset( $stock[ $key ] ) ) {
			$result['sem_cadastro'][] = $entry['nome'];
			continue;
		}
		$item    = $stock[ $key ];
		$days    = pantrylist_days_to_expire( $item['validade'] );
		$expired = ( null !== $days && $days < 0 ) || $item['quantidade'] <= 0;
		$qtd     = ( $expired ? 0 : max( 0, $item['quantidade'] ) ) + max( 1, (int) $entry['qtd'] );
		update_post_meta( $item['id'], 'quantidade', $qtd );
		update_post_meta( $item['id'], 'data_compra', $today );
		if ( $expired ) {
			update_post_meta( $item['id'], 'validade', '' );
		}
		$stock[ $key ]['quantidade'] = $qtd;
		$stock[ $key ]['validade']   = $expired ? '' : $item['validade'];
		$result['atualizados'][]     = $entry['nome'];
		wp_delete_post( (int) $entry['id'], true );
	}
	pantrylist_stock_items( $user_id, true );
	return $result;
}

/** Resumo para a tela depois de cada ação. */
function pantrylist_list_summary( $user_id ) {
	$list = pantrylist_list_get( $user_id );
	return array(
		'total'  => count( $list ),
		'feitos' => count( $list ) - count( pantrylist_list_pending( $list ) ),
		'itens'  => $list,
	);
}

/* ---------- REST ---------- */

add_action( 'rest_api_init', function () {
	register_rest_route( 'pantrylist/v1', '/lista', array(
		'methods'             => 'POST',
		'permission_callback' => 'is_user_logged_in',
		'callback'            => 'pantrylist_list_handle',
	) );
} );

function pantrylist_list_handle( WP_REST_Request $request ) {
	$user_id = get_current_user_id();
	$op      = (string) $request->get_param( 'op' );

	switch ( $op ) {
		case 'add':
			if ( ! pantrylist_list_add( $user_id, (string) $request->get_param( 'nome' ), (int) $request->get_param( 'qtd' ) ) ) {
				return new WP_Error( 'pl_list_add', 'Não foi possível adicionar este item.', array( 'status' => 400 ) );
			}
			break;

		case 'toggle':
		case 'qty':
		case 'remove':
			$post = pantrylist_list_own( $request->get_param( 'id' ) );
			if ( ! $post ) {
				return new WP_Error( 'pl_list_item', 'Item não encontrado na lista.', array( 'status' => 404 ) );
			}
			if ( 'toggle' === $op ) {
				update_post_meta( $post->ID, 'feito', '1' === get_post_meta( $post->ID, 'feito', true ) ? '0' : '1' );
			} elseif ( 'qty' === $op ) {
				update_post_meta( $post->ID, 'qtd', min( 99, max( 1, (int) $request->get_param( 'qtd' ) ) ) );
			} else {
				wp_delete_post( $post->ID, true );
			}
			break;

		case 'to_stock':
			$result = function_exists( 'pantrylist_bd_enviar_ao_estoque' ) ? pantrylist_bd_enviar_ao_estoque( $user_id ) : null;
			if ( null === $result ) {
				$result = pantrylist_transacao( function () use ( $user_id ) {
					return pantrylist_list_to_stock( $user_id );
				} );
			}
			$result['novo_item'] = pantrylist_url( 'app/novo-item' );
			return array_merge( pantrylist_list_summary( $user_id ), array( 'estoque' => $result ) );

		case 'clear_all':
			pantrylist_transacao( function () use ( $user_id ) {
				foreach ( pantrylist_list_get( $user_id ) as $item ) {
					wp_delete_post( (int) $item['id'], true );
				}
			} );
			break;

		default:
			return new WP_Error( 'pl_list_op', 'Operação inválida.', array( 'status' => 400 ) );
	}
	return pantrylist_list_summary( $user_id );
}

/* ---------- "Adicionar à lista de compras" (botão na tela do item e na tabela de itens em falta) ---------- */

add_action( 'admin_post_pl_list_add_item', function () {
	$id = absint( isset( $_REQUEST['item_id'] ) ? $_REQUEST['item_id'] : 0 );
	check_admin_referer( 'pl_list_add_item_' . $id );
	$item = pantrylist_get_own_item( $id );
	if ( ! $item ) {
		wp_die( 'Item não encontrado.', '', array( 'response' => 404 ) );
	}
	pantrylist_list_add( get_current_user_id(), $item['nome'], max( 1, $item['minimo'] - max( 0, $item['quantidade'] ) + 1 ) );
	// ?voltar=1 (tabela de itens em falta): volta para a mesma tela, com aviso.
	$back = ! empty( $_REQUEST['voltar'] ) ? wp_get_referer() : false;
	wp_safe_redirect( add_query_arg( 'adicionado', rawurlencode( $item['nome'] ), $back ? remove_query_arg( array( 'adicionado', 'excluido', 'criada' ), $back ) : pantrylist_url( 'app/lista' ) ) );
	exit;
} );




