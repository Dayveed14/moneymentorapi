<?php
declare(strict_types=1);

require_once __DIR__ . '/article_ai.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/pexels.php';

/** The first admin account, used as the author of scripted articles. */
function first_admin_id(): int
{
    $id = db()->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if (!$id) {
        throw new RuntimeException('No admin account exists yet. Run bin/migrate.php first.');
    }
    return (int) $id;
}

/**
 * Drafts $count new articles (picking fresh topics) and emails the admins a review link.
 * Used by bin/draft_articles.php and the scheduled-run URL.
 */
function run_scheduled_drafts(int $count, callable $log): array
{
    $made = [];
    $ideas = ai_article_ideas();
    foreach (array_slice($ideas, 0, $count) as $idea) {
        $a = ai_write_article($idea['topic'], $idea['category']);
        $saved = save_article_with_photo($a, first_admin_id(), 'draft', true);
        $made[] = ['id' => $saved['id'], 'title' => $a['title'], 'photo' => $saved['photo']];
        $log("drafted #{$saved['id']}: {$a['title']}" . ($saved['photo'] ? '' : ' (no photo)'));
    }
    if ($made) {
        $list = implode('', array_map(fn ($m) => '<li><a href="' . htmlspecialchars(frontend_url('editarticle/' . $m['id']), ENT_QUOTES) . '">'
            . htmlspecialchars($m['title'], ENT_QUOTES) . '</a></li>', $made));
        $admins = db()->query("SELECT email FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $email) {
            send_mail($email, count($made) . ' new article draft' . (count($made) === 1 ? '' : 's') . ' to review',
                mail_layout('New drafts to review', '<p>The AI writer drafted these. Check the facts listed on each draft, edit, then publish.</p><ul>' . $list . '</ul>'),
                "New AI drafts to review:\n" . implode("\n", array_map(fn ($m) => "- {$m['title']}: " . frontend_url('editarticle/' . $m['id']), $made)));
        }
    }
    return $made;
}
