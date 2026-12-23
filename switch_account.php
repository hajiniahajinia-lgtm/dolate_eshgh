<?php
// Account-switch deployment marker: this endpoint is shipped with the login flow.
session_start();
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/remember_device.php";

// تعویض حساب فقط با درخواست POST و توکن CSRF معتبر انجام می‌شود.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('روش درخواست مجاز نیست.');
}

$submitted_token = $_POST['csrf_token'] ?? '';
if (
    empty($_SESSION['remember_devices_csrf']) ||
    !is_string($submitted_token) ||
    !hash_equals($_SESSION['remember_devices_csrf'], $submitted_token)
) {
    http_response_code(403);
    exit('درخواست معتبر نیست. صفحه را تازه‌سازی کنید و دوباره تلاش کنید.');
}

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// فقط اعتبارنامهٔ ماندگار همین مرورگر لغو می‌شود؛ سایر دستگاه‌ها دست‌نخورده می‌مانند.
remember_device_revoke_current($conn);

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}
session_destroy();

header('Location: login.php?account_switch=1');
exit;
