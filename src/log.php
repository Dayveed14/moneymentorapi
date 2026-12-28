<?php
/**
 * Structured logs and email alerts.
 *
 * log_event() writes one JSON line per event to the PHP error log, which Render shows under
 * Logs (search e.g. "level":"error" or a request id). Every response carries an X-Request-Id
 * header, and error messages show it, so a user's "it said ref abc123" leads straight to the line.
 *
 * alert_admins() emails ALERT_EMAIL (or ADMIN_EMAIL) when something serious happens: a crash,
 * the database unreachable, the weekly AI job failing. Each kind of alert is sent at most once
 * an hour, so an outage doesn't flood your inbox.
 */
declare(strict_types=1);

function request_id(): string
{
    static $id = null;
    return $id ??= bin2hex(random_bytes(6));
}

function log_event(string $level, string $message, array $context = []): void
{
    $line = [
        'ts' => gmdate('Y-m-d\TH:i:s\Z'),
        'level' => $level,
        'msg' => $message,
        'req' => request_id(),
    ];
    if (PHP_SAPI !== 'cli') {
        $line['method'] = $_SERVER['REQUEST_METHOD'] ?? '';
        $line['path'] = strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'); // no query string: it can hold secrets
    }
    if ($context) {
        $line['ctx'] = $context;
    }
    error_log('[moneymentor] ' . json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

/**
 * Emails the admin about a serious problem, at most once an hour per $key.
 * Never throws: alerting must not turn one failure into two.
 */
function alert_admins(string $key, string $subject, string $details): void
{
    try {
        $to = (string) (env('ALERT_EMAIL') ?: env('ADMIN_EMAIL', ''));
        if ($to === '' || !valid_email($to)) {
            return; // with MAIL_DRIVER=log the alert lands in storage/mail.log, handy when testing
        }
        // Throttle with a file, not the database: the database may be the thing that's down
        $stamp = sys_get_temp_dir() . '/mm_alert_' . substr(hash('sha256', $key), 0, 16);
        if (is_file($stamp) && time() - (int) filemtime($stamp) < 3600) {
            return;
        }
        @touch($stamp);
        require_once __DIR__ . '/mail.php';
        $body = '<p><strong>' . htmlspecialchars($subject, ENT_QUOTES) . '</strong></p>'
            . '<pre style="white-space:pre-wrap;font-size:13px">' . htmlspecialchars($details, ENT_QUOTES) . '</pre>'
            . '<p>Reference: ' . request_id() . ' &middot; ' . gmdate('Y-m-d H:i') . ' UTC. '
            . 'Search Render &rarr; Logs for the reference to see the details. You will get at most one alert like this an hour.</p>';
        send_mail($to, '[MoneyMentor alert] ' . $subject, $body, "$subject\n\n$details\n\nReference: " . request_id());
    } catch (Throwable $e) {
        log_event('error', 'alert email failed', ['error' => $e->getMessage()]);
    }
}
