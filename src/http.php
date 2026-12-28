<?php
declare(strict_types=1);

function send_cors_headers(): void
{
    // Comma-separated list, e.g. "https://moneymentor.vercel.app,http://localhost:5173"
    $allowed = array_filter(array_map(
        fn ($o) => rtrim(trim($o), '/'),
        explode(',', env('ALLOWED_ORIGINS', 'http://localhost:5173'))  // set ALLOWED_ORIGINS on Render, not here
    ));
    $origin = rtrim($_SERVER['HTTP_ORIGIN'] ?? '', '/');

    header('Vary: Origin');
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header("Access-Control-Allow-Origin: $origin");
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Max-Age: 86400');
    }
}

/** Send a JSON response and stop. */
function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400, array $extra = []): never
{
    json_out(['success' => false, 'message' => $message] + $extra, $status);
}

function require_method(string ...$methods): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        fail('Method not allowed.', 405);
    }
}

/** Decoded JSON request body (empty array if missing or invalid). */
function input_json(): array
{
    static $data = null;
    if ($data === null) {
        $decoded = json_decode(file_get_contents('php://input') ?: '', true);
        $data = is_array($decoded) ? $decoded : [];
    }
    return $data;
}

/** Trimmed string field from an array, never null. */
/** Text from a request value as-is (no trimming, for passwords); lists/objects become ''. */
function as_text(mixed $value): string
{
    return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
}

function str_field(array $src, string $key, int $maxLen = 10000): string
{
    $value = $src[$key] ?? '';
    if (!is_string($value) && !is_numeric($value)) {
        return '';
    }
    return mb_substr(trim((string) $value), 0, $maxLen);
}

function int_query(string $key, int $default, int $min, int $max): int
{
    $value = filter_var($_GET[$key] ?? null, FILTER_VALIDATE_INT);
    return $value === false || $value === null ? $default : max($min, min($max, $value));
}

/**
 * The visitor's real IP, used for rate limits.
 * On Render, Cloudflare sits in front and sets True-Client-IP / CF-Connecting-IP, which a
 * visitor can't fake. X-Forwarded-For is NOT trusted first: Render's proxy keeps whatever the
 * visitor sent and only appends to it, so a script could pick a new IP for every request.
 * TRUST_PROXY=false (e.g. a server with no proxy in front) uses the connection's own address.
 */
function client_ip(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!env_bool('TRUST_PROXY', true)) {
        return $remote;
    }
    foreach (['HTTP_TRUE_CLIENT_IP', 'HTTP_CF_CONNECTING_IP'] as $h) {
        $ip = trim((string) ($_SERVER[$h] ?? ''));
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    // A direct connection from a public address: that address can't be faked, use it
    if (filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return $remote;
    }
    // Behind some other proxy with no Cloudflare header: the proxy's own entry is the last one
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        $last = end($parts);
        if ($last && filter_var($last, FILTER_VALIDATE_IP)) {
            return $last;
        }
    }
    return $remote;
}

function valid_email(string $email): bool
{
    return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}
