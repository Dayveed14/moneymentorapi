<?php
// Stand-in for Pixabay, Pexels, Gemini and Claude, so the tests never call (or pay for) the real services.
// Start it with:  php -S 127.0.0.1:8097 tests/mock/router.php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = __DIR__ . '/requests.log';
file_put_contents($log, $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . ' auth=' . ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '-') . "\n", FILE_APPEND);

if (preg_match('#^/img(\d+)\.jpg$#', $uri, $m)) {
    header('Content-Type: image/jpeg');
    if (function_exists('imagecreatetruecolor')) {
        // A plain coloured "photo", different for each number
        $n = (int) $m[1];
        $im = imagecreatetruecolor(1200, 800);
        imagefill($im, 0, 0, imagecolorallocate($im, ($n * 53) % 256, ($n * 97) % 256, ($n * 151) % 256));
        imagejpeg($im, null, 80);
    } else {
        echo base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNzAK/9sAQwAKBwcIBwYKCAgICwoKCw4YEA4NDQ4dFRYRGCMfJSQiHyIhJis3LyYpNCkhIjBBMTQ5Oz4+PiUuRElDPEg3PT47/9sAQwEKCwsODQ4cEBAcOygiKDs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7/8AAEQgAFAAgAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8AbRRRSPnAooooAKKKKACiiigD/9k=');
    }
    exit;
}
if ($uri === '/pixabay/' || $uri === '/pixabay') {
    header('Content-Type: application/json');
    if (($_GET['key'] ?? '') !== 'test-pixabay-key') { http_response_code(400); echo '[ERROR 400] "key" is wrong or missing.'; exit; }
    $q = $_GET['q'] ?? '';
    $seed = abs(crc32($q)) % 500; $hits = [];
    for ($k = 0; $k < 30; $k++) { $id = 9000 + $seed + $k; $n = $id % 40 + 1;
        $hits[] = ['id' => $id, 'pageURL' => "https://pixabay.com/photos/test-$id/", 'largeImageURL' => "http://127.0.0.1:8097/img$n.jpg",
                   'user' => "pixuser$id", 'user_id' => $id, 'tags' => $q]; }
    echo json_encode(['total' => 30, 'totalHits' => 30, 'hits' => $hits]); exit;
}
if ($uri === '/v1/search') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'test-pexels-key') {
        http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit;
    }
    $q = $_GET['query'] ?? '';
    if (str_contains($q, 'nothing-found')) { echo json_encode(['photos' => []]); exit; }
    $seed = abs(crc32($q)) % 500;
    $photos = [];
    for ($k = 0; $k < 30; $k++) {
        $id = $seed + $k;
        $n = $id % 40 + 1;
        $photos[] = ['id' => $id, 'url' => "https://www.pexels.com/photo/test-$id/", 'photographer' => "Photographer $id",
            'photographer_url' => "https://www.pexels.com/@photographer-$id", 'alt' => $q,
            'src' => ['large2x' => "http://127.0.0.1:8097/img$n.jpg", 'large' => "http://127.0.0.1:8097/img$n.jpg"]];
    }
    header('Content-Type: application/json');
    echo json_encode(['page' => 1, 'per_page' => 30, 'photos' => $photos]);
    exit;
}
if (preg_match('#^/v1beta/models/([^/:]+):generateContent$#', $uri, $mm)) {
    header('Content-Type: application/json');
    if (($_SERVER['HTTP_X_GOOG_API_KEY'] ?? '') !== 'test-gemini-key') {
        http_response_code(400); echo json_encode(['error' => ['code' => 400, 'message' => 'API key not valid. Please pass a valid API key.', 'status' => 'INVALID_ARGUMENT']]); exit;
    }
    $req = json_decode(file_get_contents('php://input'), true);
    file_put_contents(__DIR__ . '/last_gemini.json', json_encode($req, JSON_PRETTY_PRINT));
    file_put_contents(__DIR__ . '/requests.log', 'gemini ' . $mm[1] . ' ' . implode(',', array_keys($req['generationConfig'] ?? [])) . "\n", FILE_APPEND);
    $gc = $req['generationConfig'] ?? [];
    // Simulate an API that doesn't know responseJsonSchema (fallback test)
    if (file_exists(__DIR__ . '/reject_jsonschema') && isset($gc['responseJsonSchema'])) {
        http_response_code(400); echo json_encode(['error' => ['code' => 400, 'message' => 'Invalid JSON payload received. Unknown name "responseJsonSchema" at \'generation_config\': Cannot find field.', 'status' => 'INVALID_ARGUMENT']]); exit;
    }
    if (empty($req['systemInstruction']['parts'][0]['text'])) { http_response_code(500); echo '{"error":{"message":"no system"}}'; exit; }
    $prompt = $req['contents'][0]['parts'][0]['text'];
    $schema = $gc['responseJsonSchema'] ?? $gc['responseFormat']['text']['schema'] ?? null;
    $isIdeas = $schema ? isset($schema['properties']['ideas']) : str_contains($prompt, '"ideas"');
    if ($isIdeas) {
        $out = ['ideas' => [
            ['topic' => 'Fake CBN grant messages on WhatsApp', 'category' => 'Scams & Fraud', 'why' => 'They are spreading fast.'],
            ['topic' => 'Saving for rent paid yearly', 'category' => 'Savings', 'why' => 'Rent is the biggest bill.'],
            ['topic' => 'Buy now, pay later: is it worth it?', 'category' => 'Debt Management', 'why' => 'More shops offer it.'],
        ]];
    } else {
        preg_match('/about: (.+)/', $prompt, $m);
        $topic = trim($m[1] ?? 'Smart money habits');
        $body = "## Why this matters\n\n" . str_repeat("Plain practical advice for readers about $topic. ", 12)
            . "\n\n## How it works\n\n" . str_repeat("More detail that helps the reader act safely. ", 12)
            . "\n\n## What to do now\n\n- Check before you pay\n- Never share your OTP\n- Ask someone you trust";
        $out = ['title' => "Gemini guide: $topic", 'summary' => "What every Nigerian should know about $topic.", 'category' => 'Savings',
            'body' => $body, 'image_queries' => ['nigerian woman phone', 'money'],
            'fact_check_notes' => ['Confirm the rates quoted with the bank', 'Check the FCCPC link is current']];
    }
    $text = json_encode($out);
    if (!$schema) { $text = "```json\n$text\n```"; } // plain JSON mode may wrap in fences
    echo json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [
        ['text' => 'thinking...', 'thought' => true], ['text' => $text]]], 'finishReason' => 'STOP']],
        'modelVersion' => $mm[1]]);
    exit;
}
if ($uri === '/v1/messages') {
    header('Content-Type: application/json');
    if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'test-claude-key' || ($_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '') !== '2023-06-01') {
        http_response_code(401); echo json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]); exit;
    }
    $req = json_decode(file_get_contents('php://input'), true);
    file_put_contents(__DIR__ . '/last_request.json', json_encode($req, JSON_PRETTY_PRINT));
    $tool = $req['tool_choice']['name'];
    $prompt = $req['messages'][0]['content'];
    if ($tool === 'suggest_topics') {
        $input = ['ideas' => [
            ['topic' => 'Fake CBN grant messages on WhatsApp', 'category' => 'Scams & Fraud', 'why' => 'They are spreading fast.'],
            ['topic' => 'Saving for rent paid yearly', 'category' => 'Savings', 'why' => 'Rent is the biggest bill.'],
            ['topic' => 'Buy now, pay later: is it worth it?', 'category' => 'Debt Management', 'why' => 'More shops offer it.'],
        ]];
    } else {
        preg_match('/about: (.+)/', $prompt, $m);
        $topic = trim($m[1] ?? 'Smart money habits');
        $body = "## Why this matters\n\n" . str_repeat("Plain practical advice for readers about $topic. ", 12)
            . "\n\n## How it works\n\n" . str_repeat("More detail that helps the reader act safely. ", 12)
            . "\n\n## What to do now\n\n- Check before you pay\n- Never share your OTP\n- Ask someone you trust";
        $input = ['title' => "Guide: $topic", 'summary' => "What every Nigerian should know about $topic.", 'category' => 'Scams & Fraud',
            'body' => $body, 'image_queries' => ['nigerian woman phone', 'money'],
            'fact_check_notes' => ['Confirm the CBN has not launched any grant by WhatsApp', 'Check the FCCPC link is current']];
    }
    echo json_encode(['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $req['model'],
        'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $tool, 'input' => $input]],
        'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 10, 'output_tokens' => 10]]);
    exit;
}
http_response_code(404);
