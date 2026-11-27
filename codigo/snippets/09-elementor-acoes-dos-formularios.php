<?php
// Snippet #13 do plugin Code Snippets: "PantryList · 9 Elementor: ações dos formulários" (tabela wp_snippets, coluna code).

/**
 * PantryList · 9 Elementor: ações dos formulários.
 *
 * No widget Formulário do Elementor Pro, em "Ações após o envio", escolha uma ação "PantryList: ...".
 * Cada ação lê os campos pelo "ID" do campo (aba Avançado do campo):
 *   Entrar ............ email, senha, lembrar
 *   Criar conta ....... nome, email, senha, senha2, aceite
 *   Salvar item ....... item_id (oculto), nome, categoria, quantidade, minimo, compra, validade, observacao
 *   Nova categoria .... nome
 *   Lista: adicionar .. nome
 *   Minha conta ....... nome, email
 *   Trocar senha ...... atual, nova, nova2
 * O campo de ID "categoria" (tipo Seleção) recebe as categorias do usuário automaticamente.
 * Em caso de erro, a mensagem aparece no próprio formulário; em caso de sucesso, a página muda.
 */

add_action( 'elementor_pro/forms/actions/register', function ( $registrar ) {

	/** Base: lê os campos pelo ID e devolve erro ou redireciona. */
	abstract class PantryList_Acao_Form extends \ElementorPro\Modules\Forms\Classes\Action_Base {
		/** @var array */
		protected $campos = array();
		/** @var \ElementorPro\Modules\Forms\Classes\Ajax_Handler */
		protected $ajax;

		/** Processa os campos; devolve a URL de destino, ou chama erro() e devolve ''. */
		abstract protected function processar();

		public function run( $record, $ajax_handler ) {
			$this->ajax   = $ajax_handler;
			$this->campos = array();
			foreach ( (array) $record->get( 'fields' ) as $id => $field ) {
				$this->campos[ $id ] = is_array( $field['raw_value'] ?? null ) ? '' : (string) ( $field['raw_value'] ?? $field['value'] ?? '' );
			}
			$url = $this->processar();
			if ( $url ) {
				$ajax_handler->add_response_data( 'redirect_url', $url );
			}
		}

		protected function campo( $id ) {
			return isset( $this->campos[ $id ] ) ? trim( wp_unslash( $this->campos[ $id ] ) ) : '';
		}

		protected function erro( $mensagem ) {
			$this->ajax->add_error_message( $mensagem );
			return '';
		}

		protected function logado() {
			return is_user_logged_in() ? true : $this->erro( 'Sua sessão expirou. Entre de novo.' );
		}

		public function register_settings_section( $widget ) {}

		public function on_export( $element ) {
			return $element;
		}
	}

	class PantryList_Acao_Entrar extends PantryList_Acao_Form {
		public function get_name() { return 'pl_entrar'; }
		public function get_label() { return 'PantryList: entrar'; }
		protected function processar() {
			$user = wp_signon( array(
				'user_login'    => $this->campo( 'email' ),
				'user_password' => isset( $this->campos['senha'] ) ? (string) $this->campos['senha'] : '',
				'remember'      => '' !== $this->campo( 'lembrar' ),
			), is_ssl() );
			if ( is_wp_error( $user ) ) {
				return $this->erro( 'E-mail ou senha incorretos. Tente novamente.' );
			}
			return pantrylist_url( 'app' );
		}
	}

	class PantryList_Acao_Cadastro extends PantryList_Acao_Form {
		public function get_name() { return 'pl_cadastro'; }
		public function get_label() { return 'PantryList: criar conta'; }
		protected function processar() {
			$erros  = pantrylist_register_errors();
			$nome   = sanitize_text_field( $this->campo( 'nome' ) );
			$email  = sanitize_email( $this->campo( 'email' ) );
			$senha  = isset( $this->campos['senha'] ) ? (string) $this->campos['senha'] : '';
			$senha2 = isset( $this->campos['senha2'] ) ? (string) $this->campos['senha2'] : '';

			if ( '' === $nome ) {
				return $this->erro( $erros['nome'] );
			}
			if ( ! is_email( $email ) ) {
				return $this->erro( $erros['email'] );
			}
			if ( email_exists( $email ) || username_exists( $email ) ) {
				return $this->erro( $erros['existe'] );
			}
			if ( mb_strlen( $senha ) < 8 ) {
				return $this->erro( $erros['senha'] );
			}
			if ( $senha !== $senha2 ) {
				return $this->erro( $erros['confirma'] );
			}
			if ( '' === $this->campo( 'aceite' ) ) {
				return $this->erro( $erros['termos'] );
			}

			$parts   = preg_split( '/\s+/', $nome, 2 );
			$user_id = wp_insert_user( array(
				'user_login'   => $email,
				'user_email'   => $email,
				'user_pass'    => $senha,
				'display_name' => $nome,
				'nickname'     => $parts[0],
				'first_name'   => $parts[0],
				'last_name'    => isset( $parts[1] ) ? $parts[1] : '',
				'role'         => get_option( 'default_role', 'subscriber' ),
			) );
			if ( is_wp_error( $user_id ) ) {
				error_log( 'PantryList cadastro: ' . $user_id->get_error_message() );
				return $this->erro( $erros['criar'] );
			}
			update_user_meta( $user_id, 'pl_termos_aceitos', current_time( 'mysql' ) );
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, true );
			do_action( 'wp_login', $email, get_userdata( $user_id ) );
			return pantrylist_url( 'app' );
		}
	}

	class PantryList_Acao_Salvar_Item extends PantryList_Acao_Form {
		public function get_name() { return 'pl_salvar_item'; }
		public function get_label() { return 'PantryList: salvar item'; }
		protected function processar() {
			if ( ! $this->logado() ) {
				return '';
			}
			$id   = absint( $this->campo( 'item_id' ) );
			$item = $id ? pantrylist_get_own_item( $id ) : null;
			if ( $id && ! $item ) {
				return $this->erro( 'Item não encontrado.' );
			}
			$nome = sanitize_text_field( $this->campo( 'nome' ) );
			$cat  = pantrylist_category_by( 'id', absint( $this->campo( 'categoria' ) ) );
			if ( '' === $nome ) {
				return $this->erro( 'Informe o nome do produto.' );
			}
			if ( ! $cat ) {
				return $this->erro( 'Selecione uma categoria.' );
			}

			$postarr = array( 'post_type' => 'pl_item', 'post_status' => 'publish', 'post_title' => mb_substr( $nome, 0, 120 ) );
			if ( $id ) {
				$postarr['ID'] = $id;
				$result        = wp_update_post( $postarr, true );
			} else {
				$postarr['post_author'] = get_current_user_id();
				$result                 = wp_insert_post( $postarr, true );
			}
			if ( is_wp_error( $result ) ) {
				return $this->erro( 'Não foi possível salvar o item. Tente de novo.' );
			}
			$id = (int) $result;
			wp_set_object_terms( $id, array( $cat['id'] ), 'pl_categoria' );
			update_post_meta( $id, 'quantidade', max( 0, (int) $this->campo( 'quantidade' ) ) );
			update_post_meta( $id, 'estoque_minimo', max( 0, (int) $this->campo( 'minimo' ) ) );
			update_post_meta( $id, 'data_compra', pantrylist_valid_date( $this->campo( 'compra' ) ) );
			update_post_meta( $id, 'validade', pantrylist_valid_date( $this->campo( 'validade' ) ) );
			update_post_meta( $id, 'observacao', mb_substr( sanitize_textarea_field( $this->campo( 'observacao' ) ), 0, 120 ) );
			return add_query_arg( 'salvo', '1', pantrylist_item_url( $id ) );
		}
	}

	class PantryList_Acao_Nova_Categoria extends PantryList_Acao_Form {
		public function get_name() { return 'pl_nova_categoria'; }
		public function get_label() { return 'PantryList: nova categoria'; }
		protected function processar() {
			if ( ! $this->logado() ) {
				return '';
			}
			$nome = mb_substr( sanitize_text_field( $this->campo( 'nome' ) ), 0, 40 );
			if ( '' === $nome ) {
				return $this->erro( 'Informe um nome válido para a categoria.' );
			}
			// Já existe uma categoria visível com esse nome? Vai para ela.
			foreach ( pantrylist_categories() as $cat ) {
				if ( 0 === strcasecmp( remove_accents( $cat['nome'] ), remove_accents( $nome ) ) ) {
					return pantrylist_category_url( $cat['slug'] );
				}
			}
			$user = get_current_user_id();
			$term = wp_insert_term( $nome, 'pl_categoria', array( 'slug' => sanitize_title( $nome . '-' . $user ) ) );
			if ( is_wp_error( $term ) ) {
				return $this->erro( 'Não foi possível criar a categoria. Tente outro nome.' );
			}
			update_term_meta( $term['term_id'], 'pl_owner', $user );
			return add_query_arg( array( 'cat' => get_term( $term['term_id'] )->slug, 'criada' => '1' ), pantrylist_url( 'app/categoria' ) );
		}
	}

	class PantryList_Acao_Lista_Adicionar extends PantryList_Acao_Form {
		public function get_name() { return 'pl_lista_adicionar'; }
		public function get_label() { return 'PantryList: adicionar à lista de compras'; }
		protected function processar() {
			if ( ! $this->logado() ) {
				return '';
			}
			if ( ! pantrylist_list_add( get_current_user_id(), $this->campo( 'nome' ), 1 ) ) {
				return $this->erro( 'Não foi possível adicionar este item.' );
			}
			return pantrylist_url( 'app/lista' );
		}
	}

	class PantryList_Acao_Minha_Conta extends PantryList_Acao_Form {
		public function get_name() { return 'pl_minha_conta'; }
		public function get_label() { return 'PantryList: salvar minha conta'; }
		protected function processar() {
			if ( ! $this->logado() ) {
				return '';
			}
			$user  = wp_get_current_user();
			$nome  = sanitize_text_field( $this->campo( 'nome' ) );
			$email = sanitize_email( $this->campo( 'email' ) );
			if ( '' === $nome ) {
				return $this->erro( 'Informe seu nome.' );
			}
			if ( ! is_email( $email ) ) {
				return $this->erro( 'Informe um e-mail válido.' );
			}
			$owner = email_exists( $email );
			if ( $owner && (int) $owner !== $user->ID ) {
				return $this->erro( 'Este e-mail já é usado por outra conta.' );
			}
			$parts  = preg_split( '/\s+/', $nome, 2 );
			$result = wp_update_user( array(
				'ID'           => $user->ID,
				'display_name' => $nome,
				'first_name'   => $parts[0],
				'last_name'    => isset( $parts[1] ) ? $parts[1] : '',
				'user_email'   => $email,
			) );
			return is_wp_error( $result ) ? $this->erro( 'Não foi possível salvar. Tente de novo.' ) : add_query_arg( 'salvo', '1', pantrylist_settings_url( 'conta' ) );
		}
	}

	class PantryList_Acao_Senha extends PantryList_Acao_Form {
		public function get_name() { return 'pl_senha'; }
		public function get_label() { return 'PantryList: trocar senha'; }
		protected function processar() {
			if ( ! $this->logado() ) {
				return '';
			}
			$user  = wp_get_current_user();
			$atual = isset( $this->campos['atual'] ) ? (string) $this->campos['atual'] : '';
			$nova  = isset( $this->campos['nova'] ) ? (string) $this->campos['nova'] : '';
			$conf  = isset( $this->campos['nova2'] ) ? (string) $this->campos['nova2'] : '';
			if ( ! wp_check_password( $atual, $user->user_pass, $user->ID ) ) {
				return $this->erro( 'A senha atual está incorreta.' );
			}
			if ( mb_strlen( $nova ) < 8 ) {
				return $this->erro( 'A nova senha precisa ter pelo menos 8 caracteres.' );
			}
			if ( $nova !== $conf ) {
				return $this->erro( 'As novas senhas não conferem.' );
			}
			wp_set_password( $nova, $user->ID );
			// wp_set_password encerra as sessões; mantém o usuário logado neste aparelho.
			wp_set_current_user( $user->ID );
			wp_set_auth_cookie( $user->ID, true );
			return add_query_arg( 'salvo', '1', pantrylist_settings_url( 'seguranca' ) );
		}
	}

	foreach ( array( 'Entrar', 'Cadastro', 'Salvar_Item', 'Nova_Categoria', 'Lista_Adicionar', 'Minha_Conta', 'Senha' ) as $nome ) {
		$classe = 'PantryList_Acao_' . $nome;
		$registrar->register( new $classe() );
	}
} );

// Campo "categoria" (Seleção): opções = categorias do usuário; já vem marcada a do item ou da tela.
add_filter( 'elementor_pro/forms/render/item', function ( $item, $index, $form ) {
	if ( 'select' !== $item['field_type'] || 'categoria' !== ( isset( $item['custom_id'] ) ? $item['custom_id'] : '' ) ) {
		return $item;
	}
	$atual = '';
	$editando = ! empty( $_GET['id'] ) ? pantrylist_get_own_item( absint( $_GET['id'] ) ) : null;
	$slug     = $editando ? $editando['categoria_slug'] : pantrylist_current_category_slug();
	$linhas   = array( 'Selecione uma categoria|' );
	foreach ( pantrylist_categories() as $cat ) {
		$linhas[] = str_replace( '|', ' ', $cat['nome'] ) . '|' . $cat['id'];
		if ( $cat['slug'] === $slug ) {
			$atual = (string) $cat['id'];
		}
	}
	$item['field_options'] = implode( "\n", $linhas );
	$item['field_value']   = $atual;
	return $item;
}, 10, 3 );


