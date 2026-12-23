<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/remember_device.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !is_string($_POST['csrf_token'] ?? null) ||
    empty($_SESSION['remember_devices_csrf']) ||
    !hash_equals($_SESSION['remember_devices_csrf'], $_POST['csrf_token'])) {
    http_response_code(403);
    exit('درخواست معتبر نیست. صفحه را تازه‌سازی و دوباره تلاش کنید.');
}

$user_id = (int)$_SESSION['user_id'];
$stmt = $conn->prepare("DELETE FROM remembered_devices WHERE user_id=?");
if (!$stmt) {
    error_log('manage_remembered_devices: prepare failed: ' . $conn->error);
    http_response_code(500);
    exit('امکان لغو دستگاه‌های به‌خاطرسپرده‌شده وجود ندارد.');
}
$stmt->bind_param('i', $user_id);
if (!$stmt->execute()) {
    error_log('manage_remembered_devices: delete failed: ' . $stmt->error);
    $stmt->close();
    http_response_code(500);
    exit('امکان لغو دستگاه‌های به‌خاطرسپرده‌شده وجود ندارد.');
}
$stmt->close();
remember_device_clear_cookie();
header('Location: profile.php?devices_revoked=1');
exit;
