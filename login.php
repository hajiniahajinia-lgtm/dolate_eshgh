<?php
// Account-switch deployment marker: keep this endpoint included in upload-only releases.
session_start();
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/remember_device.php";

// اگر کاربر قبلاً این دستگاه را به خاطر سپرده باشد، ورود امن با توکن چرخشی انجام می‌شود.
if (empty($_SESSION['user_id'])) {
    remember_device_try_login($conn);
}
if (!empty($_SESSION['user_id'])) {
    header("Location: profile.php");
    exit;
}

$message = '';
if (isset($_GET['account_switch']) && $_GET['account_switch'] === '1') {
    $message = "از حساب قبلی خارج شدید. اکنون می‌توانید با حساب دیگری وارد شوید.";
}
if (empty($_SESSION['login_csrf_token']) || !is_string($_SESSION['login_csrf_token'])) {
    $_SESSION['login_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted_token) || !hash_equals($_SESSION['login_csrf_token'], $submitted_token)) {
        http_response_code(400);
        $message = "درخواست معتبر نیست. صفحه را تازه‌سازی کنید و دوباره تلاش کنید.";
    } else {
        $username_input = $_POST['username'] ?? '';
        $phone_input = $_POST['phone'] ?? '';
        if (!is_string($username_input) || !is_string($phone_input)) {
            http_response_code(400);
            $message = "اطلاعات ارسالی معتبر نیست.";
        } else {
            $username = trim($username_input);
            $phone = preg_replace('/[\s\-()]/u', '', strtr(trim($phone_input), [
                '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5',
                '۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
                '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
            ]));

            if ($username === '' || $phone === '') {
                $message = "لطفاً نام و نام خانوادگی و شماره همراه را وارد کنید.";
            } else {
                $ip_binary = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '');
                $rate_limit_ready = false;
                $login_blocked = false;

                if ($ip_binary !== false) {
                    $rate_insert = $conn->prepare(
                        "INSERT IGNORE INTO login_rate_limits (ip_address, failed_attempts, window_started_at) VALUES (?, 0, NOW())"
                    );
                    if ($rate_insert) {
                        $rate_insert->bind_param("s", $ip_binary);
                        try { $rate_limit_ready = $rate_insert->execute(); }
                        catch (Throwable $e) { error_log("login.php: rate-limit initialization failed: " . $e->getMessage()); }
                        $rate_insert->close();
                    }
                    if ($rate_limit_ready) {
                        $rate_check = $conn->prepare("SELECT blocked_until FROM login_rate_limits WHERE ip_address=? LIMIT 1");
                        if ($rate_check) {
                            $rate_check->bind_param("s", $ip_binary);
                            if ($rate_check->execute()) {
                                $rate_row = $rate_check->get_result()->fetch_assoc();
                                $login_blocked = !empty($rate_row['blocked_until']) && strtotime($rate_row['blocked_until']) > time();
                            } else {
                                $rate_limit_ready = false;
                                error_log("login.php: rate-limit check failed: " . $rate_check->error);
                            }
                            $rate_check->close();
                        } else {
                            $rate_limit_ready = false;
                            error_log("login.php: rate-limit check prepare failed: " . $conn->error);
                        }
                    }
                }

                if ($login_blocked) {
                    http_response_code(429);
                    $message = "تلاش‌های ناموفق زیاد بوده است. لطفاً ۱۵ دقیقه بعد دوباره تلاش کنید.";
                } else {
                    $stmt = $conn->prepare("SELECT id, username FROM users WHERE username=? AND phone=? LIMIT 2");
                    $user = null;
                    $ambiguous = false;
                    if (!$stmt) {
                        error_log("login.php: user lookup prepare failed: " . $conn->error);
                        http_response_code(500);
                        $message = "در حال حاضر امکان ورود وجود ندارد. لطفاً بعداً تلاش کنید.";
                    } else {
                        $stmt->bind_param("ss", $username, $phone);
                        try {
                            $query_ok = $stmt->execute();
                        } catch (Throwable $e) {
                            $query_ok = false;
                            error_log("login.php: user lookup failed: " . $e->getMessage());
                        }
                        if ($query_ok) {
                            $result = $stmt->get_result();
                            if ($result && $result->num_rows > 1) $ambiguous = true;
                            elseif ($result) $user = $result->fetch_assoc();
                        }
                        $stmt->close();

                        if ($user && !$ambiguous) {
                            if ($rate_limit_ready && $ip_binary !== false) {
                                $rate_reset = $conn->prepare(
                                    "UPDATE login_rate_limits SET failed_attempts=0, blocked_until=NULL, window_started_at=NOW() WHERE ip_address=?"
                                );
                                if ($rate_reset) {
                                    $rate_reset->bind_param("s", $ip_binary);
                                    $rate_reset->execute();
                                    $rate_reset->close();
                                }
                            }
                            session_regenerate_id(true);
                            $_SESSION['user_id'] = (int)$user['id'];
                            $_SESSION['username'] = $user['username'];
                            if (($_POST['remember_device'] ?? '') === '1') {
                                remember_device_revoke_current($conn);
                                remember_device_issue($conn, (int)$user['id']);
                            } else {
                                remember_device_revoke_current($conn);
                            }
                            header("Location: profile.php");
                            exit;
                        }

                        if ($rate_limit_ready && $ip_binary !== false) {
                            $rate_failure = $conn->prepare(
                                "UPDATE login_rate_limits
                                 SET failed_attempts=IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE),1,LEAST(failed_attempts+1,255)),
                                     blocked_until=IF(
                                         IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE),1,failed_attempts)>=5,
                                         DATE_ADD(NOW(), INTERVAL 15 MINUTE),blocked_until
                                     ),
                                     window_started_at=IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE),NOW(),window_started_at)
                                 WHERE ip_address=?"
                            );
                            if ($rate_failure) {
                                $rate_failure->bind_param("s", $ip_binary);
                                $rate_failure->execute();
                                $rate_failure->close();
                            }
                        }
                        if ($message === '') {
                            $message = $ambiguous
                                ? "برای این مشخصات بیش از یک حساب پیدا شد؛ لطفاً با پشتیبانی تماس بگیرید."
                                : "نام و نام خانوادگی یا شماره همراه درست نیست.";
                        }
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<title>ورود به سامانه</title>

<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Nastaliq+Urdu:wght@400;500&display=swap" rel="stylesheet">

<style>
body {
    font-family: "Vazirmatn", "IRANSans", "Segoe UI", Tahoma, sans-serif;
    background:#eef1f4;
    padding:20px;
    margin:0;
}

.container {
    max-width: 430px;
    margin: 40px auto;
    background: #fff;
    border-radius: 14px;
    border:1px solid #ddd;
    box-shadow: 0 3px 10px rgba(0,0,0,0.08);
    padding: 25px;
}

/* بهبود خوانایی در موبایل؛ اندازه‌های دسکتاپ بدون تغییر می‌مانند */
@media (max-width: 480px) {
    body {
        padding: 12px;
    }

    .container {
        width: auto;
        max-width: 430px;
        margin: 20px auto;
        padding: 22px 18px;
    }

    h2 {
        font-size: 26px;
    }

    label {
        font-size: 16px;
        margin-top: 10px;
    }

    input[type="text"], input[type="password"] {
        padding: 15px 12px;
        font-size: 17px;
        margin-bottom: 16px;
    }

    button {
        padding: 15px 12px;
        font-size: 18px;
    }
}

h2 {
    text-align:center;
    color:#1f5ad1;
    font-size:25px;
    font-weight:700;
    letter-spacing:-0.4px;
    margin-bottom:24px;
}

label {
    color:#344054;
    font-weight:600;
    font-size:14px;
    margin-top:8px;
    display:block;
}

input[type="text"], input[type="password"] {
    width:100%;
    padding:12px;
    margin-top:6px;
    margin-bottom:14px;
    border-radius:8px;
    border:1px solid #bbb;
    box-sizing:border-box;
    font-family:inherit;
    font-size:15px;
}

button {
    width:100%;
    padding:12px;
    background:#1f5ad1;
    color:#fff;
    border:none;
    border-radius:8px;
    font-family:inherit;
    font-size:16px;
    font-weight:600;
    cursor:pointer;
    margin-top:10px;
}

button:hover {
    background:#164ab0;
}

.message {
    color:red;
    text-align:center;
    margin-bottom:12px;
    font-size:14px;
}

a {
    color:#1f5ad1;
    text-decoration:none;
}

a:hover {
    text-decoration:underline;
}
.bismillah {
    font-family: "Noto Nastaliq Urdu", "Noto Naskh Arabic", serif;
    font-size: 27px;
    line-height: 2.2;
    font-weight: 500;
    text-align: center;
    color: #79552c;
    margin: 0 0 18px;
}

@media (max-width: 480px) {
    .bismillah {
        font-size: 23px;
        line-height: 2.1;
    }
}
</style>
</head>

<body>


<div class="container">
    <div class="bismillah" lang="ar" dir="rtl">بِسْمِ اللَّهِ الرَّحْمٰنِ الرَّحِيمِ</div>
    <h2>ورود به سامانه</h2>
    <p style="font-size:13px;line-height:1.9;color:#7a4b16;background:#fff8e6;border:1px solid #f0d58a;border-radius:8px;padding:10px;">
        توجه امنیتی: ورود فقط با نام و شماره همراه انجام می‌شود؛ بنابراین هرکس هر دو مورد را بداند ممکن است به حساب وارد شود. از شماره‌ای استفاده کنید که در اختیار دیگران نیست.
    </p>

    <?php if($message): ?>
        <div class="message"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <form method="post" action="">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['login_csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
        <label>نام و نام خانوادگی:</label>
        <input type="text" name="username" maxlength="100" autocomplete="name" placeholder="نام و نام خانوادگی" required>

        <label>شماره همراه:</label>
        <input type="text" name="phone" maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0912xxxxxxx" required>

        <label style="display:flex;align-items:center;gap:8px;margin:14px 0;">
            <input type="checkbox" name="remember_device" value="1" style="width:auto;">
            مرا در این دستگاه به خاطر بسپار (تا ۳۰ روز)
        </label>

        <button type="submit">ورود</button>
    </form>

    <p style="text-align:center;margin-top:15px;">
        حساب ندارید؟
        <a href="register.php">ثبت‌نام</a>
    </p>
</div>

</body>
</html>