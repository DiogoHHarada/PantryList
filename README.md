# PantryList

App web para controlar a despensa de casa e montar a lista de compras. Mostra o que está acabando ou
perto de vencer, sugere o que comprar e conta com um assistente de IA que responde com base no estoque
de cada pessoa.

Foi feito em **WordPress + Elementor**: as telas usam widgets nativos do Elementor, toda a lógica fica em
**PHP orientado a objetos** no plugin Code Snippets e as interações das telas em **JavaScript orientado a
objetos**.

- **Sistema em produção:** https://naoagencia.com.br/leonan/pantrylist/
- **Versão:** 3.1.0
- **Projeto acadêmico:** IFSP Câmpus Caraguatatuba, Análise e Desenvolvimento de Sistemas, 2026/2

## Funcionalidades

- **Estoque por categoria.** Cada item tem quantidade, estoque mínimo, data de compra, validade e
  observação. A situação é calculada nesta ordem de prioridade: *em falta* → *vencido* → *vencendo*
  (até 5 dias) → *em dia*. Itens com quantidade igual ou abaixo do mínimo aparecem como *estoque baixo*.
- **Categorias.** O sistema já vem com categorias padrão, visíveis para todos os usuários, e cada pessoa
  pode criar as suas. Ao excluir uma categoria com itens, dá para mover os itens ou apagá-los; a
  operação roda numa transação.
- **Lista de compras.** Junta nomes iguais sem diferenciar acento ou maiúscula ("Açúcar" + "acucar"),
  sugere o que repor (itens vencidos, em falta ou com estoque baixo) e soma ao estoque o que foi
  marcado como comprado. Limite de 200 itens.
- **Fotos automáticas.** Cada item ganha uma ilustração do acervo da Biblioteca de mídia, escolhida pelo
  nome (vale o termo mais longo: "leite condensado" ganha de "leite"). O acervo tem 139 ilustrações SVG.
- **Assistente de IA.** Chat que conversa sobre o estoque e a lista de compras do usuário, usando uma API
  compatível com OpenAI (em produção, Groq), com limite diário de perguntas por pessoa.
- **Histórico de quantidade.** Cada mudança na quantidade de um item fica registrada.
- **Conta e avisos.** Cadastro com medidor de força da senha, login, edição de dados, troca de senha e um
  aviso diário por e-mail (às 8h) só com os itens que mudaram de situação. Os avisos podem ser desligados.
- **Privacidade.** Cada usuário só vê e altera os próprios itens, categorias e lista.

## Tecnologias

| Camada | Tecnologia |
|---|---|
| CMS | WordPress 6.x, PHP 8.1+ |
| Telas | Elementor 4.3.5, Elementor Pro 3.25.4, tema Hello Elementor (com tema filho vazio) |
| Lógica | Plugin Code Snippets 4.0.0 (10 módulos PHP), Classic Editor 1.7.0 |
| Interações | JavaScript orientado a objetos, sem bibliotecas externas |
| Banco de dados | MariaDB 10.11: tabela própria, procedimentos armazenados, gatilhos e transações |
| IA | API compatível com OpenAI (`chat/completions`), em produção Groq com `openai/gpt-oss-120b` |

## Como funciona

```mermaid
flowchart LR
    U[Navegador] -->|telas e formulários| E[Páginas do Elementor]
    E -->|JS: pantrylist-interacoes.js| R[REST pantrylist/v1]
    E -->|ações dos formulários, tags dinâmicas, Loop Grids| S[Snippets PHP]
    R --> S
    S --> DB[(MariaDB)]
    S -->|assistente| IA[API de IA]
```

O WordPress guarda o código do PantryList **dentro do banco de dados**, não em arquivos do tema. Para
facilitar a leitura, ele foi exportado para os arquivos deste repositório:

| O quê | Arquivo aqui | Onde fica no sistema |
|---|---|---|
| Lógica PHP | `codigo/snippets/01-nucleo.php` … `10-banco-de-dados.php` | Painel › Snippets › "PantryList · 1" a "PantryList · 10" (tabela `wp_snippets`) |
| JavaScript | `codigo/javascript/pantrylist-interacoes.js` | Elementor › Código personalizado › "PantryList · Interações" |
| CSS | `codigo/css/kit-personalizado.css` | Elementor › Configurações do site › CSS personalizado |
| Procedimentos e gatilhos | `banco/objetos-avancados.sql` | criados pelo snippet 10 |

## Estrutura do repositório

```text
.
├── banco/
│   ├── pantrylist-banco.sql        # dump completo do MariaDB (tabelas, dados de demonstração, procedimentos)
│   └── objetos-avancados.sql       # procedimentos armazenados e gatilhos
├── codigo/
│   ├── snippets/                   # os 10 módulos PHP do plugin Code Snippets
│   ├── javascript/                 # classes das telas (Elementor › Código personalizado)
│   └── css/                        # CSS personalizado do kit do Elementor
├── site/
│   ├── app/  entrar/  criar-conta/ # pastas de contorno das URLs (ver abaixo)
│   ├── wp-config-exemplo.php       # modelo do wp-config.php, sem credenciais
│   └── wp-content/
│       ├── themes/hello-elementor-child/
│       └── uploads/                # ilustrações SVG do acervo e CSS gerado pelo Elementor
├── testes/
│   ├── testes-automatizados.php    # bateria de testes (WP-CLI)
│   └── resultado-testes.json       # resultado da última execução
├── LEIA-ME.md                      # notas originais do pacote de entrega
└── README.md
```

As pastas `site/app/`, `site/entrar/` e `site/criar-conta/` só repassam a requisição ao WordPress. Elas
existem porque o OpenLiteSpeed do servidor nem sempre aplicava o rewrite do `.htaccess`, e as URLs
amigáveis davam 404 de vez em quando.

### Módulos PHP

| # | Módulo | O que faz |
|---|---|---|
| 1 | Núcleo | Endereços do app, regras de acesso, configuração passada ao JS e `pantrylist_transacao()` (COMMIT/ROLLBACK) |
| 2 | Estoque | Itens (post `pl_item`), categorias (termo `pl_categoria`), situação de cada item e links de ação assinados |
| 3 | Lista de compras | Itens da lista (post `pl_compra`), REST `pantrylist/v1/lista`, sugestões e envio ao estoque |
| 4 | Acervo de fotos | Escolhe a ilustração de cada item pelo nome, com índice em cache |
| 5 | Assistente de IA | REST `pantrylist/v1/assistente`, contexto com estoque e lista, limite diário |
| 6 | Conta e notificações | Mensagens do cadastro, REST `pantrylist/v1/notificacoes` e aviso diário pelo WP-Cron |
| 7 | Elementor: tags dinâmicas | Grupo "PantryList" de tags de texto, link e imagem para os widgets nativos |
| 8 | Elementor: consultas dos Loops | IDs de consulta `pl_vencendo`, `pl_itens`, `pl_itens_falta`, `pl_estoque`, `pl_lista`, `pl_sugestoes`, `pl_categorias` |
| 9 | Elementor: ações dos formulários | Ações "PantryList: …" para entrar, criar conta, salvar item, nova categoria, lista, conta e senha |
| 10 | Banco de dados | Tabela de histórico, índices, procedimentos, gatilhos e as alternativas em PHP |

### JavaScript

`pantrylist-interacoes.js` tem uma classe base `Component` e uma subclasse para cada interação, ligada aos
elementos pela classe CSS definida no Elementor (Avançado › Classes CSS): `ActiveNav`, `FilterChips`,
`ConfirmLink`, `DeleteCategory`, `NotificationToggle`, `PasswordStrength`, `ItemForm` (com `PhotoMatcher`),
`ShoppingList` e `AssistantChat` (com `ReplyFormatter`). As chamadas à API passam por `RestClient`, e a
classe `PantryList` registra e inicia os componentes. Para criar uma interação nova, basta criar a classe,
definir `static selector` e chamar `PantryList.register(Classe)`.

## Banco de dados

Além das tabelas do WordPress e dos plugins, o PantryList usa:

- **Tabela `wp_pl_historico`**: cada mudança na quantidade de um item (valor anterior, novo e data em UTC),
  com os índices `item_data` e `usuario_data`.
- **Procedimentos armazenados**:
  - `pl_resumo_painel`: os números do painel inicial (vencidos, vencendo, em falta, estoque baixo);
  - `pl_historico_item`: as últimas mudanças de um item;
  - `pl_enviar_ao_estoque`: soma os comprados ao estoque numa única transação, com bloqueio das linhas.
- **Gatilhos**: `pl_trg_historico_insere` e `pl_trg_historico_altera` (gravam o histórico), `pl_trg_historico_limpa`
  (apaga o histórico do item excluído) e `pl_trg_limite_lista` (barra o 201º item da lista).
- **Transações**: as ações que mexem em vários registros de uma vez rodam com COMMIT/ROLLBACK.

Com o log binário ligado, o MariaDB só aceita criar gatilhos com o privilégio SUPER ou com
`log_bin_trust_function_creators = 1`. Sem isso, o snippet 10 obtém os mesmos efeitos pelos hooks do
WordPress.

No dump, os e-mails de usuários de fora da equipe foram anonimizados, as licenças e credenciais foram
apagadas e **todas as contas usam a senha `CopiaLocal2026`**, que só vale numa cópia local.

## Como rodar localmente

1. Instale o WordPress 6.x com PHP 8.1+ e MariaDB 10.6+ (ou MySQL 8).
2. Instale os plugins **Elementor 4.3.5**, **Elementor Pro 3.25.4** (licença paga, não incluída),
   **Code Snippets 4.0.0** e **Classic Editor 1.7.0**, e o tema **Hello Elementor**.
3. Copie o conteúdo de `site/` para a raiz do WordPress e use `site/wp-config-exemplo.php` como
   `wp-config.php`, preenchendo os dados do banco e as chaves de segurança.
4. Importe o banco e troque o endereço do site:

   ```bash
   mysql -u USUARIO -p BANCO < banco/pantrylist-banco.sql
   wp search-replace 'https://naoagencia.com.br/leonan/pantrylist' 'http://localhost/pantrylist'
   ```

5. Entre com o usuário `leonan` e a senha `CopiaLocal2026`.

Para usar o assistente de IA, preencha no `wp-config.php` as constantes abaixo (a URL e o modelo já vêm
no exemplo):

```php
define( 'PANTRYLIST_AI_URL', 'https://api.groq.com/openai/v1/chat/completions' );
define( 'PANTRYLIST_AI_MODEL', 'openai/gpt-oss-120b' );
define( 'PANTRYLIST_AI_KEY', '<sua chave da API Groq>' );
define( 'PANTRYLIST_AI_DAILY_LIMIT', 30 ); // opcional
```

## Testes

São 20 testes automatizados, que criam usuários temporários e os apagam no fim. Para rodar:

```bash
wp eval-file testes/testes-automatizados.php
```

Eles cobrem cadastro e login, isolamento entre usuários, cálculo da situação dos itens, lista de compras
(junção de nomes, sugestões, envio ao estoque e limite de 200 itens), histórico, procedimentos,
ROLLBACK de transação, REST sem login (401), limite do assistente (429), escolha da foto, agendamento
do aviso diário e redirecionamento para HTTPS. Na última execução (`testes/resultado-testes.json`),
os 20 passaram.

## Equipe

- Diogo Henrique Silva Harada
- Gabriel Oliveira das Graças
- João Victor Gobbi Bueno Gonçalves
- Leonan Malaguti Ferreira

IFSP Câmpus Caraguatatuba, Análise e Desenvolvimento de Sistemas, 2026/2.
