<?php
if (file_exists(__DIR__ . '/ai_secrets.php')) {
    require_once __DIR__ . '/ai_secrets.php';
}

if (!defined('GEMINI_API_KEY')) {
    $envKey = getenv('GEMINI_API_KEY');
    define('GEMINI_API_KEY', is_string($envKey) ? trim($envKey) : '');
}

if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-2.5-flash');
}
