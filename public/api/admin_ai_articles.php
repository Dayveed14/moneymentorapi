<?php
// AI article drafts and stock photos (admin)
//   GET  /api/admin_ai_articles.php                 → { ai_enabled, photos_enabled }
//   POST { action: "ideas" }                        → six topic ideas
//   POST { action: "draft", topic?, category? }     → writes a draft (with a Pexels photo) and returns its id
//   POST { action: "new_photo", id, query? }        → swaps an article's photo for another Pexels photo
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/article_ai.php';
require_once __DIR__ . '/../../src/pexels.php';

require_method('GET', 'POST');
$admin = require_user('admin');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_out(['success' => true, 'ai_enabled' => ai_enabled(), 'ai_provider' => ai_enabled() ? ai_provider() : null, 'photos_enabled' => stock_photos_enabled()]);
}

$in = input_json();
$action = str_field($in, 'action', 20);

try {
    if ($action === 'ideas' || $action === 'draft') {
        if (!ai_enabled()) {
            fail('AI drafting is off. Add GEMINI_API_KEY to the server settings.');
        }
    }
    // Every action here calls a paid or rate-limited outside service (Gemini, Pixabay)
    if (in_array($action, ['ideas', 'draft', 'new_photo'], true)) {
        enforce_rate_limit('ai:' . $admin['id'], 30, 3600, 'That\'s a lot of AI requests in an hour. Try again later.');
    }

    if ($action === 'ideas') {
        json_out(['success' => true, 'ideas' => ai_article_ideas()]);
    }

    if ($action === 'draft') {
        $topic = str_field($in, 'topic', 200);
        $category = str_field($in, 'category', 50);
        if ($category !== '' && !in_array($category, ARTICLE_CATEGORIES, true)) {
            fail('Choose a category from the list.');
        }
        $a = ai_write_article($topic, $category);
        $saved = save_article_with_photo($a, (int) $admin['id'], 'draft', true);
        json_out([
            'success' => true,
            'article_id' => $saved['id'],
            'title' => $a['title'],
            'message' => 'Draft ready. Check the facts listed at the top, then publish.' . ($saved['photo'] ? '' : ' No photo was added; upload one or try "Find another photo".'),
        ], 201);
    }

    if ($action === 'new_photo') {
        if (!stock_photos_enabled()) {
            fail('Stock photos are off. Add PIXABAY_API_KEY (or PEXELS_API_KEY) to the server settings.');
        }
        $stmt = db()->prepare('SELECT id, title, category, image_path, image_public_id, image_source_url FROM articles WHERE id = ?');
        $stmt->execute([(int) ($in['id'] ?? 0)]);
        $art = $stmt->fetch() ?: fail('Article not found.', 404);
        $query = str_field($in, 'query', 80);
        $queries = $query !== '' ? [$query] : [$art['title'], $art['category'] . ' money', 'money'];
        $photo = article_photo($queries, array_filter([$art['image_source_url']]));
        if (!$photo) {
            fail('No new photo found for that search. Try different words.');
        }
        db()->prepare('UPDATE articles SET image_path = ?, image_public_id = ?, image_credit = ?, image_credit_url = ?, image_source_url = ? WHERE id = ?')
            ->execute([$photo['path'], $photo['public_id'], $photo['credit'], $photo['credit_url'], $photo['source_url'], $art['id']]);
        delete_stored_image($art['image_path'], $art['image_public_id']);
        json_out(['success' => true, 'message' => 'Photo updated.', 'image_path' => $photo['path'], 'image_credit' => $photo['credit'], 'image_credit_url' => $photo['credit_url']]);
    }
} catch (RuntimeException $e) {
    log_event('warning', 'AI request failed: ' . $e->getMessage());
    fail($e->getMessage(), 502);
}

fail('Unknown action.');
