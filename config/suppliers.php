<?php
/**
 * Surest Plug - International Number Supplier Credentials
 *
 * Keep real API keys in config/server_config.php on the server, or in the
 * server environment. Never commit production credentials to GitHub.
 */

$serverConfig = [];
$serverConfigPath = __DIR__ . '/server_config.php';
if (is_file($serverConfigPath)) {
    $loaded = require $serverConfigPath;
    if (is_array($loaded)) $serverConfig = $loaded;
}

return [
    'XCLUSIVEPLUGS_API_KEY' => trim((string)($serverConfig['XCLUSIVEPLUGS_API_KEY'] ?? getenv('XCLUSIVEPLUGS_API_KEY') ?: '')),
    'LOGSPANEL_API_KEY' => trim((string)($serverConfig['LOGSPANEL_API_KEY'] ?? getenv('LOGSPANEL_API_KEY') ?: '')),
];
