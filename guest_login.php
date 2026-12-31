<?php
session_start();
require_once __DIR__ . '/db.php';

function guest_device_cookie_options(int $expires): array {
    return ['expires'=>$expires, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Lax'];
}
function guest_device_set_cookie(string $token): void {
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
        setcookie('nabeman_guest_device', $token, guest_device_cookie_options(time() + 365 * 86400));
        $_COOKIE['nabeman_guest_device'] = $token;
    }
}
function guest_device_clear_cookie(): void {
    setcookie('nabeman_guest_device', '', guest_device_cookie_options(time() - 3600));
    unset($_COOKIE['nabeman_guest_device']);
}
function guest_device_new_token(): string {
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

// کاربر واردشده را از حساب فعلی خارج نمی‌کنیم و حساب تازه نمی‌سازیم.
if (!empty($_SESSION['user_id'])) {
    header('Location: profile.php');
    exit;
}

// بازیابی حساب مهمان قبلی همین مرورگر با توکن امن ذخیره‌شده در کوکی.
$device_token = $_COOKIE['nabeman_guest_device'] ?? '';
if (is_string($device_token) && preg_match('/^[A-Za-z0-9_-]{43}$/', $device_token)) {
    $old_hash = hash('sha256', $device_token, true);
    $lookup = $conn->prepare(
        "SELECT rd.id, rd.user_id, u.username
         FROM remembered_devices rd
         INNER JOIN users u ON u.id = rd.user_id
         WHERE rd.token_hash = ? AND rd.expires_at > NOW() AND u.username LIKE 'مهمان-%'
         LIMIT 1"
    );
    if ($lookup) {
        $lookup->bind_param('s', $old_hash);
        if ($lookup->execute()) {
            $guest = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            if ($guest) {
                // تعویض توکن در هر ورود، برای کاهش خطر استفادهٔ مجدد از کوکی قدیمی.
                $new_token = guest_device_new_token();
                $new_hash = hash('sha256', $new_token, true);
                $device_id = (int)$guest['id'];
                $rotate = $conn->prepare(
                    "UPDATE remembered_devices
                     SET token_hash = ?, expires_at = DATE_ADD(NOW(), INTERVAL 365 DAY), last_used_at = NOW()
                     WHERE id = ? AND token_hash = ? AND expires_at > NOW()"
                );
                if ($rotate) {
                    $rotate->bind_param('sis', $new_hash, $device_id, $old_hash);
                    $rotated = $rotate->execute() && $rotate->affected_rows === 1;
                    $rotate->close();
                    if ($rotated) {
                        session_regenerate_id(true);
                        $_SESSION['user_id'] = (int)$guest['user_id'];
                        $_SESSION['username'] = (string)$guest['username'];
                        $_SESSION['is_guest'] = true;
                        guest_device_set_cookie($new_token);
                        header('Location: profile.php');
                        exit;
                    }
                }
            }
        } else {
            $lookup->close();
        }
    } else {
        error_log('guest_login.php: remembered guest lookup prepare failed: ' . $conn->error);
    }
} elseif ($device_token !== '') {
    guest_device_clear_cookie();
}

// ساخت حساب تازه برای مرورگری که هنوز حساب مهمان ندارد.
$guest_username = 'مهمان';
$guest_user_id = 0;
$guest_phone = '';
for ($attempt = 0; $attempt < 10; $attempt++) {
    $guest_phone = '000' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $insert = $conn->prepare("INSERT INTO users (username, phone, national_id, password) VALUES (?, ?, NULL, NULL)");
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
    if (!$duplicate) error_log('guest_login.php: guest insert error: ' . $insert->error);
    $insert->close();
    if (!$duplicate) break;
}
if ($guest_user_id <= 0) {
    http_response_code(500);
    exit('ورود مهمان در حال حاضر انجام نشد. لطفاً دوباره تلاش کنید.');
}

// کد اختصاصی هر حساب از شناسهٔ یکتای آن ساخته می‌شود.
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

// کوکی یک‌ساله با ویژگی‌های امن؛ در دیتابیس فقط هش توکن ذخیره می‌شود.
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
    try {
        $new_token = guest_device_new_token();
        $token_hash = hash('sha256', $new_token, true);
        $remember = $conn->prepare(
            "INSERT INTO remembered_devices (user_id, token_hash, expires_at, last_used_at)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 365 DAY), NOW())"
        );
        if ($remember) {
            $remember->bind_param('is', $guest_user_id, $token_hash);
            if ($remember->execute()) {
                guest_device_set_cookie($new_token);
            } else {
                error_log('guest_login.php: remembered guest token insert failed: ' . $remember->error);
            }
            $remember->close();
        } else {
            error_log('guest_login.php: remembered guest token prepare failed: ' . $conn->error);
        }
    } catch (Throwable $e) {
        error_log('guest_login.php: remembered guest token creation failed: ' . $e->getMessage());
    }
}

header('Location: profile.php');
exit;
