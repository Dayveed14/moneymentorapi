<?php
declare(strict_types=1);

/*
 * AI article drafts. Two providers; set either key in .env:
 *   GEMINI_API_KEY     Google Gemini (https://aistudio.google.com/apikey). Used when set.
 *                      GEMINI_MODEL defaults to gemini-3.5-flash.
 *   ANTHROPIC_API_KEY  Claude (https://console.anthropic.com).
 * Both are asked for structured JSON in the shapes below, so replies always parse.
 * Drafts are always saved as drafts with review notes; a person publishes them.
 */

require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/articles.php';

function ai_enabled(): bool
{
    return (bool) (env('GEMINI_API_KEY') || env('ANTHROPIC_API_KEY'));
}

/** Which AI writes the drafts: "gemini" when its key is set, otherwise "claude". */
function ai_provider(): string
{
    return env('GEMINI_API_KEY') ? 'gemini' : 'claude';
}

const AI_SYSTEM_PROMPT = <<<'TXT'
You write articles for MoneyMentor, a free Nigerian financial-literacy and scam-awareness website.
Readers are everyday Nigerians: salary earners, traders, students, parents. Many read on a phone.

Voice: plain, warm, practical English. Short sentences and paragraphs. Use Naira (₦) and Nigerian
examples (POS agents, ajo/esusu, school fees, rent paid yearly, transfers, USSD, loan apps).
Never use Pidgin unless asked. Never shame the reader.

Accuracy rules (very important, an editor checks every draft):
- Do not invent statistics, quotes, studies, laws, interest rates, fees, phone numbers, USSD codes or website addresses.
- If a specific figure would help, describe it in general terms instead ("a few percent a month", "check your bank's current rate").
- You may name public institutions (CBN, SEC Nigeria, FCCPC, EFCC, NDIC, PenCom) only for what they generally do.
- Never recommend a specific company, app, bank or investment product.
- Never tell readers to share an OTP, PIN, password or BVN with anyone.
- List every factual claim an editor should double-check in fact_check_notes.

Format of body: blocks separated by one blank line. A block starting with "## " is a section heading.
A block whose lines all start with "- " is a bullet list. Everything else is a paragraph.
Use 3 to 5 section headings. End with a section "## What to do now" with 3 to 5 bullet points.
Length: 600 to 900 words. No title inside the body. No markdown other than "## " and "- ".
TXT;

/** Asks the configured AI for JSON matching $schema and returns it as an array. */
function ai_tool_call(string $toolName, string $toolDescription, array $schema, string $prompt, int $maxTokens = 4000): array
{
    return ai_provider() === 'gemini'
        ? gemini_json($schema, $prompt, $maxTokens)
        : claude_tool_call($toolName, $toolDescription, $schema, $prompt, $maxTokens);
}

/**
 * Gemini generateContent with a JSON response schema.
 * Google has changed how the schema option is written over time, so this tries the
 * current forms in turn and falls back to describing the schema in the prompt.
 */
function gemini_json(array $schema, string $prompt, int $maxTokens): array
{
    $base = rtrim((string) env('GEMINI_API_BASE', 'https://generativelanguage.googleapis.com'), '/');
    $model = (string) env('GEMINI_MODEL', 'gemini-3.5-flash');
    $url = "$base/v1beta/models/" . rawurlencode($model) . ':generateContent';
    $schemaText = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // Thinking models spend part of the output budget on reasoning, so leave room
    $limit = max($maxTokens * 3, 8192);

    $variants = [
        ['responseMimeType' => 'application/json', 'responseJsonSchema' => $schema, 'maxOutputTokens' => $limit],
        ['responseFormat' => ['text' => ['mimeType' => 'APPLICATION_JSON', 'schema' => $schema]], 'maxOutputTokens' => $limit],
        ['responseMimeType' => 'application/json', 'maxOutputTokens' => $limit],
    ];
    @set_time_limit(240);
    $lastError = '';
    foreach ($variants as $i => $config) {
        $text = $prompt;
        if ($i === 2) {
            $text .= "\n\nReply with only a JSON object that matches this JSON Schema:\n$schemaText";
        }
        $payload = [
            'systemInstruction' => ['parts' => [['text' => AI_SYSTEM_PROMPT]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $text]]]],
            'generationConfig' => $config,
        ];
        [$status, $body] = http_request('POST', $url, [
            'x-goog-api-key: ' . env('GEMINI_API_KEY', ''),
            'Content-Type: application/json',
        ], json_encode($payload), 180);
        $data = json_decode($body, true);

        if ($status === 400 && $i < 2 && preg_match('/Unknown name|Invalid JSON payload|response_?json_?schema|response_?format|not supported/i', $body)) {
            $lastError = $data['error']['message'] ?? 'unsupported option';
            continue; // try the next way of asking for JSON
        }
        if ($status >= 300 || !is_array($data)) {
            $msg = $data['error']['message'] ?? "HTTP $status";
            throw new RuntimeException("The Gemini request failed: $msg");
        }
        $cand = $data['candidates'][0] ?? null;
        if (!$cand) {
            $why = $data['promptFeedback']['blockReason'] ?? 'no answer';
            throw new RuntimeException("Gemini returned no draft ($why). Try a different topic.");
        }
        if (($cand['finishReason'] ?? '') === 'MAX_TOKENS') {
            throw new RuntimeException('The Gemini reply was cut off. Try again.');
        }
        $out = '';
        foreach ($cand['content']['parts'] ?? [] as $part) {
            if (empty($part['thought']) && isset($part['text'])) {
                $out .= $part['text'];
            }
        }
        $json = ai_parse_json($out);
        if ($json === null) {
            throw new RuntimeException('Gemini\'s reply wasn\'t valid JSON. Try again.');
        }
        return $json;
    }
    throw new RuntimeException("Gemini rejected the request: $lastError");
}

/** Reads a JSON object from model text, tolerating ```json fences or text around it. */
function ai_parse_json(string $text): ?array
{
    $text = trim($text);
    $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
    $data = json_decode($text, true);
    if (!is_array($data) && preg_match('/\{.*\}/s', $text, $m)) {
        $data = json_decode($m[0], true);
    }
    return is_array($data) ? $data : null;
}

/** Claude Messages API with a forced tool call; returns the tool input. */
function claude_tool_call(string $toolName, string $toolDescription, array $schema, string $prompt, int $maxTokens = 4000): array
{
    $base = rtrim((string) env('ANTHROPIC_API_BASE', 'https://api.anthropic.com'), '/');
    $payload = [
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        'max_tokens' => $maxTokens,
        'system' => AI_SYSTEM_PROMPT,
        'tools' => [['name' => $toolName, 'description' => $toolDescription, 'input_schema' => $schema]],
        'tool_choice' => ['type' => 'tool', 'name' => $toolName],
        'messages' => [['role' => 'user', 'content' => $prompt]],
    ];
    @set_time_limit(180);
    [$status, $body] = http_request('POST', "$base/v1/messages", [
        'x-api-key: ' . env('ANTHROPIC_API_KEY', ''),
        'anthropic-version: 2023-06-01',
        'content-type: application/json',
    ], json_encode($payload), 150);

    $data = json_decode($body, true);
    if ($status >= 300 || !is_array($data)) {
        $msg = $data['error']['message'] ?? "HTTP $status";
        throw new RuntimeException("The AI request failed: $msg");
    }
    foreach ($data['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'tool_use' && ($block['name'] ?? '') === $toolName && is_array($block['input'] ?? null)) {
            if (($data['stop_reason'] ?? '') === 'max_tokens') {
                throw new RuntimeException('The AI reply was cut off. Try again.');
            }
            return $block['input'];
        }
    }
    throw new RuntimeException('The AI did not return an article. Try again.');
}

function existing_article_titles(int $limit = 80): array
{
    return db()->query("SELECT title FROM articles ORDER BY created_at DESC LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
}

/** Six fresh topic ideas that don't repeat existing articles. */
function ai_article_ideas(): array
{
    $titles = existing_article_titles();
    $input = ai_tool_call('suggest_topics', 'Suggest article topics for MoneyMentor.', [
        'type' => 'object',
        'properties' => [
            'ideas' => [
                'type' => 'array', 'minItems' => 3, 'maxItems' => 8,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'topic' => ['type' => 'string', 'description' => 'A specific article idea, under 90 characters'],
                        'category' => ['type' => 'string', 'enum' => ARTICLE_CATEGORIES],
                        'why' => ['type' => 'string', 'description' => 'One sentence: why readers need this now'],
                    ],
                    'required' => ['topic', 'category', 'why'],
                ],
            ],
        ],
        'required' => ['ideas'],
    ], "Suggest 6 useful article ideas for Nigerian readers. Mix scam awareness with saving, budgeting, debt, investing and planning. "
        . "Avoid these existing articles:\n- " . implode("\n- ", $titles ?: ['(none yet)']), 1500);

    return array_values(array_filter(array_map(fn ($i) => [
        'topic' => mb_substr(trim((string) ($i['topic'] ?? '')), 0, 120),
        'category' => in_array($i['category'] ?? '', ARTICLE_CATEGORIES, true) ? $i['category'] : 'Financial Planning',
        'why' => mb_substr(trim((string) ($i['why'] ?? '')), 0, 200),
    ], $input['ideas'] ?? []), fn ($i) => $i['topic'] !== ''));
}

/** Writes one article. Returns a validated array ready to save. */
function ai_write_article(string $topic = '', string $category = ''): array
{
    $titles = existing_article_titles();
    $ask = $topic !== ''
        ? "Write an article about: $topic"
        : 'Pick a timely, useful topic for Nigerian readers that is not already covered, and write the article.';
    if ($category !== '') {
        $ask .= "\nCategory: $category";
    }
    $ask .= "\n\nExisting articles (don't repeat them):\n- " . implode("\n- ", $titles ?: ['(none yet)']);

    $a = ai_tool_call('save_article', 'Save the finished article draft.', [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => 'string', 'description' => 'Clear, specific headline, under 90 characters, no clickbait'],
            'summary' => ['type' => 'string', 'description' => 'One or two sentences for the article card, under 250 characters'],
            'category' => ['type' => 'string', 'enum' => ARTICLE_CATEGORIES],
            'body' => ['type' => 'string', 'description' => 'The article, in the body format from the instructions'],
            'image_queries' => [
                'type' => 'array', 'minItems' => 2, 'maxItems' => 3, 'items' => ['type' => 'string'],
                'description' => 'Stock-photo searches for a cover photo, most specific first, e.g. "nigerian woman using phone", "savings money jar". Plain English, 2-5 words, no text-in-image ideas.',
            ],
            'fact_check_notes' => [
                'type' => 'array', 'items' => ['type' => 'string'],
                'description' => 'Each factual claim, rule or institution reference an editor should verify before publishing',
            ],
        ],
        'required' => ['title', 'summary', 'category', 'body', 'image_queries', 'fact_check_notes'],
    ], $ask);

    $title = trim((string) ($a['title'] ?? ''));
    $summary = trim((string) ($a['summary'] ?? ''));
    $body = trim(str_replace("\r\n", "\n", (string) ($a['body'] ?? '')));
    if ($title === '' || $summary === '' || mb_strlen($body) < 400) {
        throw new RuntimeException('The AI draft was incomplete. Try again.');
    }
    $cat = in_array($a['category'] ?? '', ARTICLE_CATEGORIES, true) ? $a['category'] : ($category ?: 'Financial Planning');
    $notes = array_values(array_filter(array_map(fn ($n) => trim((string) $n), (array) ($a['fact_check_notes'] ?? []))));

    return [
        'title' => mb_substr($title, 0, 200),
        'summary' => mb_substr($summary, 0, 300),
        'category' => $cat,
        'body' => $body,
        'image_queries' => array_slice(array_map('strval', (array) ($a['image_queries'] ?? [])), 0, 3),
        'review_notes' => implode("\n", $notes),
    ];
}

/**
 * Inserts an article (from the AI or the starter pack) with an optional Pexels photo.
 * Returns ['id' => int, 'photo' => bool].
 */
function save_article_with_photo(array $a, ?int $authorId, string $status, bool $aiGenerated, ?string $publishedAt = null, bool $withPhoto = true): array
{
    require_once __DIR__ . '/pexels.php';
    $photo = null;
    if ($withPhoto && stock_photos_enabled()) {
        try {
            $photo = article_photo(array_merge($a['image_queries'] ?? [], [$a['category'] . ' money', 'money']));
        } catch (Throwable $e) {
            error_log('[moneymentor] photo: ' . $e->getMessage());
        }
    }
    try {
        db()->prepare('
            INSERT INTO articles (title, summary, body, category, image_path, image_public_id, image_credit, image_credit_url,
                                  image_source_url, author_id, status, published_date, ai_generated, review_notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $a['title'], $a['summary'], $a['body'], $a['category'],
            $photo['path'] ?? '', $photo['public_id'] ?? null, $photo['credit'] ?? null, $photo['credit_url'] ?? null, $photo['source_url'] ?? null,
            $authorId, $status, $status === 'published' ? ($publishedAt ?? gmdate('Y-m-d H:i:s')) : null,
            $aiGenerated ? 1 : 0, $a['review_notes'] ?? null,
        ]);
    } catch (Throwable $e) {
        if ($photo) {
            delete_stored_image($photo['path'], $photo['public_id']);
        }
        throw $e;
    }
    return ['id' => (int) db()->lastInsertId(), 'photo' => (bool) $photo];
}
