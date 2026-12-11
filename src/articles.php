<?php
declare(strict_types=1);

require_once __DIR__ . '/cloudinary.php';

// Keep in sync with ARTICLE_CATEGORIES in the frontend (src/lib/articles.js)
const ARTICLE_CATEGORIES = [
    'Budgeting', 'Savings', 'Investing', 'Debt Management', 'Financial Planning',
    'Retirement', 'Tax Planning', 'Insurance', 'Credit Cards', 'Real Estate', 'Scams & Fraud',
];

// 5 MB keeps each image row under TiDB Cloud's default 6 MiB row-size limit
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

/** Approximate reading time (200 words a minute) computed in SQL from the body. */
const READING_MINUTES_SQL =
    "GREATEST(1, ROUND((CHAR_LENGTH(a.body) - CHAR_LENGTH(REPLACE(a.body, ' ', '')) + 1) / 200))";

function format_article(array $row): array
{
    foreach (['id', 'view_count', 'reading_minutes', 'author_id'] as $intField) {
        if (array_key_exists($intField, $row) && $row[$intField] !== null) {
            $row[$intField] = (int) $row[$intField];
        }
    }
    foreach (['ai_generated', 'has_image'] as $boolField) {
        if (array_key_exists($boolField, $row)) {
            $row[$boolField] = (bool) $row[$boolField];
        }
    }
    return $row;
}

/**
 * Validates an uploaded image by its real contents (not the browser-supplied
 * type or file name), then stores it:
 *  - on Cloudinary when CLOUDINARY_URL is set (production)
 *  - otherwise in the database (handy for local development)
 *
 * Returns ['path' => image URL/path for the frontend, 'public_id' => Cloudinary id or null].
 */
function store_uploaded_image(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        fail('Please upload an article image.');
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        fail('That image is too large. The maximum is 5MB.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        fail('The image upload failed. Please try again.');
    }
    if ($file['size'] > MAX_IMAGE_BYTES) {
        fail('That image is too large. The maximum is 5MB.');
    }

    $mime = image_mime($file['tmp_name']) ?? fail('Please upload a JPEG, PNG or WebP image.');

    try {
        return store_image_file($file['tmp_name'], $mime);
    } catch (Throwable $e) {
        error_log('[moneymentor] ' . $e->getMessage());
        fail('The image couldn\'t be uploaded right now. Please try again in a moment.', 502);
    }
}

/** The file's real image type if it's an allowed, readable image; otherwise null. */
function image_mime(string $path): ?string
{
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    return in_array($mime, ALLOWED_IMAGE_TYPES, true) && @getimagesize($path) !== false ? $mime : null;
}

/**
 * Stores an already-checked image file: on Cloudinary when configured,
 * otherwise in the database. Shared by uploads, the seeding script and AI drafts.
 * Throws on failure.
 */
function store_image_file(string $path, string $mime): array
{
    if (cloudinary_config()) {
        $up = cloudinary_upload($path, $mime);
        return ['path' => $up['url'], 'public_id' => $up['public_id']];
    }

    // No Cloudinary configured: keep the image in the database
    $data = file_get_contents($path);
    $stmt = db()->prepare('INSERT INTO article_images (mime, byte_size, data) VALUES (?, ?, ?)');
    $stmt->bindValue(1, $mime);
    $stmt->bindValue(2, strlen($data), PDO::PARAM_INT);
    $stmt->bindValue(3, $data, PDO::PARAM_LOB);
    $stmt->execute();

    return ['path' => 'api/image.php?id=' . db()->lastInsertId(), 'public_id' => null];
}

/** Removes an article's image from wherever it is stored. */
function delete_stored_image(?string $imagePath, ?string $publicId = null): void
{
    if ($publicId) {
        cloudinary_destroy($publicId);
    } elseif ($imagePath && preg_match('/image\.php\?id=(\d+)/', $imagePath, $m)) {
        db()->prepare('DELETE FROM article_images WHERE id = ?')->execute([(int) $m[1]]);
    }
}


/** Search engines, link previews and monitors: their visits aren't readers. */
function is_bot_request(): bool
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|curl|wget|python|httpclient|monitor|uptime|headless|lighthouse/i', $ua);
}

/**
 * Counts a view at most once per visitor per article per day.
 * The visitor is the browser's random id (?visitor=..., kept in localStorage) when sent,
 * otherwise IP + browser. Either way only a salted hash is stored.
 */
function count_article_view(int $articleId): bool
{
    if (is_bot_request()) {
        return false;
    }
    $given = (string) ($_GET['visitor'] ?? '');
    $source = preg_match('/^[a-zA-Z0-9-]{16,64}$/', $given)
        ? 'v:' . $given
        : 'ip:' . client_ip() . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $visitor = substr(hash_hmac('sha256', $source, (string) env('APP_SECRET', '')), 0, 32);
    $pdo = db();
    $ins = $pdo->prepare('INSERT IGNORE INTO article_views (article_id, visitor, day) VALUES (?, ?, UTC_DATE())');
    $ins->execute([$articleId, $visitor]);
    if ($ins->rowCount() !== 1) {
        return false;
    }
    $pdo->prepare('UPDATE articles SET view_count = view_count + 1 WHERE id = ?')->execute([$articleId]);
    if (random_int(1, 50) === 1) {
        $pdo->exec('DELETE FROM article_views WHERE day < UTC_DATE() - INTERVAL 2 DAY');
    }
    return true;
}
