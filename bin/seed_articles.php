<?php
/*
 * Loads the starter articles in database/articles.json, each with a Pexels photo.
 *   php bin/seed_articles.php                  publish them all (skips titles that already exist)
 *   php bin/seed_articles.php --status=draft   add them as drafts instead
 *   php bin/seed_articles.php --no-photos      skip the photos
 *   php bin/seed_articles.php --dry-run        just list what would happen
 *   php bin/seed_articles.php --limit=5        only the first 5
 *   php bin/seed_articles.php --file=path.json another file in the same format
 * Safe to run more than once. Photos need PEXELS_API_KEY; they go to Cloudinary when it's set up.
 */
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/ai_drafts.php';

$opts = getopt('', ['status:', 'no-photos', 'dry-run', 'limit:', 'file:']);
$file = $opts['file'] ?? __DIR__ . '/../database/articles.json';
$status = $opts['status'] ?? 'published';
$withPhotos = !isset($opts['no-photos']);
$dry = isset($opts['dry-run']);
$limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : PHP_INT_MAX;
$say = fn (string $m) => fwrite(STDOUT, "[seed] $m\n");

if (!in_array($status, ['published', 'draft'], true)) {
    fwrite(STDERR, "--status must be published or draft\n");
    exit(1);
}
$articles = json_decode((string) @file_get_contents($file), true);
if (!is_array($articles)) {
    fwrite(STDERR, "Could not read $file as JSON.\n");
    exit(1);
}
if ($withPhotos && !pexels_enabled()) {
    $say('PEXELS_API_KEY is not set, so articles will have no photos. Add the key and use "Find another photo" later, or rerun after deleting them.');
    $withPhotos = false;
}
if ($withPhotos) {
    $say(cloudinary_config() ? 'photos will be uploaded to Cloudinary' : 'Cloudinary is not set up: photos will be stored in the database');
}

$exists = db()->prepare('SELECT COUNT(*) FROM articles WHERE LOWER(title) = LOWER(?)');
$author = $dry ? 0 : first_admin_id();
$added = $skipped = $noPhoto = 0;
$total = min(count($articles), $limit);

foreach (array_slice($articles, 0, $limit) as $i => $a) {
    $n = $i + 1;
    foreach (['title', 'summary', 'category', 'body'] as $field) {
        if (empty($a[$field]) || !is_string($a[$field])) {
            $say("#$n skipped: missing $field");
            $skipped++;
            continue 2;
        }
    }
    if (!in_array($a['category'], ARTICLE_CATEGORIES, true)) {
        $say("#$n skipped: unknown category \"{$a['category']}\"");
        $skipped++;
        continue;
    }
    $exists->execute([$a['title']]);
    if ((int) $exists->fetchColumn() > 0) {
        $say("$n/$total already there: {$a['title']}");
        $skipped++;
        continue;
    }
    if ($dry) {
        $say("$n/$total would add: {$a['title']} [{$a['category']}]");
        continue;
    }
    // Spread the publish dates over past weeks so the list looks natural (newest first)
    $publishedAt = gmdate('Y-m-d H:i:s', time() - ($i * 3 * 86400) - random_int(0, 36000));
    try {
        $saved = save_article_with_photo([
            'title' => mb_substr($a['title'], 0, 200),
            'summary' => mb_substr($a['summary'], 0, 300),
            'category' => $a['category'],
            'body' => $a['body'],
            'image_queries' => (array) ($a['image_queries'] ?? []),
        ], $author, $status, false, $publishedAt, $withPhotos);
        $added++;
        if ($withPhotos && !$saved['photo']) {
            $noPhoto++;
        }
        $say("$n/$total added #{$saved['id']}: {$a['title']}" . ($withPhotos && !$saved['photo'] ? ' (no photo found)' : ''));
    } catch (Throwable $e) {
        $say("$n/$total FAILED: {$a['title']}: " . $e->getMessage());
    }
}
$say("done: $added added, $skipped skipped" . ($noPhoto ? ", $noPhoto without a photo" : '') . '.');
