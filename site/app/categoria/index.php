<?php
/*
 * PantryList — contorno para o OpenLiteSpeed, que nem sempre aplica o rewrite do .htaccess
 * (URLs bonitas davam 404 do servidor ao acaso). Esta pasta existe de verdade, então o servidor
 * sempre chega aqui e repassa a requisição ao WordPress, que resolve a URL normalmente.
 * Pode ser removida depois que o OpenLiteSpeed for reiniciado e o rewrite funcionar sempre.
 */
require dirname( __DIR__, 2 ) . '/index.php';
