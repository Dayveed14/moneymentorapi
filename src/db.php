<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/log.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST', '127.0.0.1'),
        env('DB_PORT', '3306'),
        env('DB_NAME', 'moneymentor')
    );

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 10,
    ];

    // TiDB Cloud (and most hosted MySQL) requires TLS
    if (env_bool('DB_SSL')) {
        $ca = ca_bundle();
        if ($ca === null) {
            log_event('error', 'DB_SSL is on but no CA bundle was found — set CA_BUNDLE in .env');
        }
        $options[PDO::MYSQL_ATTR_SSL_CA] = $ca ?? '';
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = env_bool('DB_SSL_VERIFY', true);
    }

    try {
        $pdo = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASS', ''), $options);
        $pdo->exec("SET time_zone = '+00:00'"); // store and compare all times in UTC
    } catch (PDOException $e) {
        log_event('critical', 'DB connection failed: ' . $e->getMessage());
        alert_admins('db-down', 'The API cannot reach the database', $e->getMessage() . "\n\nCheck TiDB Cloud (is the instance up, or over its free quota?) and the DB_* settings on Render.");
        fail('The service is temporarily unavailable. Please try again shortly.', 503);
    }

    // Upgrade the database automatically after an update (XAMPP never runs bin/migrate.php)
    if (env_bool('AUTO_MIGRATE', true)) {
        require_once __DIR__ . '/migrations.php';
        ensure_schema($pdo);
    }
    return $pdo;
}
