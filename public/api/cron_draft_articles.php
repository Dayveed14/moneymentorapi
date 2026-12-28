<?php
// Weekly AI drafts, triggered from outside (Render's free plan has no cron).
//   GET/POST /api/cron_draft_articles.php?key=CRON_SECRET            one draft
//   GET/POST /api/cron_draft_articles.php?key=CRON_SECRET&count=2    up to three
// Called once a week by .github/workflows/weekly-drafts.yml (or cron-job.org).
// Runs at most once every 6 days whatever calls it, so retries can't spend your AI quota.
// AI_AUTO_PUBLISH=true publishes them at once; otherwise they wait as drafts. Admins get an email either way.
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/ai_drafts.php';

require_method('GET', 'POST');
$secret = (string) env('CRON_SECRET', '');
$given = as_text($_GET['key'] ?? $_SERVER['HTTP_X_CRON_KEY'] ?? '');
if (strlen($secret) < 16 || !hash_equals($secret, $given)) {
    fail('Not found.', 404);
}
if (!ai_enabled()) {
    fail('AI drafting is off. Add GEMINI_API_KEY.');
}

$pdo = db();
$last = $pdo->query("SELECT value FROM app_meta WHERE name = 'cron_drafts_last'")->fetchColumn();
$force = ($_GET['force'] ?? '') === '1';
if ($last && !$force && time() - (int) $last < 6 * 86400) {
    json_out([
        'success' => true,
        'skipped' => true,
        'message' => 'Already drafted this week (last run ' . gmdate('Y-m-d H:i', (int) $last) . ' UTC). Add &force=1 to run anyway.',
    ]);
}
// Claim this week's run before starting, so an overlapping call is skipped
$pdo->prepare("REPLACE INTO app_meta (name, value) VALUES ('cron_drafts_last', ?)")->execute([(string) time()]);
$count = int_query('count', 1, 1, 3);

// Answer straight away and keep working, so a scheduler with a short timeout
// (or Render waking up) can't cut the job off halfway.
ignore_user_abort(true);
@set_time_limit(600);
$mode = ai_auto_publish() ? 'publishing' : 'drafting';
$reply = json_encode(['success' => true, 'started' => true, 'count' => $count, 'auto_publish' => ai_auto_publish(), 'message' => ucfirst($mode) . " $count article(s). Admins get an email when they're ready."]);
http_response_code(202);
header('Content-Type: application/json; charset=utf-8');
header('Content-Length: ' . strlen($reply));
header('Connection: close');
echo $reply;
while (ob_get_level() > 0) {
    ob_end_flush();
}
flush();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

try {
    run_scheduled_drafts($count, fn ($m) => log_event('info', "weekly drafts: $m"));
} catch (Throwable $e) {
    // Let the next weekly run try again
    $pdo->prepare("DELETE FROM app_meta WHERE name = 'cron_drafts_last'")->execute();
    log_event('error', 'weekly drafts failed: ' . $e->getMessage());
    alert_admins('weekly-drafts', 'This week\'s AI article failed', $e->getMessage() . "\n\nIt will try again next Monday, or run it now from GitHub → Actions → Weekly article draft (force = 1).");
}
