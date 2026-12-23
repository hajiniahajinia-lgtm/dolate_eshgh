<?php
session_start();
require_once __DIR__ . '/db.php';

function guest_submit_fail(int $status, string $message): void {
    http_response_code($status);
    exit($message);
}
function guest_submit_length(string $value): int {
    if (function_exists('mb_strlen')) return mb_strlen($value, 'UTF-8');
    preg_match_all('/./us', $value, $matches);
    return count($matches[0]);
}
function guest_submit_digits(string $value): string {
    return strtr($value, [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') guest_submit_fail(405, 'درخواست نامعتبر است.');
if (empty($_SESSION['guest_submit_csrf']) || !is_string($_POST['csrf_token'] ?? null) ||
    !hash_equals($_SESSION['guest_submit_csrf'], $_POST['csrf_token'])) {
    guest_submit_fail(403, 'نشست معتبر نیست؛ صفحه را تازه‌سازی کنید و دوباره تلاش کنید.');
}
$type = (string)($_POST['contribution_type'] ?? '');
$name = trim((string)($_POST['author_name'] ?? ''));
$phone = preg_replace('/[\s\-()]/u', '', guest_submit_digits(trim((string)($_POST['phone'] ?? ''))));
$community_id = (int)($_POST['community_id'] ?? 0);
$content = trim((string)($_POST['content'] ?? ''));
if (!in_array($type, ['topic','idea'], true)) guest_submit_fail(400, 'نوع مشارکت معتبر نیست.');
if ($name === '' || guest_submit_length($name) < 2 || guest_submit_length($name) > 100) guest_submit_fail(400, 'نام باید بین ۲ تا ۱۰۰ نویسه باشد.');
if (!preg_match('/^\+?[0-9]{10,15}$/', $phone)) guest_submit_fail(400, 'شماره تلفن را با رقم‌های معتبر وارد کنید.');
if ($content === '') guest_submit_fail(400, $type === 'topic' ? 'عنوان موضوع الزامی است.' : 'متن ایده الزامی است.');
$remote_ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if (filter_var($remote_ip, FILTER_VALIDATE_IP) === false) guest_submit_fail(400, 'امکان تشخیص اتصال شما وجود ندارد؛ دوباره تلاش کنید.');
$ip_hash = hash('sha256', $remote_ip, true);
$rate = $conn->prepare("SELECT COUNT(*) AS total FROM guest_contributions WHERE ip_hash=? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
if (!$rate) guest_submit_fail(500, 'امکان بررسی درخواست وجود ندارد.');
$rate->bind_param('s', $ip_hash);
$rate->execute();
$count = (int)($rate->get_result()->fetch_assoc()['total'] ?? 0);
$rate->close();
if ($count >= 5) guest_submit_fail(429, 'تعداد ارسال‌ها در یک ساعت بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.');

if ($type === 'topic') {
    $title = trim((string)($_POST['topic_title'] ?? ''));
    $description = trim((string)($_POST['topic_description'] ?? ''));
    $initial_idea = trim((string)($_POST['initial_idea'] ?? ''));
    $category_id = (int)($_POST['topic_category_id'] ?? 0);
    $intent = (string)($_POST['topic_intent'] ?? 'decision');
    if ($title === '' || guest_submit_length($title) > 100) guest_submit_fail(400, 'عنوان موضوع باید حداکثر ۱۰۰ نویسه باشد.');
    if (guest_submit_length($description) > 500) guest_submit_fail(400, 'شرح موضوع باید حداکثر ۵۰۰ نویسه باشد.');
    if (guest_submit_length($initial_idea) > 25000) guest_submit_fail(400, 'طرح ایده بیش از ۲۵٬۰۰۰ نویسه است.');
    if (!in_array($intent, ['knowledge','decision','law'], true)) guest_submit_fail(400, 'نوع موضوع معتبر نیست.');
    $category = $conn->prepare("SELECT id FROM topic_categories WHERE id=? AND is_active=1 AND (community_id IS NULL OR community_id=?) LIMIT 1");
    if (!$category) guest_submit_fail(500, 'امکان بررسی دسته‌بندی وجود ندارد.');
    $category->bind_param('ii', $category_id, $community_id);
    $category->execute();
    $valid_category = (bool)$category->get_result()->fetch_row();
    $category->close();
    if (!$valid_category) guest_submit_fail(400, 'یک دسته‌بندی معتبر انتخاب کنید.');
    $community = $conn->prepare("SELECT id FROM communities WHERE id=? LIMIT 1");
    $community->bind_param('i', $community_id);
    $community->execute();
    $valid_community = (bool)$community->get_result()->fetch_row();
    $community->close();
    if (!$valid_community) guest_submit_fail(404, 'جامعه موردنظر پیدا نشد.');

    $urgency_minutes = 60;
    $urgency = 1;
    $created_at = date('Y-m-d H:i:s');
    $deadline = date('Y-m-d H:i:s', time() + 3600);
    $priority = 0;
    $urgency_default_minutes = 60;
    $urgency_updated_at = $created_at;
    $topic_purpose = $intent === 'knowledge' ? 'knowledge' : 'execution';

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("INSERT INTO topics (community_id,title,description,user_id,priority,urgency,urgency_minutes,urgency_default_minutes,deadline,created_at,urgency_updated_at,category_id,topic_purpose,topic_intent) VALUES (?,?,?,NULL,?,?,?,?,?,?,?,?,?,?)");
        if (!$stmt) throw new RuntimeException('topic prepare failed');
        $stmt->bind_param('issiiiisssiss', $community_id,$title,$description,$priority,$urgency,$urgency_minutes,$urgency_default_minutes,$deadline,$created_at,$urgency_updated_at,$category_id,$topic_purpose,$intent);
        if (!$stmt->execute()) throw new RuntimeException('topic insert failed');
        $topic_id = (int)$conn->insert_id;
        $stmt->close();

        $guest = $conn->prepare("INSERT INTO guest_contributions (topic_id,contribution_type,author_name,phone,content,ip_hash) VALUES (?,'topic',?,?,NULL,?)");
        if (!$guest) throw new RuntimeException('guest topic prepare failed');
        $guest->bind_param('isss', $topic_id, $name, $phone, $ip_hash);
        if (!$guest->execute()) throw new RuntimeException('guest topic insert failed');
        $guest->close();

        if ($initial_idea !== '') {
            $idea = $conn->prepare("INSERT INTO guest_contributions (topic_id,contribution_type,author_name,phone,content,ip_hash) VALUES (?,'idea',?,?,?,?)");
            if (!$idea) throw new RuntimeException('guest idea prepare failed');
            $idea->bind_param('issss', $topic_id, $name, $phone, $initial_idea, $ip_hash);
            if (!$idea->execute()) throw new RuntimeException('guest idea insert failed');
            $idea->close();
        }
        $conn->commit();
        header('Location: guest_community.php?id=' . $community_id . '&submitted=topic#topic-' . $topic_id);
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('guest_submit topic error: ' . $e->getMessage());
        guest_submit_fail(500, 'ثبت موضوع انجام نشد. لطفاً بعداً دوباره تلاش کنید.');
    }
}

$topic_id = (int)($_POST['topic_id'] ?? 0);
$check = $conn->prepare("SELECT id FROM topics WHERE id=? AND community_id=? AND closed=0 LIMIT 1");
if (!$check) guest_submit_fail(500, 'امکان بررسی موضوع وجود ندارد.');
$check->bind_param('ii', $topic_id, $community_id);
$check->execute();
$valid_topic = (bool)$check->get_result()->fetch_row();
$check->close();
if (!$valid_topic) guest_submit_fail(404, 'موضوع باز و معتبری برای ثبت ایده پیدا نشد.');
if (guest_submit_length($content) > 25000) guest_submit_fail(400, 'متن ایده بیش از ۲۵٬۰۰۰ نویسه است.');
$idea = $conn->prepare("INSERT INTO guest_contributions (topic_id,contribution_type,author_name,phone,content,ip_hash) VALUES (?,'idea',?,?,?,?)");
if (!$idea) guest_submit_fail(500, 'امکان آماده‌سازی ثبت ایده وجود ندارد.');
$idea->bind_param('issss', $topic_id, $name, $phone, $content, $ip_hash);
if (!$idea->execute()) {
    error_log('guest_submit idea error: ' . $idea->error);
    $idea->close();
    guest_submit_fail(500, 'ثبت ایده انجام نشد. لطفاً دوباره تلاش کنید.');
}
$idea->close();
header('Location: guest_community.php?id=' . $community_id . '&submitted=idea#topic-' . $topic_id);
exit;
