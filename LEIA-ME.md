# PantryList — código-fonte e banco de dados (versão 3.1.0)

App web de controle de despensa e lista de compras, feito em WordPress + Elementor, com toda a lógica
em PHP orientado a objetos no plugin **Code Snippets** e as interações em **JavaScript orientado a objetos**.

- Sistema em produção: https://naoagencia.com.br/leonan/pantrylist/
- Equipe: Diogo Henrique Silva Harada, Gabriel Oliveira das Graças, João Victor Gobbi Bueno Gonçalves e
  Leonan Malaguti Ferreira — IFSP Câmpus Caraguatatuba, ADS, 2026/2.

## Onde está o código

O WordPress guarda o código do PantryList **dentro do banco de dados**, não em arquivos do tema.
Para facilitar a leitura, ele foi exportado para arquivos nesta pasta:

| O quê | Arquivo neste pacote | Onde fica no sistema | Onde fica no dump SQL |
|---|---|---|---|
| Lógica PHP (10 módulos) | `codigo/snippets/01-nucleo.php` … `10-banco-de-dados.php` | Painel > **Snippets** > "PantryList · 1" a "PantryList · 10" | tabela `wp_snippets`, coluna `code` (procure `INSERT INTO \`wp_snippets\``) |
| JavaScript (classes das telas) | `codigo/javascript/pantrylist-interacoes.js` | Painel > **Elementor** > **Código personalizado** > "PantryList · Interações" | tabela `wp_postmeta`, `post_id` 328, `meta_key` `_elementor_code` |
| CSS do app | `codigo/css/kit-personalizado.css` | Elementor > Configurações do site > CSS personalizado | `wp_postmeta`, `post_id` 6, `meta_key` `_elementor_page_settings` |
| Procedimentos e gatilhos (SQL) | `banco/objetos-avancados.sql` | criados pelo snippet 10 | procedimentos no fim do dump (`CREATE PROCEDURE`) |
| Tema filho (vazio, por regra do projeto) | `site/wp-content/themes/hello-elementor-child/` | Aparência > Temas | — |
| Ilustrações do acervo (SVG) | `site/wp-content/uploads/` | Mídia > Biblioteca | `wp_posts` do tipo `attachment` |
| Pastas de contorno das URLs | `site/app/`, `site/entrar/`, `site/criar-conta/` | raiz do site | — |
| Testes automatizados | `testes/testes-automatizados.php` e `testes/resultado-testes.json` | — | — |

## Banco de dados

- `banco/pantrylist-banco.sql`: dump completo do MariaDB 10.11 (tabelas, dados de demonstração e procedimentos).
  Por segurança, os e-mails de usuários de fora da equipe foram anonimizados, as licenças e credenciais
  foram apagadas e **todas as contas do dump usam a senha `CopiaLocal2026`** (vale só numa cópia local; as senhas reais não estão no pacote).
- O endereço do site no dump é `https://naoagencia.com.br/leonan/pantrylist`. Para rodar em outro endereço:
  `wp search-replace 'https://naoagencia.com.br/leonan/pantrylist' 'http://localhost/pantrylist'`.

## Como rodar localmente

1. Instale o WordPress 6.x com PHP 8.1+ e MariaDB 10.6+ (ou MySQL 8).
2. Instale os plugins **Elementor 4.3.5**, **Elementor Pro 3.25.4** (licença paga, não incluída),
   **Code Snippets 4.0.0** e **Classic Editor 1.7.0**, e o tema **Hello Elementor**.
3. Copie o conteúdo de `site/` para a raiz do WordPress e use `site/wp-config-exemplo.php` como `wp-config.php`.
4. Importe o banco: `mysql -u USUARIO -p BANCO < banco/pantrylist-banco.sql` e rode o `search-replace` acima.
5. Entre com o usuário `leonan` e a senha `CopiaLocal2026`.

Os testes automatizados rodam com WP-CLI: `wp eval-file testes/testes-automatizados.php`.
