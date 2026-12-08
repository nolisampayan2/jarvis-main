<?php
declare(strict_types=1);

if (!defined('JARVIS_ROOT')) {
    define('JARVIS_ROOT', dirname(__DIR__));
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/error_handler.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/auth_service.php';
require_once __DIR__ . '/recovery_service.php';
require_once __DIR__ . '/groq_client.php';
require_once __DIR__ . '/ai_rate_limit.php';
require_once __DIR__ . '/ai_service.php';
require_once __DIR__ . '/conversation_service.php';
require_once __DIR__ . '/conversation_api.php';
require_once __DIR__ . '/chat_api.php';

jarvis_install_error_handlers();
try {
    date_default_timezone_set((string) jarvis_config('app.timezone'));
} catch (Throwable $exception) {
    jarvis_render_unexpected_error($exception);
    exit;
}
