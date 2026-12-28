<?php
/**
 * Shared setup for every endpoint: config, errors, CORS, JSON helpers, DB, auth.
 * Lives outside public/ so it can never be requested directly.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ratelimit.php';

// Never print PHP warnings into a JSON response; log them instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

if (!headers_sent()) {
    header('X-Request-Id: ' . request_id());
}

set_exception_handler(function (Throwable $e): void {
    $where = basename($e->getFile()) . ':' . $e->getLine();
    log_event('error', get_class($e) . ': ' . $e->getMessage(), ['at' => $where]);
    alert_admins('exception:' . get_class($e) . $where, 'The API hit an error', get_class($e) . ': ' . $e->getMessage() . "\nat $where\n" . ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['success' => false, 'message' => 'Something went wrong on our side. Please try again. (ref ' . request_id() . ')']);
});

// PHP fatal errors (out of memory, timeouts) bypass the handler above
register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $where = basename($err['file']) . ':' . $err['line'];
        log_event('critical', 'PHP fatal error: ' . $err['message'], ['at' => $where]);
        alert_admins('fatal:' . $where, 'The API crashed (PHP fatal error)', $err['message'] . "\nat $where");
    }
});

send_cors_headers();
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
