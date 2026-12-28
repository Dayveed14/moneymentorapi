<?php
declare(strict_types=1);

/*
 * Stateless signed tokens (same idea as a JWT, HS256), using APP_SECRET.
 * The old code returned a random string that was never stored or checked,
 * so it proved nothing. These tokens can be verified on every request.
 */

const TOKEN_TTL_SECONDS = 60 * 60 * 24 * 7; // 7 days

function b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64url_decode(string $data): string|false
{
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function app_secret(): string
{
    $secret = env('APP_SECRET');
    if ($secret === null || strlen($secret) < 32) {
        log_event('error', 'APP_SECRET is missing or shorter than 32 characters');
        fail('Server is not configured correctly.', 500);
    }
    return $secret;
}

function issue_token(array $user): string
{
    $header = b64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $now = time();
    // The account's current token version: changing or resetting the password bumps it,
    // which signs out every token issued before (no clock comparison involved).
    $stmt = db()->prepare('SELECT token_version FROM users WHERE id = ?');
    $stmt->execute([(int) $user['id']]);
    $payload = b64url_encode(json_encode([
        'sub' => (int) $user['id'],
        'role' => $user['role'],
        'tv' => (int) $stmt->fetchColumn(),
        'jti' => bin2hex(random_bytes(16)), // this token's own id, so logging out can revoke just it
        'iat' => $now,
        'exp' => $now + TOKEN_TTL_SECONDS,
    ]));
    $sig = b64url_encode(hash_hmac('sha256', "$header.$payload", app_secret(), true));
    return "$header.$payload.$sig";
}

/** Returns the token payload, or null if the token is invalid or expired. */
function verify_token(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$header, $payload, $sig] = $parts;
    $expected = b64url_encode(hash_hmac('sha256', "$header.$payload", app_secret(), true));
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $data = json_decode((string) b64url_decode($payload), true);
    if (!is_array($data) || ($data['exp'] ?? 0) < time() || empty($data['sub'])) {
        return null;
    }
    return $data;
}

function bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $header = $value;
            }
        }
    }
    return preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : null;
}

/** The logged-in user (fresh from the database), or null. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    $token = bearer_token();
    $payload = $token ? verify_token($token) : null;
    if ($payload) {
        $stmt = db()->prepare('SELECT id, name, email, role, token_version FROM users WHERE id = ?');
        $stmt->execute([$payload['sub']]);
        $user = $stmt->fetch() ?: null;
        // Tokens issued before a password change or reset carry an older version and stop working
        if ($user && (int) ($payload['tv'] ?? 0) !== (int) $user['token_version']) {
            $user = null;
        }
        // Tokens that were logged out
        if ($user && !empty($payload['jti'])) {
            $r = db()->prepare('SELECT 1 FROM revoked_tokens WHERE jti = ?');
            $r->execute([(string) $payload['jti']]);
            if ($r->fetchColumn()) {
                $user = null;
            }
        }
        if ($user) {
            unset($user['token_version']);
        }
    }
    return $user;
}

/** Revokes the token used for this request (log out on this device). */
function revoke_current_token(): void
{
    $token = bearer_token();
    $payload = $token ? verify_token($token) : null;
    if (!$payload || empty($payload['jti'])) {
        return;
    }
    db()->prepare('INSERT IGNORE INTO revoked_tokens (jti, expires_at) VALUES (?, FROM_UNIXTIME(?))')
        ->execute([(string) $payload['jti'], (int) $payload['exp']]);
    if (random_int(1, 20) === 1) {
        db()->exec('DELETE FROM revoked_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    }
}

/**
 * Caps how much one account can write (expenses, budget saves, progress, quiz results...),
 * so a script with a valid login can't flood the database. Normal use is far below this.
 */
function limit_user_writes(array $user): void
{
    if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        enforce_rate_limit('write:' . $user['id'], 300, 3600, 'You\'ve made a lot of changes in the last hour. Take a short break and try again.');
    }
}

/** Stop with 401/403 unless a user (optionally with a given role) is logged in. */
function require_user(?string $role = null): array
{
    $user = current_user();
    if (!$user) {
        fail('Please log in to continue.', 401);
    }
    if ($role !== null && $user['role'] !== $role) {
        fail("You don't have permission to do that.", 403);
    }
    return $user;
}

function public_user(array $user, bool $withOnboarding = false): array
{
    $out = [
        'id' => (int) $user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'role' => $user['role'] ?? 'user',
    ];
    if ($withOnboarding) {
        // Lets the frontend send new learners to the knowledge check first
        require_once __DIR__ . '/assessment.php';
        $out['assessed'] = user_assessed((int) $user['id']);
    }
    return $out;
}
