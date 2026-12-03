<?php
/*
 * Loads the starter articles in database/articles.json, each with a Pexels photo.
 *   php bin/seed_articles.php                  publish them all (skips titles that already exist)
 *   php bin/seed_articles.php --status=draft   add them as drafts instead
 *   php bin/seed_articles.php --no-photos      skip the photos
 *   php bin/seed_articles.php --dry-run        just list what would happen
 *   php bin/seed_articles.php --limit=5        only the first 5
 *   php bin/seed_articles.php --file=path.json another file in the same format
 *   php bin/seed_articles.php --fill-photos    add photos to existing articles that have none
 * Safe to run more than once. Photos need PIXABAY_API_KEY (or PEXELS_API_KEY); they go to Cloudinary when it's set up.
 */
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/ai_drafts.php';

$opts = getopt('', ['status:', 'no-photos', 'dry-run', 'limit:', 'file:', 'fill-photos']);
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
if ($withPhotos && !stock_photos_enabled()) {
    $say('No PIXABAY_API_KEY (or PEXELS_API_KEY) is set, so articles will have no photos. Add a key and use "Find another photo" on each article later.');
    $withPhotos = false;
}
if ($withPhotos) {
    // One test search first, so a wrong key stops here instead of adding articles without photos
    try {
        stock_photo_find('money savings');
    } catch (Throwable $e) {
        fwrite(STDERR, '[seed] ' . $e->getMessage() . "\n");
        exit(1);
    }
    $say((pixabay_enabled() ? 'photos from Pixabay' : 'photos from Pexels') . ', stored on '
        . (cloudinary_config() ? 'Cloudinary' : 'the database (Cloudinary is not set up)'));
}

// --fill-photos: give a photo to every article that has none, then stop
if (isset($opts['fill-photos'])) {
    if (!$withPhotos) {
        fwrite(STDERR, "[seed] --fill-photos needs PIXABAY_API_KEY (or PEXELS_API_KEY).\n");
        exit(1);
    }
    $rows = db()->query("SELECT id, title, category FROM articles WHERE image_path = '' ORDER BY id")->fetchAll();
    $byTitle = [];
    foreach ($articles as $a) {
        $byTitle[mb_strtolower($a['title'] ?? '')] = (array) ($a['image_queries'] ?? []);
    }
    foreach ($rows as $r) {
        $queries = array_merge($byTitle[mb_strtolower($r['title'])] ?? [], [$r['title'], $r['category'] . ' money', 'money']);
        $photo = $dry ? null : article_photo($queries);
        if ($photo) {
            db()->prepare('UPDATE articles SET image_path = ?, image_public_id = ?, image_credit = ?, image_credit_url = ?, image_source_url = ? WHERE id = ?')
                ->execute([$photo['path'], $photo['public_id'], $photo['credit'], $photo['credit_url'], $photo['source_url'], $r['id']]);
        }
        $say(($dry ? 'would add a photo to' : ($photo ? 'photo added to' : 'no photo found for')) . " #{$r['id']}: {$r['title']}");
    }
    $say(count($rows) ? 'done.' : 'every article already has a photo.');
    exit(0);
}

$exists = db()->prepare('SELECT COUNT(*) FROM articles WHERE LOWER(title) = LOWER(?)');
$author = $dry ? null : first_admin_id();
if (!$dry && $author === null) {
    $say('no admin account yet: articles will have no author name (run bin/migrate.php with ADMIN_EMAIL and ADMIN_PASSWORD set to create one)');
}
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
