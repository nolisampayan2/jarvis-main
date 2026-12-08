<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
jarvis_security_headers();
jarvis_session_start();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Method not allowed.';
    exit;
}

if (!jarvis_csrf_is_valid(jarvis_csrf_request_token())) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'The security token is invalid or expired.';
    exit;
}

jarvis_session_destroy();
jarvis_redirect('login.php');
