<?php
// Scheduled AI drafts for hosts without cron (e.g. Render's free plan).
//   GET/POST /api/cron_draft_articles.php?key=CRON_SECRET&count=1
// Point a free scheduler such as cron-job.org at this URL, e.g. every Monday 08:00.
// Drafts are never published automatically; admins get an email to review them.
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/ai_drafts.php';

require_method('GET', 'POST');
$secret = (string) env('CRON_SECRET', '');
$given = (string) ($_GET['key'] ?? $_SERVER['HTTP_X_CRON_KEY'] ?? '');
if (strlen($secret) < 16 || !hash_equals($secret, $given)) {
    fail('Not found.', 404);
}
if (!ai_enabled()) {
    fail('AI drafting is off. Add ANTHROPIC_API_KEY.');
}
enforce_rate_limit('cron-drafts', 3, 3600, 'Already ran recently.');

$count = int_query('count', 1, 1, 3);
try {
    $made = run_scheduled_drafts($count, fn ($m) => error_log("[moneymentor] cron: $m"));
} catch (Throwable $e) {
    error_log('[moneymentor] cron drafts failed: ' . $e->getMessage());
    fail('Drafting failed: ' . $e->getMessage(), 502);
}
json_out(['success' => true, 'drafted' => $made]);
