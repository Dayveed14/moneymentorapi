<?php
declare(strict_types=1);

/*
 * Free stock photos for articles, re-hosted on Cloudinary (or the database)
 * like any other article image. Two sources; set either key in .env:
 *   PIXABAY_API_KEY  https://pixabay.com/api/docs/ (key shown once you log in)
 *   PEXELS_API_KEY   https://www.pexels.com/api/   (new keys are paused at the moment)
 * Pixabay is used when both are set. Both ask that images are downloaded to your
 * own storage rather than hotlinked, which is what this does. Each photo is
 * credited to its photographer under the article's image.
 */

require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/articles.php';

function pexels_enabled(): bool
{
    return (bool) env('PEXELS_API_KEY');
}

function pixabay_enabled(): bool
{
    return (bool) env('PIXABAY_API_KEY');
}

/** True when either stock-photo source is configured. */
function stock_photos_enabled(): bool
{
    return pixabay_enabled() || pexels_enabled();
}

/** Searches whichever source is configured (Pixabay first). */
function stock_photo_find(string $query, array $skipUrls = []): ?array
{
    return pixabay_enabled() ? pixabay_find($query, $skipUrls) : pexels_find($query, $skipUrls);
}

/** Pixabay search: same result shape as pexels_find(). */
function pixabay_find(string $query, array $skipUrls = []): ?array
{
    $base = rtrim((string) env('PIXABAY_API_BASE', 'https://pixabay.com/api'), '/');
    $url = $base . '/?' . http_build_query([
        'key' => env('PIXABAY_API_KEY', ''),
        'q' => mb_substr($query, 0, 100),
        'image_type' => 'photo',
        'orientation' => 'horizontal',
        'safesearch' => 'true',
        'min_width' => 1200,
        'per_page' => 30,
    ]);
    [$status, $body] = http_request('GET', $url, [], null, 20);
    if ($status === 400 && stripos($body, 'key') !== false) {
        throw new RuntimeException('Pixabay rejected the API key. Check PIXABAY_API_KEY.');
    }
    if ($status === 429) {
        throw new RuntimeException('Pixabay rate limit reached. Try again in a minute.');
    }
    if ($status >= 300) {
        throw new RuntimeException("Pixabay search failed (HTTP $status)");
    }
    foreach (json_decode($body, true)['hits'] ?? [] as $h) {
        $page = (string) ($h['pageURL'] ?? '');
        if (empty($h['largeImageURL']) || in_array($page, $skipUrls, true)) {
            continue;
        }
        $user = (string) ($h['user'] ?? 'Pixabay');
        return [
            'image_url' => $h['largeImageURL'],
            'photographer' => $user,
            'photographer_url' => isset($h['user_id']) ? "https://pixabay.com/users/{$user}-{$h['user_id']}/" : 'https://pixabay.com',
            'page_url' => $page,
            'alt' => (string) ($h['tags'] ?? ''),
        ];
    }
    return null;
}

/**
 * Searches Pexels and returns the first landscape photo that isn't already used
 * on the site (photo pages in $skipUrls). Null when nothing suitable is found.
 */
function pexels_find(string $query, array $skipUrls = []): ?array
{
    $base = rtrim((string) env('PEXELS_API_BASE', 'https://api.pexels.com/v1'), '/');
    $url = $base . '/search?' . http_build_query(['query' => $query, 'orientation' => 'landscape', 'per_page' => 30]);
    [$status, $body] = http_request('GET', $url, ['Authorization: ' . env('PEXELS_API_KEY', '')], null, 20);
    if ($status === 401 || $status === 403) {
        throw new RuntimeException('Pexels rejected the API key. Check PEXELS_API_KEY.');
    }
    if ($status === 429) {
        throw new RuntimeException('Pexels rate limit reached. Try again later.');
    }
    if ($status >= 300) {
        throw new RuntimeException("Pexels search failed (HTTP $status)");
    }
    $photos = json_decode($body, true)['photos'] ?? [];
    foreach ($photos as $p) {
        if (empty($p['src']['large2x']) || in_array($p['url'] ?? '', $skipUrls, true)) {
            continue;
        }
        return [
            'image_url' => $p['src']['large2x'],
            'photographer' => (string) ($p['photographer'] ?? 'Pexels'),
            'photographer_url' => (string) ($p['photographer_url'] ?? 'https://www.pexels.com'),
            'page_url' => (string) ($p['url'] ?? ''),
            'alt' => (string) ($p['alt'] ?? ''),
        ];
    }
    return null;
}

/** Photo pages already used by articles, so each article gets its own picture. */
function used_photo_urls(): array
{
    return db()->query('SELECT image_source_url FROM articles WHERE image_source_url IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Finds a photo for $query, downloads it, checks it and stores it.
 * Tries each query in turn (most specific first). Returns
 * ['path', 'public_id', 'credit', 'credit_url', 'source_url'] or null.
 * Throws only for problems worth reporting (bad key, rate limit).
 */
function article_photo(array $queries, array $skipUrls = []): ?array
{
    $skipUrls = array_merge($skipUrls, used_photo_urls());
    foreach (array_filter(array_map('trim', $queries)) as $q) {
        $photo = stock_photo_find($q, $skipUrls);
        if (!$photo) {
            continue;
        }
        [$status, $bytes] = http_request('GET', $photo['image_url'], [], null, 40);
        if ($status >= 300 || strlen($bytes) > MAX_IMAGE_BYTES || strlen($bytes) < 1000) {
            continue;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mmimg');
        file_put_contents($tmp, $bytes);
        try {
            $mime = image_mime($tmp);
            if (!$mime) {
                continue;
            }
            $stored = store_image_file($tmp, $mime);
        } finally {
            @unlink($tmp);
        }
        return $stored + [
            'credit' => mb_substr($photo['photographer'], 0, 160),
            'credit_url' => mb_substr($photo['photographer_url'], 0, 300),
            'source_url' => mb_substr($photo['page_url'], 0, 300),
        ];
    }
    return null;
}
