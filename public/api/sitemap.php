<?php
// GET /api/sitemap.php  →  sitemap.xml for search engines (served as /sitemap.xml by the site's vercel.json).
// Lists the public pages and every published article, with links on FRONTEND_URL.
declare(strict_types=1);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/mail.php'; // frontend_url()

require_method('GET', 'HEAD');
$pdo = db();
$x = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$day = fn (?string $dt) => $dt ? gmdate('Y-m-d', strtotime($dt . ' UTC')) : null;

$latestArticle = $day($pdo->query("SELECT MAX(COALESCE(updated_at, published_date)) FROM articles WHERE status = 'published'")->fetchColumn() ?: null);
$latestAlert = $day($pdo->query("SELECT MAX(updated_at) FROM scam_alerts WHERE status = 'published'")->fetchColumn() ?: null);

// path => [change frequency, priority, last modified]
$pages = [
    '' => ['daily', '1.0', $latestArticle],
    'articles' => ['daily', '0.9', $latestArticle],
    'alerts' => ['daily', '0.9', $latestAlert],
    'verify' => ['monthly', '0.8', null],
    'help-now' => ['monthly', '0.8', null],
    'report' => ['monthly', '0.6', null],
    'modules' => ['monthly', '0.8', null],
    'savings' => ['monthly', '0.7', null],
    'budget' => ['monthly', '0.7', null],
    'finlit' => ['monthly', '0.7', null],
    'module/debt' => ['monthly', '0.7', null],
    'module/investing' => ['monthly', '0.7', null],
    'module/planning' => ['monthly', '0.7', null],
    'simulator' => ['monthly', '0.6', null],
    'questions' => ['monthly', '0.5', null],
    'about' => ['yearly', '0.4', null],
    'contactUs' => ['yearly', '0.3', null],
];

$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
    . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
foreach ($pages as $path => [$freq, $priority, $mod]) {
    $out .= '  <url><loc>' . $x(frontend_url($path)) . '</loc>' . ($mod ? "<lastmod>$mod</lastmod>" : '')
        . "<changefreq>$freq</changefreq><priority>$priority</priority></url>\n";
}

$scheme = (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || ($_SERVER['HTTPS'] ?? '') === 'on') ? 'https' : 'http';
$apiBase = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
$rows = $pdo->query("SELECT id, title, image_path, COALESCE(updated_at, published_date) AS modified
                     FROM articles WHERE status = 'published' ORDER BY published_date DESC LIMIT 5000");
foreach ($rows as $a) {
    $img = '';
    if ($a['image_path'] !== '' && $a['image_path'] !== null) {
        $src = preg_match('#^https?://#', $a['image_path']) ? $a['image_path'] : rtrim($apiBase, '/') . '/' . ltrim($a['image_path'], '/');
        $img = '<image:image><image:loc>' . $x($src) . '</image:loc><image:title>' . $x($a['title']) . '</image:title></image:image>';
    }
    $out .= '  <url><loc>' . $x(frontend_url('article/' . $a['id'])) . '</loc><lastmod>' . $day($a['modified']) . "</lastmod><changefreq>monthly</changefreq><priority>0.8</priority>$img</url>\n";
}
$out .= "</urlset>\n";

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex'); // the sitemap itself shouldn't show up in search results
echo $_SERVER['REQUEST_METHOD'] === 'HEAD' ? '' : $out;
