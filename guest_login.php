<?php
session_start();
require_once __DIR__ . '/db.php';

// اگر کاربر همین حالا وارد شده است، حساب جدید نساز.
if (!empty($_SESSION['user_id'])) {
    header('Location: profile.php');
    exit;
}

// برای هر بازدیدکننده یک حساب مهمان مستقل با شمارهٔ ساختگی ۱۱ رقمی بساز.
// پیش‌شمارهٔ 000 عمداً شمارهٔ موبایل واقعی نیست و فقط برای پرکردن فیلد الزامی است.
$guest_username = 'مهمان'; // نام موقت؛ پس از ساخت حساب، کد یکتا از شناسه حساب ساخته می‌شود.
$guest_user_id = 0;

for ($attempt = 0; $attempt < 10; $attempt++) {
    $guest_phone = '000' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);

    $insert = $conn->prepare(
        "INSERT INTO users (username, phone, national_id, password) VALUES (?, ?, NULL, NULL)"
    );

    if (!$insert) {
        error_log('guest_login.php: insert prepare failed: ' . $conn->error);
        break;
    }

    $insert->bind_param('ss', $guest_username, $guest_phone);

    try {
        $created = $insert->execute();
    } catch (Throwable $e) {
        $created = false;
        error_log('guest_login.php: guest insert failed: ' . $e->getMessage());
    }

    if ($created) {
        $guest_user_id = (int)$insert->insert_id;
        $insert->close();
        break;
    }

    $duplicate = ((int)$insert->errno === 1062);
    if (!$duplicate) {
        error_log('guest_login.php: guest insert error: ' . $insert->error);
    }
    $insert->close();

    if (!$duplicate) {
        break;
    }
}

if ($guest_user_id <= 0) {
    http_response_code(500);
    exit('ورود مهمان در حال حاضر انجام نشد. لطفاً دوباره تلاش کنید.');
}

// کد اختصاصی بر پایه شناسه یکتای همین حساب ساخته می‌شود؛ بنابراین تکراری نخواهد بود.
$guest_username = 'مهمان-' . $guest_user_id;
$update = $conn->prepare("UPDATE users SET username = ? WHERE id = ?");
if (!$update) {
    error_log('guest_login.php: username update prepare failed: ' . $conn->error);
    http_response_code(500);
    exit('ساخت نام کاربری مهمان انجام نشد. لطفاً دوباره تلاش کنید.');
}
$update->bind_param('si', $guest_username, $guest_user_id);
if (!$update->execute()) {
    error_log('guest_login.php: username update failed: ' . $update->error);
    $update->close();
    http_response_code(500);
    exit('ساخت نام کاربری مهمان انجام نشد. لطفاً دوباره تلاش کنید.');
}
$update->close();

session_regenerate_id(true);
$_SESSION['user_id'] = $guest_user_id;
$_SESSION['username'] = $guest_username;
$_SESSION['is_guest'] = true;
$_SESSION['guest_phone'] = $guest_phone;

header('Location: profile.php');
exit;
