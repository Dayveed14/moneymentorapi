<?php
declare(strict_types=1);

require_once __DIR__ . '/article_ai.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/pexels.php';

/** The first admin account, used as the author of scripted articles (null if there's none yet). */
function first_admin_id(): ?int
{
    $id = db()->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    return $id ? (int) $id : null;
}

/** AI_AUTO_PUBLISH=true makes scheduled articles go live at once instead of waiting as drafts. */
function ai_auto_publish(): bool
{
    return env_bool('AI_AUTO_PUBLISH');
}

/**
 * Writes $count new articles (picking fresh topics) and emails the admins.
 * With AI_AUTO_PUBLISH on they are published straight away (articles without a photo
 * still wait as drafts, so the page never shows a bare card); otherwise they are drafts.
 * Used by bin/draft_articles.php and the weekly URL.
 */
function run_scheduled_drafts(int $count, callable $log, ?bool $publish = null): array
{
    $publish ??= ai_auto_publish();
    $made = [];
    $ideas = ai_article_ideas();
    foreach (array_slice($ideas, 0, $count) as $idea) {
        $a = ai_write_article($idea['topic'], $idea['category']);
        $saved = save_article_with_photo($a, first_admin_id(), 'draft', true);
        $live = false;
        if ($publish && $saved['photo']) {
            db()->prepare("UPDATE articles SET status = 'published', published_date = UTC_TIMESTAMP() WHERE id = ?")->execute([$saved['id']]);
            $live = true;
        }
        $made[] = ['id' => $saved['id'], 'title' => $a['title'], 'photo' => $saved['photo'], 'published' => $live];
        $log(($live ? 'published' : 'drafted') . " #{$saved['id']}: {$a['title']}" . ($saved['photo'] ? '' : ' (no photo, kept as draft)'));
    }
    if ($made && array_filter($made, fn ($m) => $m['published'])) {
        $live = array_values(array_filter($made, fn ($m) => $m['published']));
        $waiting = array_values(array_filter($made, fn ($m) => !$m['published']));
        $li = fn ($m, $path) => '<li><a href="' . htmlspecialchars(frontend_url($path . $m['id']), ENT_QUOTES) . '">' . htmlspecialchars($m['title'], ENT_QUOTES) . '</a>'
            . ' (<a href="' . htmlspecialchars(frontend_url('editarticle/' . $m['id']), ENT_QUOTES) . '">edit</a>)</li>';
        $html = '<p>These AI-written articles are now live. Skim them and use the checklist on each one (open Edit) to confirm the facts; '
            . 'you can edit or unpublish any of them.</p><ul>' . implode('', array_map(fn ($m) => $li($m, 'article/'), $live)) . '</ul>'
            . ($waiting ? '<p>Kept as drafts because no photo was found:</p><ul>' . implode('', array_map(fn ($m) => $li($m, 'editarticle/'), $waiting)) . '</ul>' : '');
        $text = "Published:\n" . implode("\n", array_map(fn ($m) => "- {$m['title']}: " . frontend_url('article/' . $m['id']), $live))
            . ($waiting ? "\nKept as drafts (no photo):\n" . implode("\n", array_map(fn ($m) => "- {$m['title']}: " . frontend_url('editarticle/' . $m['id']), $waiting)) : '');
        foreach (db()->query("SELECT email FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN) as $email) {
            send_mail($email, count($live) . ' new article' . (count($live) === 1 ? ' is' : 's are') . ' live on MoneyMentor', mail_layout('New articles published', $html), $text);
        }
    } elseif ($made) {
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
