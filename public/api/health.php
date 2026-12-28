<?php
// GET /api/health.php           quick check (used by Render): the API and database answer
// GET /api/health.php?deep=1    full check: database, schema version, email, images and AI settings.
//                               Returns 503 if something essential is wrong, so a monitor can alert.
//                               Shows only ok/missing, never the values themselves.
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';

$started = microtime(true);
db()->query('SELECT 1');
if (empty($_GET['deep'])) {
    json_out(['success' => true, 'status' => 'ok']);
}

require_once __DIR__ . '/../../src/migrations.php';
$schema = (string) (db()->query("SELECT value FROM app_meta WHERE name = 'schema_version'")->fetchColumn() ?: '');
$mail = (string) env('MAIL_DRIVER', 'log');
$checks = [
    'database' => 'ok',
    'schema' => $schema === SCHEMA_VERSION ? 'ok' : "behind (database $schema, code " . SCHEMA_VERSION . ')',
    'email' => match (true) {
        $mail === 'resend' && (bool) env('RESEND_API_KEY') => 'ok',
        $mail === 'brevo' && (bool) env('BREVO_API_KEY') => 'ok',
        default => 'not sending (MAIL_DRIVER=' . $mail . ')',
    },
    'images' => env('CLOUDINARY_URL') ? 'ok' : 'stored in database (no CLOUDINARY_URL)',
    'ai' => (env('GEMINI_API_KEY') || env('ANTHROPIC_API_KEY')) ? 'ok' : 'off',
    'photos' => (env('PIXABAY_API_KEY') || env('PEXELS_API_KEY')) ? 'ok' : 'off',
    'weekly_job' => strlen((string) env('CRON_SECRET', '')) >= 16 ? 'ok' : 'CRON_SECRET missing or too short',
];
$last = db()->query("SELECT value FROM app_meta WHERE name = 'cron_drafts_last'")->fetchColumn();
$essential = $checks['schema'] === 'ok' && $checks['email'] === 'ok';
json_out([
    'success' => $essential,
    'status' => $essential ? 'ok' : 'degraded',
    'checks' => $checks,
    'last_weekly_article' => $last ? gmdate('Y-m-d H:i', (int) $last) . ' UTC' : null,
    'published_articles' => (int) db()->query("SELECT COUNT(*) FROM articles WHERE status = 'published'")->fetchColumn(),
    'response_ms' => (int) round((microtime(true) - $started) * 1000),
], $essential ? 200 : 503);
