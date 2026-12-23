<?php
require_once __DIR__ . '/db.php';

function public_community_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$community_id = (int)($_GET['id'] ?? 0);
$community = null;
$stmt = $conn->prepare("SELECT id, name, approach FROM communities WHERE id=? LIMIT 1");
if ($stmt) {
    $stmt->bind_param('i', $community_id);
    $stmt->execute();
    $community = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$topics = [];
if ($community) {
    $stmt = $conn->prepare(
        "SELECT id, title, description, created_at, closed
         FROM topics WHERE community_id=? ORDER BY created_at DESC, id DESC"
    );
    if ($stmt) {
        $stmt->bind_param('i', $community_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) $topics[] = $row;
        $stmt->close();
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $community ? public_community_h($community['name']) : 'جامعه پیدا نشد' ?> | نه به من</title>
<style>
*{box-sizing:border-box}
body{font-family:tahoma,Arial,sans-serif;background:#f2f6fa;color:#263238;margin:0;padding:14px;line-height:1.95}
.wrap{max-width:1000px;margin:0 auto}
.panel,.topic{background:#fff;border:1px solid #dce5ed;border-radius:12px;padding:16px;margin-bottom:14px;min-width:0}
.header{background:linear-gradient(125deg,#ffe4eb,#ffefd6,#e7f8d9,#dff4ff,#e9e0ff);border-color:#e2dff0}
.actions{display:flex;gap:8px;flex-wrap:wrap}
.btn{display:inline-block;text-decoration:none;background:#216b45;color:#fff;border:0;border-radius:7px;padding:8px 12px;font:inherit;font-size:13px}
.secondary{background:#fff;color:#216b45;border:1px solid #216b45}
.topic h2{font-size:18px;margin:0 0 7px;overflow-wrap:anywhere}
.meta{font-size:12px;color:#667085}
.description{white-space:pre-wrap;overflow-wrap:anywhere;color:#4b5563;margin:8px 0}
.ideas{margin-top:12px;padding:12px;background:#f8fafc;border:1px solid #e5eaf0;border-radius:9px}
.idea{background:#fff;border:1px solid #e4e7ec;border-radius:8px;padding:10px;margin-top:8px;white-space:pre-wrap;overflow-wrap:anywhere}
.notice{margin-top:12px;background:#eef8f0;border:1px solid #c8e6ce;border-radius:8px;padding:10px;font-size:13px}
.empty{color:#667085}
@media(max-width:520px){body{padding:8px}.panel,.topic{padding:12px}.actions{flex-direction:column}.actions .btn{text-align:center;width:100%}}
</style>
</head>
<body><main class="wrap">
<?php if (!$community): ?>
<section class="panel">
<h1>جامعه پیدا نشد</h1>
<p>این جامعه در دسترس نیست یا نشانی آن معتبر نیست.</p>
<a class="btn" href="guest_communities.php">بازگشت به جامعه‌ها</a>
</section>
<?php else: ?>
<section class="panel header">
<h1 style="margin:0 0 6px"><?= public_community_h($community['name']) ?></h1>
<?php if (trim((string)($community['approach'] ?? '')) !== ''): ?>
<p><?= nl2br(public_community_h($community['approach'])) ?></p>
<?php endif; ?>
<p>مشاهده و مطالعهٔ این جامعه، موضوعات و ایده‌ها آزاد است. برای ثبت موضوع، ارائه ایده، گفت‌وگو و رأی‌دادن باید وارد حساب کاربری شوید.</p>
<div class="actions">
<a class="btn secondary" href="guest_communities.php">بازگشت به جامعه‌ها</a>
<a class="btn secondary" href="login.php">ورود برای مشارکت</a>
<a class="btn" href="register.php">ثبت‌نام</a>
</div>
</section>
<?php if (!$topics): ?>
<section class="panel empty">هنوز موضوعی برای این جامعه ثبت نشده است.</section>
<?php else: foreach ($topics as $topic): ?>
<section class="topic" id="topic-<?= (int)$topic['id'] ?>">
<h2><?= public_community_h($topic['title']) ?></h2>
<div class="meta">
<?= !empty($topic['closed']) ? '📦 موضوع بسته‌شده' : '🟢 موضوع باز' ?>
<?= !empty($topic['created_at']) ? ' · ثبت: '.public_community_h($topic['created_at']) : '' ?>
</div>
<?php if (trim((string)($topic['description'] ?? '')) !== ''): ?>
<div class="description"><?= nl2br(public_community_h($topic['description'])) ?></div>
<?php endif; ?>
<div class="ideas"><strong>💡 ایده‌ها و پیشنهادها</strong>
<?php
$ideas = [];
$idea_stmt = $conn->prepare(
    "SELECT i.id, i.content, COALESCE(u.username, 'عضو سامانه') AS author_name, i.created_at
     FROM ideas i LEFT JOIN users u ON u.id=i.user_id
     WHERE i.topic_id=? ORDER BY i.created_at ASC, i.id ASC"
);
if ($idea_stmt) {
    $topic_id = (int)$topic['id'];
    $idea_stmt->bind_param('i', $topic_id);
    $idea_stmt->execute();
    $idea_result = $idea_stmt->get_result();
    while ($idea_row = $idea_result->fetch_assoc()) $ideas[] = $idea_row;
    $idea_stmt->close();
}
?>
<?php if (!$ideas): ?>
<p class="meta">هنوز ایده‌ای ثبت نشده است.</p>
<?php else: foreach ($ideas as $idea): ?>
<div class="idea">
<div><?= nl2br(public_community_h($idea['content'])) ?></div>
<div class="meta" style="margin-top:7px">ارائه‌دهنده: <?= public_community_h($idea['author_name']) ?> · <?= public_community_h($idea['created_at']) ?></div>
</div>
<?php endforeach; endif; ?>
</div>
<?php if (empty($topic['closed'])): ?>
<div class="notice">برای ارائه ایده یا ادامه گفت‌وگو درباره این موضوع، <a href="login.php">وارد حساب خود شوید</a>.</div>
<?php endif; ?>
</section>
<?php endforeach; endif; ?>
<?php endif; ?>
</main></body></html>
