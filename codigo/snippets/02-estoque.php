<?php
// Snippet #6 do plugin Code Snippets: "PantryList · 2 Estoque (itens e categorias)" (tabela wp_snippets, coluna code).

/**
 * PantryList · 2 Estoque: itens (post pl_item) e categorias (termo pl_categoria).
 *
 * - Item: autor = dono; metas quantidade, estoque_minimo, data_compra, validade (Y-m-d), observacao.
 * - Categoria: sem dono = padrão (para todos); meta pl_owner = criada por um usuário (só ele vê).
 *   Metas pl_icone (ícone do menu), pl_imagem (imagem do cartão), editáveis em Estoque > Categorias.
 * - Situação do item: em falta > vencido > vencendo (até 5 dias) > em dia.
 * - Links de ação assinados (excluir, acabou, excluir categoria) via admin-post.php.
 * - Excluir categoria com itens (mover ou apagar) roda numa transação.
 */

/* ---------- Registro ---------- */

add_action( 'init', function () {
	register_post_type( 'pl_item', array(
		'labels'              => array(
			'name'          => 'Itens do estoque',
			'singular_name' => 'Item do estoque',
			'add_new_item'  => 'Adicionar item',
			'edit_item'     => 'Editar item',
			'menu_name'     => 'Estoque',
		),
		// "public" para aparecer nas consultas do Loop Grid; sem página própria no site.
		'public'              => true,
		'publicly_queryable'  => false,
		'exclude_from_search' => true,
		'show_in_nav_menus'   => false,
		'menu_icon'           => 'dashicons-carrot',
		'supports'            => array( 'title', 'author', 'custom-fields' ),
		'map_meta_cap'        => true,
	) );

	register_taxonomy( 'pl_categoria', 'pl_item', array(
		'labels'            => array(
			'name'          => 'Categorias',
			'singular_name' => 'Categoria',
		),
		'public'            => true,
		'publicly_queryable' => false,
		'show_ui'           => true,
		'show_admin_column' => true,
		// Não hierárquica: permite categorias de usuários diferentes com o mesmo nome.
		'hierarchical'      => false,
	) );

	// Categorias padrão (uma vez).
	if ( get_option( 'pantrylist_default_terms' ) !== '1' ) {
		foreach ( array( 'Geladeira', 'Despensa', 'Limpeza' ) as $name ) {
			if ( ! term_exists( $name, 'pl_categoria' ) ) {
				wp_insert_term( $name, 'pl_categoria' );
			}
		}
		update_option( 'pantrylist_default_terms', '1' );
	}
} );

/* ---------- Campos da categoria no painel (Estoque > Categorias) ---------- */

function pantrylist_category_meta_fields() {
	return array(
		'pl_icone'  => array( 'Ícone do menu (URL)', 'Imagem quadrada da Biblioteca de mídia, mostrada no menu lateral. Vazio = ícone padrão.' ),
		'pl_imagem' => array( 'Imagem do cartão (URL)', 'Imagem larga da Biblioteca de mídia, mostrada no cartão da tela inicial. Vazio = imagem padrão.' ),
	);
}

add_action( 'pl_categoria_edit_form_fields', function ( $term ) {
	foreach ( pantrylist_category_meta_fields() as $key => $field ) {
		printf(
			'<tr class="form-field"><th scope="row"><label for="%1$s">%2$s</label></th><td><input name="%1$s" id="%1$s" type="text" value="%3$s"><p class="description">%4$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $field[0] ),
			esc_attr( get_term_meta( $term->term_id, $key, true ) ),
			esc_html( $field[1] )
		);
	}
} );

add_action( 'edited_pl_categoria', function ( $term_id ) {
	if ( ! current_user_can( 'manage_categories' ) ) {
		return;
	}
	foreach ( array_keys( pantrylist_category_meta_fields() ) as $key ) {
		if ( isset( $_POST[ $key ] ) ) {
			update_term_meta( $term_id, $key, esc_url_raw( wp_unslash( $_POST[ $key ] ) ) );
		}
	}
} );

/* ---------- Leitura ---------- */

/** Imagem padrão da categoria ($tipo: icone | imagem), da Biblioteca de mídia. */
function pantrylist_category_default_image( $tipo, $slug ) {
	$id = (int) get_option( "pantrylist_{$tipo}_{$slug}", 0 );
	if ( ! $id ) {
		$id = (int) get_option( "pantrylist_{$tipo}_padrao", 0 );
	}
	return $id ? (string) wp_get_attachment_url( $id ) : '';
}

/**
 * Categorias visíveis ao usuário atual: [ ['id','slug','nome','icone','imagem','dono'], ... ].
 * Sem dono = padrão (para todos); com dono = criada por aquele usuário, só ele vê.
 */
function pantrylist_categories() {
	static $cache = array();
	$user = get_current_user_id();
	if ( isset( $cache[ $user ] ) ) {
		return $cache[ $user ];
	}
	$terms = get_terms( array( 'taxonomy' => 'pl_categoria', 'hide_empty' => false, 'orderby' => 'term_id' ) );
	$out   = array();
	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		$owner = (int) get_term_meta( $term->term_id, 'pl_owner', true );
		if ( $owner && $owner !== $user ) {
			continue;
		}
		$icone  = (string) get_term_meta( $term->term_id, 'pl_icone', true );
		$imagem = (string) get_term_meta( $term->term_id, 'pl_imagem', true );
		$out[]  = array(
			'id'     => (int) $term->term_id,
			'slug'   => $term->slug,
			'nome'   => $term->name,
			'icone'  => $icone ? $icone : pantrylist_category_default_image( 'icone', $term->slug ),
			'imagem' => $imagem ? $imagem : pantrylist_category_default_image( 'imagem', $term->slug ),
			'dono'   => $owner,
		);
	}
	return $cache[ $user ] = $out;
}

function pantrylist_category_by( $field, $value ) {
	foreach ( pantrylist_categories() as $cat ) {
		if ( (string) $cat[ $field ] === (string) $value ) {
			return $cat;
		}
	}
	return null;
}

/** Monta o array de um item a partir do post. */
function pantrylist_item_from_post( $post ) {
	$terms = wp_get_post_terms( $post->ID, 'pl_categoria' );
	$term  = is_array( $terms ) && $terms ? $terms[0] : null;
	return array(
		'id'             => (int) $post->ID,
		'nome'           => $post->post_title,
		'categoria'      => $term ? $term->name : '',
		'categoria_slug' => $term ? $term->slug : '',
		'categoria_id'   => $term ? (int) $term->term_id : 0,
		'quantidade'     => (int) get_post_meta( $post->ID, 'quantidade', true ),
		'minimo'         => (int) get_post_meta( $post->ID, 'estoque_minimo', true ),
		'data_compra'    => (string) get_post_meta( $post->ID, 'data_compra', true ),
		'validade'       => (string) get_post_meta( $post->ID, 'validade', true ),
		'observacao'     => (string) get_post_meta( $post->ID, 'observacao', true ),
	);
}

/** Itens do usuário, ordenados pela validade (o que vence antes primeiro). $fresh relê depois de alterações. */
function pantrylist_stock_items( $user_id, $fresh = false ) {
	static $cache = array();
	if ( ! $user_id ) {
		return array();
	}
	if ( ! $fresh && isset( $cache[ $user_id ] ) ) {
		return $cache[ $user_id ];
	}
	$posts = get_posts( array(
		'post_type'      => 'pl_item',
		'author'         => $user_id,
		'posts_per_page' => 500,
		'post_status'    => 'publish',
		'orderby'        => 'title',
		'order'          => 'ASC',
	) );
	$items = array_map( 'pantrylist_item_from_post', $posts );
	usort( $items, function ( $a, $b ) {
		$da = pantrylist_days_to_expire( $a['validade'] );
		$db = pantrylist_days_to_expire( $b['validade'] );
		return ( null === $da ? PHP_INT_MAX : $da ) <=> ( null === $db ? PHP_INT_MAX : $db );
	} );
	return $cache[ $user_id ] = $items;
}

/** Item do usuário atual pelo ID (null se não existir ou for de outra pessoa). */
function pantrylist_get_own_item( $id ) {
	$post = $id ? get_post( $id ) : null;
	if ( ! $post || 'pl_item' !== $post->post_type || 'publish' !== $post->post_status || (int) $post->post_author !== get_current_user_id() ) {
		return null;
	}
	return pantrylist_item_from_post( $post );
}

/**
 * Item mostrado agora: o do Loop Grid (dentro de um Loop Item) ou o da URL (?id=).
 * No editor do Elementor, sem ?id, usa o primeiro item do estoque como exemplo.
 */
function pantrylist_current_item() {
	$post = get_post();
	if ( $post && 'pl_item' === $post->post_type ) {
		return pantrylist_item_from_post( $post );
	}
	if ( ! empty( $_GET['id'] ) ) {
		return pantrylist_get_own_item( absint( $_GET['id'] ) );
	}
	if ( isset( $_GET['elementor-preview'] ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX && isset( $_REQUEST['action'] ) && 'elementor_ajax' === $_REQUEST['action'] ) ) {
		$items = pantrylist_stock_items( get_current_user_id() );
		return $items ? $items[0] : null;
	}
	return null;
}

/** Dias até a validade (negativo = vencido) ou null sem data. */
function pantrylist_days_to_expire( $date ) {
	if ( ! $date ) {
		return null;
	}
	$expire = date_create_immutable( $date, wp_timezone() );
	if ( ! $expire ) {
		return null;
	}
	$today = new DateTimeImmutable( 'today', wp_timezone() );
	return (int) $today->diff( $expire->setTime( 0, 0 ) )->format( '%r%a' );
}

/** Situação da validade: [status, texto, cor] — vencido | vencendo (até 5 dias) | emdia. */
function pantrylist_expiry_status( $validade ) {
	$days = pantrylist_days_to_expire( $validade );
	if ( null === $days ) {
		return array( 'emdia', 'Sem validade', 'green' );
	}
	if ( $days < 0 ) {
		return array( 'vencido', -1 === $days ? 'Venceu ontem' : sprintf( 'Vencido há %d dias', -$days ), 'red' );
	}
	if ( $days <= 5 ) {
		if ( 0 === $days ) {
			return array( 'vencendo', 'Vence hoje', 'amber' );
		}
		return array( 'vencendo', 1 === $days ? 'Vence amanhã' : sprintf( 'Vence em %d dias', $days ), 'amber' );
	}
	return array( 'emdia', 'Tudo em dia', 'green' );
}

/** Situação do estoque: [texto, cor]. */
function pantrylist_stock_status( $item ) {
	if ( $item['quantidade'] <= 0 ) {
		return array( 'Em falta', 'red' );
	}
	if ( $item['quantidade'] <= $item['minimo'] ) {
		return array( 'Baixo estoque', 'amber' );
	}
	return array( 'Estoque ok', 'green' );
}

/** Situação do item nas listas: [status, texto, cor]. Em falta vem antes da validade. */
function pantrylist_item_state( $item ) {
	if ( $item['quantidade'] <= 0 ) {
		return array( 'falta', 'Em falta', 'red' );
	}
	return pantrylist_expiry_status( $item['validade'] );
}

function pantrylist_units( $n ) {
	return sprintf( '%d %s', $n, 1 === (int) $n ? 'unidade' : 'unidades' );
}

function pantrylist_date_br( $date ) {
	return $date ? mysql2date( 'd/m/Y', $date ) : '—';
}

/** Texto colorido pela situação (classes pl-c-red/amber/green/muted do CSS personalizado do site). */
function pantrylist_colored( $text, $color ) {
	return '<span class="pl-c-' . esc_attr( $color ) . '">' . esc_html( $text ) . '</span>';
}

/** Quantos itens o usuário tem por categoria: [term_id => n]. */
function pantrylist_category_counts( $user_id ) {
	$counts = array();
	foreach ( pantrylist_stock_items( $user_id ) as $item ) {
		$counts[ $item['categoria_id'] ] = ( isset( $counts[ $item['categoria_id'] ] ) ? $counts[ $item['categoria_id'] ] : 0 ) + 1;
	}
	return $counts;
}

/** Categoria "atual" (?cat=, categoria do item aberto ou do item em edição). */
function pantrylist_current_category_slug() {
	if ( ! empty( $_GET['cat'] ) ) {
		return sanitize_title( wp_unslash( $_GET['cat'] ) );
	}
	if ( ! empty( $_GET['id'] ) ) {
		$item = pantrylist_get_own_item( absint( $_GET['id'] ) );
		return $item ? $item['categoria_slug'] : '';
	}
	return '';
}

function pantrylist_category_url( $slug ) {
	return add_query_arg( 'cat', $slug, pantrylist_url( 'app/categoria' ) );
}

function pantrylist_item_url( $id ) {
	return add_query_arg( 'id', (int) $id, pantrylist_url( 'app/item' ) );
}

function pantrylist_new_category_url() {
	return pantrylist_url( 'app/nova-categoria' );
}

/** Filtros da tela de categoria vindos da URL: cat (slug ou "todos"), busca, status, estoque (sem|baixo). */
function pantrylist_list_filters() {
	$get = function ( $key ) {
		return isset( $_GET[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) : '';
	};
	$filters = array(
		'cat'     => sanitize_title( $get( 'cat' ) ),
		'busca'   => mb_substr( $get( 'busca' ), 0, 60 ),
		'status'  => in_array( $get( 'status' ), array( 'vencido', 'vencendo', 'emdia', 'falta' ), true ) ? $get( 'status' ) : '',
		'estoque' => in_array( $get( 'estoque' ), array( 'sem', 'baixo' ), true ) ? $get( 'estoque' ) : '',
	);
	// Busca e filtro de estoque olham todas as categorias.
	$filters['todos'] = 'todos' === $filters['cat'] || '' !== $filters['busca'] || '' !== $filters['estoque'];
	return $filters;
}

/** Categoria da tela de categoria (null = todas). Sem ?cat válido, a primeira. */
function pantrylist_screen_category() {
	$filters = pantrylist_list_filters();
	if ( $filters['todos'] ) {
		return null;
	}
	$cat = pantrylist_category_by( 'slug', $filters['cat'] );
	if ( ! $cat ) {
		$cats = pantrylist_categories();
		$cat  = $cats ? $cats[0] : null;
	}
	return $cat;
}

/** Itens da tela de categoria, com os filtros da URL. $grupo: 'presentes' | 'falta' | 'todos'. */
function pantrylist_screen_items( $grupo = 'todos' ) {
	$filters = pantrylist_list_filters();
	$cat     = pantrylist_screen_category();
	return array_values( array_filter( pantrylist_stock_items( get_current_user_id() ), function ( $item ) use ( $cat, $filters, $grupo ) {
		if ( $cat && $item['categoria_id'] !== $cat['id'] ) {
			return false;
		}
		if ( '' !== $filters['busca'] && false === mb_stripos( $item['nome'], $filters['busca'] ) ) {
			return false;
		}
		if ( 'sem' === $filters['estoque'] && $item['quantidade'] > 0 ) {
			return false;
		}
		if ( 'baixo' === $filters['estoque'] && ( $item['quantidade'] <= 0 || $item['quantidade'] > $item['minimo'] ) ) {
			return false;
		}
		if ( $filters['status'] && pantrylist_item_state( $item )[0] !== $filters['status'] ) {
			return false;
		}
		if ( 'presentes' === $grupo && $item['quantidade'] <= 0 ) {
			return false;
		}
		if ( 'falta' === $grupo && $item['quantidade'] > 0 ) {
			return false;
		}
		return true;
	} ) );
}

/** URL da tela de categoria mantendo a categoria atual e trocando um filtro. */
function pantrylist_filter_url( $args ) {
	$filters = pantrylist_list_filters();
	$base    = array_filter( array(
		'cat'     => $filters['cat'] ? $filters['cat'] : ( pantrylist_screen_category() ? pantrylist_screen_category()['slug'] : 'todos' ),
		'busca'   => $filters['busca'],
		'estoque' => $filters['estoque'],
	) );
	return add_query_arg( array_merge( $base, $args ), pantrylist_url( 'app/categoria' ) );
}

/** Números do painel inicial. */
function pantrylist_dashboard_data( $items ) {
	$data = array( 'vencidos' => 0, 'vencendo' => 0, 'sem' => 0, 'baixo' => 0, 'por_cat' => array(), 'repor' => array() );
	foreach ( $items as $item ) {
		$status = pantrylist_item_state( $item );
		$cat    = $item['categoria_id'];
		if ( ! isset( $data['por_cat'][ $cat ] ) ) {
			$data['por_cat'][ $cat ] = array( 'itens' => 0, 'vencido' => 0, 'vencendo' => 0, 'falta' => 0 );
		}
		$data['por_cat'][ $cat ]['itens']++;
		if ( 'falta' === $status[0] ) {
			$data['por_cat'][ $cat ]['falta']++;
		}
		if ( 'vencido' === $status[0] || 'vencendo' === $status[0] ) {
			$data[ 'vencido' === $status[0] ? 'vencidos' : 'vencendo' ]++;
			$data['por_cat'][ $cat ][ $status[0] ]++;
		}
		if ( $item['quantidade'] <= 0 ) {
			$data['sem']++;
			$data['repor'][] = $item;
		} elseif ( $item['quantidade'] <= $item['minimo'] ) {
			$data['baixo']++;
			$data['repor'][] = $item;
		}
	}
	return $data;
}

/** Lista de nomes curta: "A, B, C e mais 2". */
function pantrylist_names_summary( $items, $max = 4 ) {
	$names = wp_list_pluck( array_slice( $items, 0, $max ), 'nome' );
	$rest  = count( $items ) - count( $names );
	return implode( ', ', $names ) . ( $rest > 0 ? sprintf( ' e mais %d', $rest ) : '' );
}

/* ---------- Ações por link assinado (admin-post.php) ---------- */

/** Link para uma ação do PantryList, com nonce "<ação>_<id>". */
function pantrylist_action_url( $action, $id, $args = array() ) {
	return wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action, 'item_id' => (int) $id ), $args ), admin_url( 'admin-post.php' ) ), $action . '_' . (int) $id );
}

function pantrylist_valid_date( $value ) {
	$value = sanitize_text_field( wp_unslash( (string) $value ) );
	return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) && date_create( $value ) ? $value : '';
}

// "Acabou": zera a quantidade com um toque.
add_action( 'admin_post_pl_item_acabou', function () {
	$id = absint( isset( $_REQUEST['item_id'] ) ? $_REQUEST['item_id'] : 0 );
	check_admin_referer( 'pl_item_acabou_' . $id );
	if ( ! pantrylist_get_own_item( $id ) ) {
		wp_die( 'Item não encontrado.', '', array( 'response' => 404 ) );
	}
	update_post_meta( $id, 'quantidade', 0 );
	wp_safe_redirect( add_query_arg( 'acabou', '1', pantrylist_item_url( $id ) ) );
	exit;
} );

add_action( 'admin_post_pl_delete_item', function () {
	$id = absint( isset( $_REQUEST['item_id'] ) ? $_REQUEST['item_id'] : 0 );
	check_admin_referer( 'pl_delete_item_' . $id );
	$item = pantrylist_get_own_item( $id );
	if ( ! $item ) {
		wp_die( 'Item não encontrado.', '', array( 'response' => 404 ) );
	}
	wp_delete_post( $id, true );
	wp_safe_redirect( add_query_arg( 'excluido', '1', $item['categoria_slug'] ? pantrylist_category_url( $item['categoria_slug'] ) : pantrylist_url( 'app' ) ) );
	exit;
} );

/**
 * Excluir categoria criada pelo próprio usuário (as padrão, não).
 * ?destino=<id da categoria> move os itens; ?destino=excluir apaga os itens junto.
 */
add_action( 'admin_post_pl_delete_category', function () {
	$id = absint( isset( $_REQUEST['item_id'] ) ? $_REQUEST['item_id'] : 0 );
	check_admin_referer( 'pl_delete_category_' . $id );
	$cat  = pantrylist_category_by( 'id', $id );
	$user = get_current_user_id();
	if ( ! $cat || $cat['dono'] !== $user ) {
		wp_die( 'Categoria não encontrada.', '', array( 'response' => 404 ) );
	}
	$destino = isset( $_REQUEST['destino'] ) ? sanitize_key( $_REQUEST['destino'] ) : '';
	$items   = array_filter( pantrylist_stock_items( $user ), function ( $item ) use ( $id ) {
		return $item['categoria_id'] === $id;
	} );

	if ( $items && 'excluir' === $destino ) {
		pantrylist_transacao( function () use ( $items, $id ) {
			foreach ( $items as $item ) {
				wp_delete_post( $item['id'], true );
			}
			wp_delete_term( $id, 'pl_categoria' );
		} );
		wp_safe_redirect( add_query_arg( array( 'cat_excluida' => rawurlencode( $cat['nome'] ), 'itens_excluidos' => count( $items ) ), pantrylist_url( 'app' ) ) );
		exit;
	}
	if ( $items ) {
		$dest = pantrylist_category_by( 'id', absint( $destino ) );
		if ( ! $dest || $dest['id'] === $id ) {
			wp_safe_redirect( add_query_arg( array( 'cat' => $cat['slug'], 'cat_erro' => '1' ), pantrylist_url( 'app/categoria' ) ) );
			exit;
		}
		pantrylist_transacao( function () use ( $items, $id, $dest ) {
			foreach ( $items as $item ) {
				wp_set_object_terms( $item['id'], array( $dest['id'] ), 'pl_categoria' );
			}
			wp_delete_term( $id, 'pl_categoria' );
		} );
		wp_safe_redirect( add_query_arg( array( 'cat' => $dest['slug'], 'cat_excluida' => rawurlencode( $cat['nome'] ) ), pantrylist_url( 'app/categoria' ) ) );
		exit;
	}
	wp_delete_term( $id, 'pl_categoria' );
	wp_safe_redirect( add_query_arg( 'cat_excluida', rawurlencode( $cat['nome'] ), pantrylist_url( 'app' ) ) );
	exit;
} );

// Categorias do usuário, para o diálogo "para onde vão os itens" ao excluir uma categoria.
add_action( 'rest_api_init', function () {
	register_rest_route( 'pantrylist/v1', '/categorias', array(
		'methods'             => 'GET',
		'permission_callback' => 'is_user_logged_in',
		'callback'            => function ( WP_REST_Request $request ) {
			$counts = pantrylist_category_counts( get_current_user_id() );
			return array_map( function ( $cat ) use ( $counts ) {
				return array( 'id' => $cat['id'], 'nome' => $cat['nome'], 'itens' => isset( $counts[ $cat['id'] ] ) ? $counts[ $cat['id'] ] : 0 );
			}, pantrylist_categories() );
		},
	) );
} );




