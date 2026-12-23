<?php
session_start();
require_once __DIR__ . "/db.php";

if (!empty($_SESSION['user_id'])) {
    header("Location: profile.php");
    exit;
}

function register_digits(string $value): string {
    return strtr($value, [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5',
        '۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
        '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ]);
}

if (empty($_SESSION['register_csrf_token'])) {
    $_SESSION['register_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !hash_equals($_SESSION['register_csrf_token'], $csrf)) {
        http_response_code(403);
        exit("درخواست نامعتبر است. صفحه را تازه‌سازی و دوباره تلاش کنید.");
    }

    $username_input = $_POST['username'] ?? '';
    $phone_input = $_POST['phone'] ?? '';
    if (!is_string($username_input) || !is_string($phone_input)) {
        http_response_code(400);
        exit("اطلاعات ارسالی معتبر نیست.");
    }

    $username = trim($username_input);
    $phone = preg_replace('/[\s\-()]/u', '', register_digits(trim($phone_input)));
    $username_length = function_exists('mb_strlen') ? mb_strlen($username, 'UTF-8') : strlen($username);

    if ($username_length < 2 || $username_length > 100) {
        http_response_code(400);
        exit("نام و نام خانوادگی باید بین ۲ تا ۱۰۰ نویسه باشد.");
    }
    if (!preg_match('/^09[0-9]{9}$/', $phone)) {
        http_response_code(400);
        exit("شماره همراه باید با 09 شروع شود و ۱۱ رقم داشته باشد.");
    }

    // شماره همراه برای هر حساب جدید یکتا در نظر گرفته می‌شود؛ نام‌های یکسان مجازند.
    $check = $conn->prepare("SELECT id FROM users WHERE phone=? LIMIT 1");
    if (!$check) {
        error_log("register.php: phone check prepare failed: " . $conn->error);
        http_response_code(500);
        exit("در حال حاضر امکان ثبت‌نام وجود ندارد. لطفاً بعداً تلاش کنید.");
    }
    $check->bind_param("s", $phone);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    $check->close();
    if ($existing) {
        http_response_code(409);
        exit("این شماره همراه قبلاً برای یک حساب ثبت شده است. برای ورود از صفحه ورود استفاده کنید.");
    }

    // national_id و password پس از اجرای migration جدید NULL خواهند بود.
    $insert = $conn->prepare(
        "INSERT INTO users (username, phone, national_id, password) VALUES (?, ?, NULL, NULL)"
    );
    if (!$insert) {
        error_log("register.php: user insert prepare failed: " . $conn->error);
        http_response_code(500);
        exit("ساخت حساب انجام نشد. ابتدا باید تغییر ساختار پایگاه داده اعمال شود.");
    }
    $insert->bind_param("ss", $username, $phone);
    try {
        $created = $insert->execute();
    } catch (Throwable $e) {
        $created = false;
        error_log("register.php: user insert failed: " . $e->getMessage());
    }
    if (!$created) {
        $duplicate = ((int)$insert->errno === 1062);
        $insert->close();
        if ($duplicate) {
            http_response_code(409);
            exit("این شماره همراه قبلاً ثبت شده است.");
        }
        http_response_code(500);
        exit("ثبت‌نام انجام نشد. لطفاً بعداً دوباره تلاش کنید.");
    }

    $new_user_id = (int)$insert->insert_id;
    $insert->close();

    // حفظ عضویت خودکار در جامعه مرکزی موجود.
    $central_name = 'دولت عشق';
    $central_lookup = $conn->prepare("SELECT id FROM communities WHERE name=? ORDER BY id ASC LIMIT 1");
    if ($central_lookup) {
        $central_lookup->bind_param("s", $central_name);
        if ($central_lookup->execute()) {
            $central_row = $central_lookup->get_result()->fetch_assoc();
            $central_id = (int)($central_row['id'] ?? 0);
            if ($central_id > 0) {
                $central_insert = $conn->prepare(
                    "INSERT INTO community_members (community_id, user_id)
                     SELECT ?, ? WHERE NOT EXISTS (
                         SELECT 1 FROM community_members WHERE community_id=? AND user_id=?
                     )"
                );
                if ($central_insert) {
                    $central_insert->bind_param("iiii", $central_id, $new_user_id, $central_id, $new_user_id);
                    if ($central_insert->execute() && $central_insert->affected_rows > 0) {
                        $count_update = $conn->prepare("UPDATE communities SET members_count=members_count+1 WHERE id=?");
                        if ($count_update) {
                            $count_update->bind_param("i", $central_id);
                            $count_update->execute();
                            $count_update->close();
                        }
                    }
                    $central_insert->close();
                }
            }
        }
        $central_lookup->close();
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = $new_user_id;
    $_SESSION['username'] = $username;
    header("Location: profile.php");
    exit;
}

$communities_count = 0;
$users_count = 0;
$topics_count = 0;
$r = $conn->query("SELECT COUNT(*) AS total FROM communities");
if ($r) { $communities_count = (int)($r->fetch_assoc()['total'] ?? 0); }
$r = $conn->query("SELECT COUNT(*) AS total FROM users");
if ($r) { $users_count = (int)($r->fetch_assoc()['total'] ?? 0); }
$r = $conn->query("SELECT COUNT(*) AS total FROM topics");
if ($r) { $topics_count = (int)($r->fetch_assoc()['total'] ?? 0); }
?>
<!DOCTYPE html>
    <html lang="fa" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>ثبت نام — نه به من</title>
        <style>
            /* ساده و ریسپانسیو برای موبایل */
            :root { --accent: #2065d1; --muted: #bbb; --card: #fff; }
            body {
                font-family: Tahoma, sans-serif;
                background: #f2f5f8;
                margin: 0;
                padding: 14px;
                -webkit-text-size-adjust: 100%;
            }
            h2 { text-align:center; color: var(--accent); margin: 18px 0; }
            .wrap { max-width: 480px; margin: 0 auto; }
            .intro-box, .stats-box, form {
                background: var(--card);
                border-radius: 12px;
                box-shadow: 0 1px 6px rgba(0,0,0,0.04);
                padding: 14px;
                border: 1px solid #e0e6ee;
                margin-bottom: 14px;
            }
            .intro-box { border-color: #cfe7ff; background:#eaf4ff; }
            .stats-box { border-color: #ffe9a8; background:#fff8e1; }
            label { display:block; margin:6px 0 4px; font-size:14px; color:#333; }
            input[type="text"], input[type="password"] {
                width:100%; padding:12px; border-radius:8px; border:1px solid var(--muted);
                box-sizing:border-box; font-size:15px;
            }
            button {
                width:100%; padding:12px; margin-top:10px; border:none; border-radius:8px;
                background:var(--accent); color:#fff; font-size:16px; cursor:pointer;
            }
            button:active { transform: translateY(1px); }
            ul { padding-left: 20px; margin: 8px 0; }
            @media (max-width:420px){
                body { padding: 10px; }
                .wrap { padding: 0 6px; }
            }
        </style>
    </head>
    <body>
    <div class="wrap">
        <h2>ثبت نام</h2>

        <div class="intro-box" style="border-color:#f0d58a;background:#fff8e6;font-size:13px;line-height:1.8;margin-bottom:14px">
            <strong>توجه: سامانه در مرحله آزمایشی است.</strong>
            برای ایجاد حساب، نام و نام خانوادگی و شماره همراه خود را وارد کنید. شماره ملی و رمز عبور لازم نیست.
            پس از ثبت‌نام، مستقیماً وارد صفحه پروفایل می‌شوید. برای ورودهای بعدی از همین نام و شماره همراه استفاده کنید. توجه امنیتی: مالکیت شماره تلفن با پیامک تأیید نمی‌شود؛ بنابراین ممکن است فردی با نام و شماره تلفن شخص دیگری حساب بسازد یا هرکس هر دو مورد را بداند وارد آن حساب شود.
        </div>

        <div class="intro-box">
            <h3 style="margin:0 0 8px 0">🌸 سامانه <strong>نه به من</strong></h3>
            <p style="margin:0 0 8px 0; font-size:14px; line-height:1.5">
                پلتفرمی برای ثبت و اولویت‌بندی ایده‌ها. کاربران می‌توانند ایده ثبت کنند، رأی دهند و موضوعات مهم را دنبال کنند.
            </p>
            <ul>
                <li>ثبت ایده و مشارکت در بحث</li>
                <li>رأی‌دادن و تعیین اولویت</li>
                <li>گزارش آماری و شفافیت تصمیم‌گیری</li>
            </ul>
        </div>

        <div class="stats-box" style="font-size:14px;">
            <p style="margin:6px 0">🏘️ جوامع: <strong><?= htmlspecialchars($communities_count) ?></strong></p>
            <p style="margin:6px 0">👥 اعضا: <strong><?= htmlspecialchars($users_count) ?></strong></p>
            <p style="margin:6px 0">📘 موضوعات: <strong><?= htmlspecialchars($topics_count) ?></strong></p>
        </div>

        <form method="post" action="">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['register_csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <label for="username">نام و نام خانوادگی</label>
            <input type="text" id="username" name="username" maxlength="100" autocomplete="name" placeholder="مثال: علی رضایی" required>

            <label for="phone">شماره همراه</label>
            <input type="text" id="phone" name="phone" maxlength="20" placeholder="مثال: 09121234567" inputmode="tel" autocomplete="tel" required>

            <button type="submit">ثبت‌نام و ورود به پروفایل</button>
        </form>
    </div>
    </body>
    </html>