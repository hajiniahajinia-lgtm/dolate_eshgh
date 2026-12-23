<?php
session_start();
require_once __DIR__ . '/db.php';
function guest_community_h($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
if (empty($_SESSION['guest_submit_csrf'])) $_SESSION['guest_submit_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['guest_submit_csrf'];
$community_id = (int)($_GET['id'] ?? 0);
$community = null;
$stmt = $conn->prepare("SELECT id,name,approach FROM communities WHERE id=? LIMIT 1");
if ($stmt) { $stmt->bind_param('i',$community_id); $stmt->execute(); $community=$stmt->get_result()->fetch_assoc(); $stmt->close(); }
$topics = [];
$categories = [];
if ($community) {
    $stmt = $conn->prepare("SELECT id,title,description,created_at,closed,category_id,topic_intent FROM topics WHERE community_id=? ORDER BY created_at DESC,id DESC");
    if ($stmt) { $stmt->bind_param('i',$community_id); $stmt->execute(); $res=$stmt->get_result(); while($row=$res->fetch_assoc()) $topics[]=$row; $stmt->close(); }
    $stmt = $conn->prepare("SELECT id,name FROM topic_categories WHERE is_active=1 AND (community_id IS NULL OR community_id=?) ORDER BY community_id IS NOT NULL ASC,sort_order ASC,name ASC");
    if ($stmt) { $stmt->bind_param('i',$community_id); $stmt->execute(); $res=$stmt->get_result(); while($row=$res->fetch_assoc()) $categories[]=$row; $stmt->close(); }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $community ? guest_community_h($community['name']) : 'جامعه پیدا نشد' ?> | نه به من</title>
<style>
*{box-sizing:border-box}body{font-family:tahoma,Arial,sans-serif;background:#f2f6fa;color:#263238;margin:0;padding:14px;line-height:1.95}.wrap{max-width:1000px;margin:0 auto}.panel,.topic{background:#fff;border:1px solid #dce5ed;border-radius:12px;padding:16px;margin-bottom:14px;min-width:0}.header{background:linear-gradient(125deg,#ffe4eb,#ffefd6,#e7f8d9,#dff4ff,#e9e0ff);border-color:#e2dff0}.actions{display:flex;gap:8px;flex-wrap:wrap}.btn{display:inline-block;text-decoration:none;background:#216b45;color:#fff;border:0;border-radius:7px;padding:8px 12px;font:inherit;font-size:13px;cursor:pointer}.secondary{background:#fff;color:#216b45;border:1px solid #216b45}.topic h2{font-size:18px;margin:0 0 7px;overflow-wrap:anywhere}.meta{font-size:12px;color:#667085}.description{white-space:pre-wrap;overflow-wrap:anywhere;color:#4b5563;margin:8px 0}.ideas{margin-top:12px;padding:12px;background:#f8fafc;border:1px solid #e5eaf0;border-radius:9px}.idea{background:#fff;border:1px solid #e4e7ec;border-radius:8px;padding:10px;margin-top:8px;white-space:pre-wrap;overflow-wrap:anywhere}.notice{margin-top:12px;background:#eef8f0;border:1px solid #c8e6ce;border-radius:8px;padding:10px;font-size:13px}.empty{color:#667085}label{display:block;font-size:13px;margin-top:9px}input,select,textarea{width:100%;box-sizing:border-box;padding:10px;margin-top:5px;border:1px solid #cbd5df;border-radius:7px;font:inherit;background:#fff}textarea{resize:vertical}.form-panel{background:#f8fbff;border:1px solid #d8e5f2;border-radius:9px;padding:12px;margin-top:12px}.form-panel h3{margin:0 0 8px;font-size:16px}.form-panel button{margin-top:10px}.hint{font-size:12px;color:#667085}.private-note{font-size:12px;color:#52616b;background:#f3f6f8;padding:8px;border-radius:6px;margin-top:8px}@media(max-width:520px){body{padding:8px}.panel,.topic{padding:12px}.actions{flex-direction:column}.actions .btn{text-align:center;width:100%}}
</style></head>
<body><main class="wrap">
<?php if (!$community): ?>
<section class="panel"><h1>جامعه پیدا نشد</h1><p>این جامعه در دسترس نیست یا نشانی آن معتبر نیست.</p><a class="btn" href="guest_communities.php">بازگشت به جامعه‌ها</a></section>
<?php else: ?>
<section class="panel header">
<h1 style="margin:0 0 6px"><?= guest_community_h($community['name']) ?></h1>
<?php if (trim((string)($community['approach'] ?? '')) !== ''): ?><p><?= nl2br(guest_community_h($community['approach'])) ?></p><?php endif; ?>
<p>مشاهده و مطالعهٔ این جامعه آزاد است. برای طرح موضوع یا ایده، فقط نام کاربری دلخواه و شماره تلفن لازم است؛ نیازی به ثبت‌نام، رمز عبور یا کد پیامکی نیست.</p>
<div class="actions"><a class="btn secondary" href="guest_communities.php">بازگشت به جامعه‌ها</a><a class="btn secondary" href="login.php">ورود</a></div>
<?php if (isset($_GET['submitted'])): ?><div class="notice">مشارکت شما با موفقیت ثبت و بلافاصله منتشر شد.</div><?php endif; ?>
<div class="form-panel">
<h3>✍️ طرح موضوع تازه</h3>
<form action="guest_submit.php" method="post">
<input type="hidden" name="csrf_token" value="<?= guest_community_h($csrf) ?>"><input type="hidden" name="contribution_type" value="topic"><input type="hidden" name="community_id" value="<?= (int)$community_id ?>">
<label>نامی که کنار مشارکت شما نمایش داده شود</label><input type="text" name="author_name" maxlength="100" required>
<label>شماره تلفن (محرمانه و غیرقابل‌نمایش برای عموم)</label><input type="tel" name="phone" inputmode="tel" autocomplete="tel" required>
<label>دسته‌بندی موضوع</label><select name="topic_category_id" required><option value="">انتخاب دسته‌بندی</option><?php foreach($categories as $category): ?><option value="<?= (int)$category['id'] ?>"><?= guest_community_h($category['name']) ?></option><?php endforeach; ?></select>
<label>نوع موضوع</label><select name="topic_intent" required><option value="decision">اجرایی و تصمیم‌گیری</option><option value="knowledge">دانش‌محور</option><option value="law">قانون‌گذاری</option></select>
<label>عنوان موضوع</label><textarea name="topic_title" rows="2" maxlength="100" required></textarea>
<label>شرح موضوع (اختیاری)</label><textarea name="topic_description" rows="3" maxlength="500"></textarea>
<label>ایده یا پیشنهاد اولیه (اختیاری)</label><textarea name="initial_idea" rows="4" maxlength="25000"></textarea>
<p class="hint">موضوع پس از ثبت، بدون انتظار برای تأیید مدیر منتشر می‌شود.</p>
<button class="btn" type="submit">ثبت و انتشار موضوع</button></form>
<div class="private-note">شماره تلفن برای عموم نمایش داده نمی‌شود. لطفاً شماره‌ای وارد کنید که در صورت نیاز امکان تماس با شما وجود داشته باشد.</div>
</div>
</section>
<?php if (!$topics): ?><section class="panel empty">هنوز موضوعی برای این جامعه ثبت نشده است.</section><?php else: foreach($topics as $topic): ?>
<section class="topic" id="topic-<?= (int)$topic['id'] ?>">
<h2><?= guest_community_h($topic['title']) ?></h2>
<div class="meta"><?= !empty($topic['closed']) ? '📦 موضوع بسته‌شده' : '🟢 موضوع باز' ?><?= !empty($topic['created_at']) ? ' · ثبت: '.guest_community_h($topic['created_at']) : '' ?></div>
<?php if (trim((string)($topic['description'] ?? '')) !== ''): ?><div class="description"><?= nl2br(guest_community_h($topic['description'])) ?></div><?php endif; ?>
<?php
$author = 'مشارکت‌کننده';
$author_stmt = $conn->prepare("SELECT author_name FROM guest_contributions WHERE topic_id=? AND contribution_type='topic' ORDER BY id ASC LIMIT 1");
if($author_stmt){$topic_id_for_author=(int)$topic['id'];$author_stmt->bind_param('i',$topic_id_for_author);$author_stmt->execute();$author_row=$author_stmt->get_result()->fetch_assoc();if($author_row)$author=$author_row['author_name'];$author_stmt->close();}
?>
<div class="meta">طرح‌کننده: <?= guest_community_h($author) ?></div>
<div class="ideas"><strong>💡 ایده‌ها و پیشنهادها</strong>
<?php
$ideas=[];
$idea_stmt=$conn->prepare("(SELECT i.id,i.content,COALESCE(u.username,'عضو سامانه') AS author_name,i.created_at FROM ideas i LEFT JOIN users u ON u.id=i.user_id WHERE i.topic_id=?) UNION ALL (SELECT g.id,g.content,g.author_name,g.created_at FROM guest_contributions g WHERE g.topic_id=? AND g.contribution_type='idea') ORDER BY created_at ASC,id ASC");
if($idea_stmt){$tid=(int)$topic['id'];$idea_stmt->bind_param('ii',$tid,$tid);$idea_stmt->execute();$idea_result=$idea_stmt->get_result();while($row=$idea_result->fetch_assoc())$ideas[]=$row;$idea_stmt->close();}
?>
<?php if(!$ideas): ?><p class="meta">هنوز ایده‌ای ثبت نشده است.</p><?php else: foreach($ideas as $idea): ?><div class="idea"><div><?= nl2br(guest_community_h($idea['content'])) ?></div><div class="meta" style="margin-top:7px">ارائه‌دهنده: <?= guest_community_h($idea['author_name']) ?> · <?= guest_community_h($idea['created_at']) ?></div></div><?php endforeach; endif; ?>
</div>
<?php if(empty($topic['closed'])): ?>
<div class="form-panel"><h3>ثبت ایده برای این موضوع</h3><form action="guest_submit.php" method="post">
<input type="hidden" name="csrf_token" value="<?= guest_community_h($csrf) ?>"><input type="hidden" name="contribution_type" value="idea"><input type="hidden" name="community_id" value="<?= (int)$community_id ?>"><input type="hidden" name="topic_id" value="<?= (int)$topic['id'] ?>">
<label>نامی که نمایش داده شود</label><input type="text" name="author_name" maxlength="100" required>
<label>شماره تلفن (محرمانه)</label><input type="tel" name="phone" inputmode="tel" autocomplete="tel" required>
<label>متن ایده یا پیشنهاد</label><textarea name="content" rows="4" maxlength="25000" required></textarea>
<p class="hint">ایده پس از ثبت، بلافاصله منتشر می‌شود و شماره تلفن نمایش داده نمی‌شود.</p><button class="btn" type="submit">ثبت و انتشار ایده</button></form></div>
<?php endif; ?>
</section>
<?php endforeach; endif; ?>
<?php endif; ?>
</main></body></html>
