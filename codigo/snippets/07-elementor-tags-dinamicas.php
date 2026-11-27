<?php
// Snippet #11 do plugin Code Snippets: "PantryList · 7 Elementor: tags dinâmicas" (tabela wp_snippets, coluna code).

/**
 * PantryList · 7 Elementor: tags dinâmicas (grupo "PantryList" no seletor de tags).
 *
 * Use nos widgets nativos (Título, Texto, Botão, Imagem, Container com link, campos de Formulário):
 * - Texto:  Usuário logado, Data de hoje, Painel (números), Item, Histórico do item, Categoria, Lista de compras,
 *           Aviso da página, Notificações, Versão do app.
 * - Link:   Link do app, Link do item, Link da categoria.
 * - Imagem: Foto do item, Imagem da categoria.
 *
 * "Item" e "Foto do item" usam o post do Loop Grid; fora de um loop, o item da URL (?id=).
 * "Categoria" usa a categoria do Loop Grid de categorias; fora dele, a da tela (?cat=).
 */

add_action( 'elementor/dynamic_tags/register', function ( $tags ) {
	$tags->register_group( 'pantrylist', array( 'title' => 'PantryList' ) );

	/** Base das tags de texto: um controle "Campo" (select) e valor(campo). */
	abstract class PantryList_Tag_Texto extends \Elementor\Core\DynamicTags\Tag {
		/** [chave => rótulo] do controle "Campo"; vazio = sem controle. */
		protected function campos() {
			return array();
		}

		abstract protected function valor( $campo );

		public function get_group() {
			return 'pantrylist';
		}

		public function get_categories() {
			return array( \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY, \Elementor\Modules\DynamicTags\Module::NUMBER_CATEGORY, \Elementor\Modules\DynamicTags\Module::POST_META_CATEGORY );
		}

		protected function register_controls() {
			$campos = $this->campos();
			if ( $campos ) {
				$this->add_control( 'campo', array(
					'label'   => 'Campo',
					'type'    => \Elementor\Controls_Manager::SELECT,
					'options' => $campos,
					'default' => key( $campos ),
				) );
			}
		}

		public function render() {
			echo $this->valor( (string) $this->get_settings( 'campo' ) ); // phpcs:ignore -- valor() já escapa.
		}
	}

	/** Base das tags de link. */
	abstract class PantryList_Tag_Link extends \Elementor\Core\DynamicTags\Data_Tag {
		abstract protected function campos();

		abstract protected function url( $campo );

		public function get_group() {
			return 'pantrylist';
		}

		public function get_categories() {
			return array( \Elementor\Modules\DynamicTags\Module::URL_CATEGORY );
		}

		protected function register_controls() {
			$campos = $this->campos();
			$this->add_control( 'campo', array(
				'label'   => 'Destino',
				'type'    => \Elementor\Controls_Manager::SELECT,
				'options' => $campos,
				'default' => key( $campos ),
			) );
		}

		public function get_value( array $options = array() ) {
			return (string) $this->url( (string) $this->get_settings( 'campo' ) );
		}
	}

	/* ---------- Texto ---------- */

	class PantryList_Tag_Usuario extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-usuario'; }
		public function get_title() { return 'Usuário logado'; }
		protected function campos() {
			return array( 'primeiro_nome' => 'Primeiro nome', 'nome' => 'Nome completo', 'email' => 'E-mail', 'iniciais' => 'Iniciais' );
		}
		protected function valor( $campo ) {
			$user = pantrylist_user_data();
			$map  = array( 'primeiro_nome' => 'first_name', 'nome' => 'name', 'email' => 'email', 'iniciais' => 'initials' );
			return esc_html( isset( $map[ $campo ] ) ? $user[ $map[ $campo ] ] : '' );
		}
	}

	class PantryList_Tag_Hoje extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-hoje'; }
		public function get_title() { return 'Data de hoje (por extenso)'; }
		protected function valor( $campo ) {
			$hoje = date_i18n( 'l, j \d\e F' );
			return esc_html( mb_strtoupper( mb_substr( $hoje, 0, 1 ) ) . mb_substr( $hoje, 1 ) );
		}
	}

	class PantryList_Tag_Painel extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-painel'; }
		public function get_title() { return 'Painel (números do estoque)'; }
		protected function campos() {
			return array(
				'vencidos'      => 'Itens vencidos',
				'vencendo'      => 'Próximos a vencer',
				'sem'           => 'Em falta',
				'baixo'         => 'Baixo estoque',
				'atencao'       => 'Frase do bloco Atenção',
				'lista_resumo'  => 'Resumo da lista de compras',
				'lista_placar'  => 'Lista: "3 de 5"',
			);
		}
		protected function valor( $campo ) {
			$user  = get_current_user_id();
			$items = pantrylist_stock_items( $user );
			$data  = pantrylist_dashboard_data( $items );
			switch ( $campo ) {
				case 'atencao':
					if ( ! $items ) {
						return 'Cadastre seus itens para acompanhar validade e estoque';
					}
					return $data['vencidos'] + $data['vencendo'] + $data['sem'] + $data['baixo'] ? 'Alguns itens precisam da sua atenção' : 'Tudo em dia por aqui';
				case 'lista_resumo':
					$list    = pantrylist_list_get( $user );
					$pending = pantrylist_list_pending( $list );
					if ( $pending ) {
						return esc_html( pantrylist_names_summary( $pending ) );
					}
					if ( $data['repor'] ) {
						return esc_html( 'Para repor: ' . pantrylist_names_summary( $data['repor'] ) );
					}
					return $list ? 'Tudo comprado!' : 'Sua lista está vazia.';
				case 'lista_placar':
					$list = pantrylist_list_get( $user );
					return $list ? sprintf( '%d de %d', count( $list ) - count( pantrylist_list_pending( $list ) ), count( $list ) ) : '';
				default:
					// Contadores pelo procedimento pl_resumo_painel (snippet 10); sem ele, o cálculo em PHP.
					$bd = function_exists( 'pantrylist_bd_resumo_painel' ) ? pantrylist_bd_resumo_painel( $user ) : null;
					if ( $bd && isset( $bd[ $campo ] ) ) {
						return (string) $bd[ $campo ];
					}
					return isset( $data[ $campo ] ) ? (string) (int) $data[ $campo ] : '';
			}
		}
	}

	/** Últimas mudanças de quantidade do item (tabela pl_historico, procedimento pl_historico_item). */
	class PantryList_Tag_Historico extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-historico'; }
		public function get_title() { return 'Histórico do item'; }
		protected function campos() {
			return array( 'lista' => 'Últimas mudanças (uma por linha)', 'ultima' => 'Última mudança' );
		}
		protected function valor( $campo ) {
			$item = pantrylist_current_item();
			if ( ! $item || ! function_exists( 'pantrylist_bd_historico_item' ) ) {
				return '';
			}
			$linhas = array();
			foreach ( pantrylist_bd_historico_item( get_current_user_id(), $item['id'], 'ultima' === $campo ? 1 : 5 ) as $h ) {
				$quando = mysql2date( 'd/m/Y H:i', $h['quando'] );
				if ( null === $h['anterior'] ) {
					$texto = sprintf( '%s · cadastrado com %s', $quando, pantrylist_units( $h['nova'] ) );
				} else {
					$texto = sprintf( '%s · de %d para %s', $quando, $h['anterior'], pantrylist_units( $h['nova'] ) );
				}
				$linhas[] = esc_html( $texto );
			}
			return $linhas ? implode( '<br>', $linhas ) : 'Nenhuma mudança registrada ainda.';
		}
	}

	class PantryList_Tag_Item extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-item'; }
		public function get_title() { return 'Item'; }
		protected function campos() {
			return array(
				'nome'            => 'Nome',
				'categoria'       => 'Categoria',
				'situacao'        => 'Situação (colorida)',
				'motivo_reposicao' => 'Motivo para repor (colorido)',
				'quantidade'      => 'Quantidade ("3 unidades")',
				'minimo'          => 'Estoque mínimo ("1 unidade")',
				'data_compra'     => 'Data de compra',
				'validade'        => 'Validade',
				'observacao'      => 'Observação',
				'validade_valor'  => 'Indicador de validade: valor',
				'validade_texto'  => 'Indicador de validade: texto',
				'estoque_valor'   => 'Indicador de estoque: valor',
				'estoque_texto'   => 'Indicador de estoque: texto',
				'form_titulo'     => 'Formulário: título (Novo/Editar item)',
				'form_subtitulo'  => 'Formulário: subtítulo',
				'form_nome'       => 'Formulário: nome (valor do campo)',
				'form_quantidade' => 'Formulário: quantidade (número)',
				'form_minimo'     => 'Formulário: estoque mínimo (número)',
				'form_compra'     => 'Formulário: data de compra (AAAA-MM-DD)',
				'form_validade'   => 'Formulário: validade (AAAA-MM-DD)',
				'form_observacao' => 'Formulário: observação (valor do campo)',
				'form_id'         => 'Formulário: ID do item em edição',
			);
		}
		protected function valor( $campo ) {
			$item = pantrylist_current_item();
			// Formulário de novo item (sem ?id): valores iniciais.
			if ( 0 === strpos( $campo, 'form_' ) && ( ! $item || empty( $_GET['id'] ) ) ) {
				$novo = array(
					'form_titulo'     => 'Novo item',
					'form_subtitulo'  => 'Adicione um item ao seu estoque',
					'form_nome'       => empty( $_GET['nome'] ) ? '' : esc_attr( mb_substr( sanitize_text_field( wp_unslash( $_GET['nome'] ) ), 0, 120 ) ),
					'form_quantidade' => '1',
					'form_minimo'     => '1',
				);
				return isset( $novo[ $campo ] ) ? $novo[ $campo ] : '';
			}
			if ( ! $item ) {
				return '';
			}
			$missing = $item['quantidade'] <= 0;
			switch ( $campo ) {
				case 'nome':
				case 'categoria':
				case 'observacao':
					return esc_html( '' === $item[ $campo ] ? '—' : $item[ $campo ] );
				case 'situacao':
					$state = pantrylist_item_state( $item );
					return pantrylist_colored( $state[1], $state[2] );
				case 'motivo_reposicao':
					$state = pantrylist_item_state( $item );
					if ( 'falta' === $state[0] || 'vencido' === $state[0] ) {
						return pantrylist_colored( 'falta' === $state[0] ? 'Em falta' : 'Vencido', 'red' );
					}
					return pantrylist_colored( 'Baixo estoque', 'amber' );
				case 'quantidade':
					return $missing ? pantrylist_colored( 'Em falta', 'red' ) : esc_html( pantrylist_units( $item['quantidade'] ) );
				case 'minimo':
					return esc_html( pantrylist_units( $item['minimo'] ) );
				case 'data_compra':
					return esc_html( pantrylist_date_br( $item['data_compra'] ) );
				case 'validade':
					return esc_html( $missing ? '—' : pantrylist_date_br( $item['validade'] ) );
				case 'validade_valor':
				case 'validade_texto':
					$days   = pantrylist_days_to_expire( $item['validade'] );
					$status = pantrylist_expiry_status( $item['validade'] );
					if ( $missing ) {
						$v = array( '—', 'Item em falta', 'muted' );
					} elseif ( null === $days ) {
						$v = array( '—', 'Sem validade cadastrada', 'muted' );
					} elseif ( $days < 0 ) {
						$v = array( 'Vencido', 'Venceu em ' . pantrylist_date_br( $item['validade'] ), $status[2] );
					} else {
						$v = array( 0 === $days ? 'Hoje' : sprintf( '%d %s', $days, 1 === $days ? 'dia' : 'dias' ), 'Vence em ' . pantrylist_date_br( $item['validade'] ), $status[2] );
					}
					return 'validade_valor' === $campo ? pantrylist_colored( $v[0], $v[2] ) : esc_html( $v[1] );
				case 'estoque_valor':
					$stock = pantrylist_stock_status( $item );
					return pantrylist_colored( $missing ? 'Em falta' : pantrylist_units( $item['quantidade'] ), $stock[1] );
				case 'estoque_texto':
					$stock = pantrylist_stock_status( $item );
					return esc_html( ( $missing ? 'Acabou' : $stock[0] ) . ' · mínimo ' . $item['minimo'] );
				case 'form_titulo':
					return 'Editar item';
				case 'form_subtitulo':
					return 'Atualize as informações do item';
				case 'form_nome':
					return esc_attr( $item['nome'] );
				case 'form_quantidade':
					return (string) max( 0, $item['quantidade'] );
				case 'form_minimo':
					return (string) max( 0, $item['minimo'] );
				case 'form_compra':
					return esc_attr( $item['data_compra'] );
				case 'form_validade':
					return esc_attr( $item['validade'] );
				case 'form_observacao':
					return esc_attr( $item['observacao'] );
				case 'form_id':
					return (string) $item['id'];
			}
			return '';
		}
	}

	class PantryList_Tag_Categoria extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-categoria'; }
		public function get_title() { return 'Categoria'; }
		protected function campos() {
			return array(
				'nome'           => 'Nome',
				'itens'          => 'Quantidade de itens ("12 itens")',
				'contagem'       => 'Quantidade de itens (só o número)',
				'situacao'       => 'Situação (colorida)',
				'titulo_tela'    => 'Tela de categoria: título',
				'contagem_tela'  => 'Tela de categoria: itens mostrados',
				'buscar_em'      => 'Tela de categoria: "Buscar em ..."',
			);
		}
		protected function valor( $campo ) {
			if ( 'titulo_tela' === $campo || 'contagem_tela' === $campo || 'buscar_em' === $campo ) {
				$filters = pantrylist_list_filters();
				$cat     = pantrylist_screen_category();
				if ( 'contagem_tela' === $campo ) {
					$n = count( pantrylist_screen_items() );
					return sprintf( '%d %s', $n, 1 === $n ? 'item' : 'itens' );
				}
				if ( $cat ) {
					return esc_html( 'buscar_em' === $campo ? 'Buscar em ' . mb_strtolower( $cat['nome'] ) : $cat['nome'] );
				}
				if ( 'buscar_em' === $campo ) {
					return 'Buscar em todos os itens';
				}
				if ( '' !== $filters['busca'] ) {
					return esc_html( sprintf( 'Resultados para “%s”', $filters['busca'] ) );
				}
				return array( 'sem' => 'Em falta', 'baixo' => 'Baixo estoque' )[ $filters['estoque'] ] ?? 'Todos os itens';
			}

			$cat = pantrylist_loop_category();
			if ( ! $cat ) {
				return '';
			}
			$data = pantrylist_dashboard_data( pantrylist_stock_items( get_current_user_id() ) );
			$c    = isset( $data['por_cat'][ $cat['id'] ] ) ? $data['por_cat'][ $cat['id'] ] : array( 'itens' => 0, 'vencido' => 0, 'vencendo' => 0, 'falta' => 0 );
			switch ( $campo ) {
				case 'nome':
					return esc_html( $cat['nome'] );
				case 'contagem':
					return (string) $c['itens'];
				case 'itens':
					return sprintf( '%d %s', $c['itens'], 1 === $c['itens'] ? 'item' : 'itens' );
				case 'situacao':
					if ( ! $c['itens'] ) {
						return pantrylist_colored( 'Nenhum item', 'muted' );
					}
					if ( $c['vencido'] ) {
						return pantrylist_colored( sprintf( '%d %s', $c['vencido'], 1 === $c['vencido'] ? 'vencido' : 'vencidos' ), 'red' );
					}
					if ( $c['falta'] ) {
						return pantrylist_colored( sprintf( '%d em falta', $c['falta'] ), 'red' );
					}
					if ( $c['vencendo'] ) {
						return pantrylist_colored( sprintf( '%d a vencer', $c['vencendo'] ), 'amber' );
					}
					return pantrylist_colored( 'Tudo em dia', 'green' );
			}
			return '';
		}
	}

	class PantryList_Tag_Lista extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-lista'; }
		public function get_title() { return 'Lista de compras'; }
		protected function campos() {
			return array(
				'total'  => 'Total de itens',
				'feitos' => 'Itens comprados',
				'qtd'    => 'Item do loop: quantidade',
				'estado' => 'Item do loop: marcador de comprado (para o JS)',
			);
		}
		protected function valor( $campo ) {
			if ( 'qtd' === $campo || 'estado' === $campo ) {
				$post = get_post();
				if ( ! $post || 'pl_compra' !== $post->post_type ) {
					return 'qtd' === $campo ? '1' : '';
				}
				if ( 'qtd' === $campo ) {
					return (string) max( 1, (int) get_post_meta( $post->ID, 'qtd', true ) );
				}
				return '<span class="pl-estado" data-id="' . (int) $post->ID . '" data-feito="' . ( '1' === get_post_meta( $post->ID, 'feito', true ) ? '1' : '0' ) . '"></span>';
			}
			$summary = pantrylist_list_summary( get_current_user_id() );
			return '<span data-pl-lista="' . esc_attr( $campo ) . '">' . (int) ( 'total' === $campo ? $summary['total'] : $summary['feitos'] ) . '</span>';
		}
	}

	class PantryList_Tag_Aviso extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-aviso'; }
		public function get_title() { return 'Aviso da página (salvo, excluído...)'; }
		protected function valor( $campo ) {
			$g   = function ( $k ) {
				return isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
			};
			$ok  = array();
			$err = array();
			if ( $g( 'salvo' ) ) {
				$ok[] = is_page( 'conta' ) ? 'Dados atualizados.' : ( is_page( 'seguranca' ) ? 'Senha alterada.' : 'Item salvo.' );
			}
			if ( $g( 'acabou' ) ) {
				$ok[] = 'Item marcado como em falta.';
			}
			if ( $g( 'excluido' ) ) {
				$ok[] = 'Item excluído.';
			}
			if ( $g( 'criada' ) ) {
				$ok[] = 'Categoria criada.';
			}
			if ( $g( 'adicionado' ) ) {
				$ok[] = sprintf( '“%s” foi adicionado à lista de compras.', $g( 'adicionado' ) );
			}
			if ( $g( 'cat_excluida' ) ) {
				$n    = absint( $g( 'itens_excluidos' ) );
				$ok[] = $n ? sprintf( 'Categoria “%s” e %d %s excluídos.', $g( 'cat_excluida' ), $n, 1 === $n ? 'item' : 'itens' ) : sprintf( 'Categoria “%s” excluída.', $g( 'cat_excluida' ) );
			}
			if ( $g( 'cat_erro' ) ) {
				$err[] = 'Escolha para qual categoria os itens devem ir antes de excluir.';
			}
			$html = '';
			foreach ( $ok as $msg ) {
				$html .= '<p class="pl-aviso pl-aviso--ok" role="status">' . esc_html( $msg ) . '</p>';
			}
			foreach ( $err as $msg ) {
				$html .= '<p class="pl-aviso pl-aviso--erro" role="alert">' . esc_html( $msg ) . '</p>';
			}
			return $html;
		}
	}

	class PantryList_Tag_Notificacoes extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-notificacoes'; }
		public function get_title() { return 'Notificações (Ligadas/Desligadas)'; }
		protected function valor( $campo ) {
			return pantrylist_notifications_on( get_current_user_id() ) ? 'Ligadas' : 'Desligadas';
		}
	}

	class PantryList_Tag_Versao extends PantryList_Tag_Texto {
		public function get_name() { return 'pl-versao'; }
		public function get_title() { return 'Versão do app'; }
		protected function valor( $campo ) {
			return esc_html( PANTRYLIST_VERSION );
		}
	}

	/* ---------- Links ---------- */

	class PantryList_Tag_Link_App extends PantryList_Tag_Link {
		public function get_name() { return 'pl-link'; }
		public function get_title() { return 'Link do app'; }
		protected function campos() {
			return array(
				'app'             => 'Início',
				'lista'           => 'Lista de compras',
				'assistente'      => 'Assistente',
				'configuracoes'   => 'Configurações',
				'conta'           => 'Configurações › Minha conta',
				'seguranca'       => 'Configurações › Segurança',
				'ajuda'           => 'Configurações › Central de ajuda',
				'sobre'           => 'Configurações › Sobre',
				'novo_item'       => 'Novo item (na categoria atual)',
				'nova_categoria'  => 'Nova categoria',
				'todos'           => 'Todos os itens',
				'vencidos'        => 'Todos os itens vencidos',
				'vencendo'        => 'Todos os itens vencendo',
				'sem'             => 'Todos os itens em falta',
				'baixo'           => 'Todos os itens com baixo estoque',
				'filtro_todos'    => 'Filtro da categoria: Todos',
				'filtro_vencido'  => 'Filtro da categoria: Vencidos',
				'filtro_vencendo' => 'Filtro da categoria: Vencendo',
				'filtro_emdia'    => 'Filtro da categoria: Em dia',
				'filtro_falta'    => 'Filtro da categoria: Em falta',
				'voltar_item'     => 'Voltar do formulário (item ou categoria)',
				'sair'            => 'Sair',
				'entrar'          => 'Entrar',
				'criar_conta'     => 'Criar conta',
				'esqueci_senha'   => 'Esqueci minha senha',
				'termos'          => 'Termos de uso',
				'privacidade'     => 'Política de privacidade',
			);
		}
		protected function url( $campo ) {
			$todos = function ( $args ) {
				return add_query_arg( array_merge( array( 'cat' => 'todos' ), $args ), pantrylist_url( 'app/categoria' ) );
			};
			switch ( $campo ) {
				case 'app':
				case 'entrar':
				case 'criar_conta':
					return pantrylist_url( str_replace( '_', '-', $campo ) );
				case 'lista':
				case 'assistente':
				case 'configuracoes':
					return pantrylist_url( 'app/' . $campo );
				case 'conta':
				case 'seguranca':
				case 'ajuda':
				case 'sobre':
					return pantrylist_settings_url( $campo );
				case 'novo_item':
					$cat = pantrylist_current_category_slug();
					return $cat && 'todos' !== $cat ? add_query_arg( 'cat', $cat, pantrylist_url( 'app/novo-item' ) ) : pantrylist_url( 'app/novo-item' );
				case 'nova_categoria':
					return pantrylist_new_category_url();
				case 'todos':
					return $todos( array() );
				case 'vencidos':
					return $todos( array( 'status' => 'vencido' ) );
				case 'vencendo':
					return $todos( array( 'status' => 'vencendo' ) );
				case 'sem':
				case 'baixo':
					return $todos( array( 'estoque' => $campo ) );
				case 'filtro_todos':
					return remove_query_arg( 'status', pantrylist_filter_url( array() ) );
				case 'filtro_vencido':
				case 'filtro_vencendo':
				case 'filtro_emdia':
				case 'filtro_falta':
					return pantrylist_filter_url( array( 'status' => substr( $campo, 7 ) ) );
				case 'voltar_item':
					if ( ! empty( $_GET['id'] ) && pantrylist_get_own_item( absint( $_GET['id'] ) ) ) {
						return pantrylist_item_url( absint( $_GET['id'] ) );
					}
					$cat = pantrylist_current_category_slug();
					return $cat ? pantrylist_category_url( $cat ) : pantrylist_url( 'app' );
				case 'sair':
					return wp_logout_url( pantrylist_url( 'entrar' ) );
				case 'esqueci_senha':
					return wp_lostpassword_url();
				case 'termos':
					return pantrylist_legal_url( 'termos-de-uso' );
				case 'privacidade':
					return pantrylist_legal_url( 'politica-de-privacidade' );
			}
			return '';
		}
	}

	class PantryList_Tag_Link_Item extends PantryList_Tag_Link {
		public function get_name() { return 'pl-link-item'; }
		public function get_title() { return 'Link do item'; }
		protected function campos() {
			return array(
				'ver'            => 'Ver detalhes',
				'editar'         => 'Editar',
				'adicionar'      => 'Adicionar à lista de compras',
				'adicionar_aqui' => 'Adicionar à lista e continuar nesta tela',
				'acabou'         => 'Marcar como em falta',
				'excluir'        => 'Excluir (pede confirmação)',
			);
		}
		protected function url( $campo ) {
			$item = pantrylist_current_item();
			if ( ! $item ) {
				return '';
			}
			switch ( $campo ) {
				case 'ver':
					return pantrylist_item_url( $item['id'] );
				case 'editar':
					return add_query_arg( 'id', $item['id'], pantrylist_url( 'app/novo-item' ) );
				case 'adicionar':
					return pantrylist_action_url( 'pl_list_add_item', $item['id'] );
				case 'adicionar_aqui':
					return pantrylist_action_url( 'pl_list_add_item', $item['id'], array( 'voltar' => 1, '_wp_http_referer' => rawurlencode( remove_query_arg( array( '_wpnonce' ) ) ) ) );
				case 'acabou':
					return pantrylist_action_url( 'pl_item_acabou', $item['id'] );
				case 'excluir':
					return pantrylist_action_url( 'pl_delete_item', $item['id'] );
			}
			return '';
		}
	}

	class PantryList_Tag_Link_Categoria extends PantryList_Tag_Link {
		public function get_name() { return 'pl-link-categoria'; }
		public function get_title() { return 'Link da categoria'; }
		protected function campos() {
			return array(
				'ver'     => 'Ver itens da categoria',
				'excluir' => 'Excluir categoria (só as criadas pelo usuário; pede confirmação)',
			);
		}
		protected function url( $campo ) {
			$cat = 'excluir' === $campo ? pantrylist_screen_category() : pantrylist_loop_category();
			if ( ! $cat ) {
				return '';
			}
			if ( 'excluir' === $campo ) {
				return $cat['dono'] === get_current_user_id() ? pantrylist_action_url( 'pl_delete_category', $cat['id'] ) : '';
			}
			return pantrylist_category_url( $cat['slug'] );
		}
	}

	/* ---------- Imagens ---------- */

	class PantryList_Tag_Foto_Item extends \Elementor\Core\DynamicTags\Data_Tag {
		public function get_name() { return 'pl-foto-item'; }
		public function get_title() { return 'Foto do item (acervo)'; }
		public function get_group() { return 'pantrylist'; }
		public function get_categories() { return array( \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY ); }
		public function get_value( array $options = array() ) {
			$item = pantrylist_current_item();
			$url  = $item ? pantrylist_item_photo_url( $item['nome'] ) : '';
			return $url ? array( 'id' => attachment_url_to_postid( $url ), 'url' => $url ) : array( 'id' => '', 'url' => '' );
		}
	}

	class PantryList_Tag_Imagem_Categoria extends \Elementor\Core\DynamicTags\Data_Tag {
		public function get_name() { return 'pl-imagem-categoria'; }
		public function get_title() { return 'Imagem da categoria'; }
		public function get_group() { return 'pantrylist'; }
		public function get_categories() { return array( \Elementor\Modules\DynamicTags\Module::IMAGE_CATEGORY ); }
		protected function register_controls() {
			$this->add_control( 'campo', array(
				'label'   => 'Formato',
				'type'    => \Elementor\Controls_Manager::SELECT,
				'options' => array( 'icone' => 'Ícone (menu)', 'imagem' => 'Imagem do cartão' ),
				'default' => 'icone',
			) );
		}
		public function get_value( array $options = array() ) {
			$cat = pantrylist_loop_category();
			$url = $cat ? $cat[ 'imagem' === $this->get_settings( 'campo' ) ? 'imagem' : 'icone' ] : '';
			return array( 'id' => $url ? attachment_url_to_postid( $url ) : '', 'url' => $url );
		}
	}

	foreach ( array( 'Usuario', 'Hoje', 'Painel', 'Item', 'Historico', 'Categoria', 'Lista', 'Aviso', 'Notificacoes', 'Versao', 'Link_App', 'Link_Item', 'Link_Categoria', 'Foto_Item', 'Imagem_Categoria' ) as $nome ) {
		$classe = 'PantryList_Tag_' . $nome;
		$tags->register( new $classe() );
	}
} );

/**
 * Categoria mostrada agora: a do Loop Grid de categorias; fora dele, a da tela de categoria.
 * No editor de um Loop Item de categoria, a primeira.
 */
function pantrylist_loop_category() {
	global $wp_query;
	if ( $wp_query && ! empty( $wp_query->loop_term ) && 'pl_categoria' === $wp_query->loop_term->taxonomy ) {
		return pantrylist_category_by( 'id', $wp_query->loop_term->term_id );
	}
	$cat = pantrylist_screen_category();
	if ( $cat ) {
		return $cat;
	}
	$cats = pantrylist_categories();
	return $cats && ! is_page( 'categoria' ) ? $cats[0] : null;
}




