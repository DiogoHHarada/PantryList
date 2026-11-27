<?php
/**
 * PantryList — modelo de wp-config.php (sem senhas nem chaves).
 * Copie para a raiz do WordPress como wp-config.php e preencha os valores entre < >.
 */
define( 'DB_NAME', '<nome do banco>' );
define( 'DB_USER', '<usuário do banco>' );
define( 'DB_PASSWORD', '<senha do banco>' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

// Gere chaves novas em https://api.wordpress.org/secret-key/1.1/salt/
define( 'AUTH_KEY', '<chave>' );
define( 'SECURE_AUTH_KEY', '<chave>' );
define( 'LOGGED_IN_KEY', '<chave>' );
define( 'NONCE_KEY', '<chave>' );
define( 'AUTH_SALT', '<chave>' );
define( 'SECURE_AUTH_SALT', '<chave>' );
define( 'LOGGED_IN_SALT', '<chave>' );
define( 'NONCE_SALT', '<chave>' );

$table_prefix = 'wp_';
define( 'WP_DEBUG', false );

/* PantryList — assistente de IA (qualquer API compatível com a da OpenAI) */
define( 'PANTRYLIST_AI_URL', 'https://api.groq.com/openai/v1/chat/completions' );
define( 'PANTRYLIST_AI_MODEL', 'openai/gpt-oss-120b' );
define( 'PANTRYLIST_AI_KEY', '<sua chave da API Groq>' );
define( 'PANTRYLIST_AI_DAILY_LIMIT', 30 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
