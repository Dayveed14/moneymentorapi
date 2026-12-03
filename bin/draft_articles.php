<?php
/*
 * Draft new articles with AI from the command line (or a scheduled task).
 *   php bin/draft_articles.php                  one draft on a fresh topic
 *   php bin/draft_articles.php --count=3
 *   php bin/draft_articles.php --topic="Spotting fake POS reversals" --category="Budgeting"
 * Needs ANTHROPIC_API_KEY (and PEXELS_API_KEY for photos). Drafts are never published automatically.
 */
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/ai_drafts.php';

$opts = getopt('', ['count:', 'topic:', 'category:']);
$log = fn (string $m) => fwrite(STDOUT, "[draft] $m\n");

if (!ai_enabled()) {
    fwrite(STDERR, "ANTHROPIC_API_KEY is not set. Add it to .env first.\n");
    exit(1);
}
try {
    if (!empty($opts['topic'])) {
        $a = ai_write_article((string) $opts['topic'], (string) ($opts['category'] ?? ''));
        $saved = save_article_with_photo($a, first_admin_id(), 'draft', true);
        $log("drafted #{$saved['id']}: {$a['title']}" . ($saved['photo'] ? '' : ' (no photo)'));
    } else {
        run_scheduled_drafts(max(1, min(5, (int) ($opts['count'] ?? 1))), $log);
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[draft] failed: ' . $e->getMessage() . "\n");
    exit(1);
}
$log('done. Review the drafts in Admin → Articles.');
