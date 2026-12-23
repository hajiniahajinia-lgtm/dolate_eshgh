<?php
// Brand rollout verified: visible project name is «نه به من».
// register.php
session_start();
include "db.php";

http_response_code(410);
exit('ثبت‌نام عمومی در حال حاضر غیرفعال است. برای طرح موضوع یا ایده، از صفحهٔ جامعه‌ها استفاده کنید.');

 
// Convert Persian and Arabic-Indic digits for validation only.
// Submitted values remain unchanged to avoid altering existing login identifiers.
function digits_for_validation(string $value): string {
    return strtr($value, [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
        '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
        '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ]);
}

function is_valid_iranian_mobile(string $value): bool {
    return preg_match('/^09[0-9]{9}$/', digits_for_validation($value)) === 1;
}

function is_valid_iranian_national_id(string $value): bool {
    // موقتاً فقط تعداد رقم‌ها بررسی می‌شود؛ صحت الگوریتمی کد ملی اعمال نمی‌شود.
    $code = digits_for_validation(trim($value));
    return preg_match('/^[0-9]{10}$/', $code) === 1;
}

// CSRF protection for the public registration form.
if (empty($_SESSION['register_csrf_token'])) {
    $_SESSION['register_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted_token) || !hash_equals($_SESSION['register_csrf_token'], $submitted_token)) {
        http_response_code(403);
        die("درخواست نامعتبر است. لطفاً صفحه را تازه‌سازی و دوباره تلاش کنید.");
    }
    $username_input = $_POST['username'] ?? '';
    $phone_input = $_POST['phone'] ?? '';
    $national_id_input = $_POST['national_id'] ?? '';
    $password = $_POST['password'] ?? '';

    if (!is_string($username_input) || !is_string($phone_input) ||
        !is_string($national_id_input) || !is_string($password)) {
        http_response_code(400);
        die("اطلاعات ارسالی معتبر نیست.");
    }

    $username = trim($username_input);
    $phone = trim($phone_input);
    $national_id = trim($national_id_input);

    if ($username === '' || $phone === '' || $national_id === '' || $password === '') {
        die("لطفاً همه فیلدها را پر کنید.");
    }

    if (!is_valid_iranian_mobile($phone)) {
        http_response_code(400);
        die("شماره همراه باید با 09 شروع شود و ۱۱ رقم داشته باشد.");
    }

    if (!is_valid_iranian_national_id($national_id)) {
        http_response_code(400);
        die("شماره ملی معتبر نیست. لطفاً شماره ۱۰ رقمی را بررسی کنید.");
    }

    // بررسی تکراری بودن شماره یا ملی
    $check_stmt = $conn->prepare("SELECT id, phone, national_id FROM users WHERE phone = ? OR national_id = ? LIMIT 1");
    if (!$check_stmt) {
        error_log("register.php: failed to prepare duplicate-user query: " . $conn->error);
        http_response_code(500);
        die("در حال حاضر امکان ثبت‌نام وجود ندارد. لطفاً بعداً دوباره تلاش کنید.");
    }
    $check_stmt->bind_param("ss", $phone, $national_id);
    $check_stmt->execute();
    $result = $check_stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $existing_user = $result->fetch_assoc();
        if ($existing_user['phone'] === $phone) {
            die("این شماره همراه قبلاً ثبت شده است.");
        }
        if ($existing_user['national_id'] === $national_id) {
            die("این شماره ملی قبلاً ثبت شده است.");
        }
    }

    // هش کردن رمز عبور
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);

    // درج کاربر جدید
    $insert_stmt = $conn->prepare("INSERT INTO users (username, phone, national_id, password) VALUES (?, ?, ?, ?)");
    if (!$insert_stmt) {
        error_log("register.php: failed to prepare user insert: " . $conn->error);
        http_response_code(500);
        die("در حال حاضر امکان ثبت‌نام وجود ندارد. لطفاً بعداً دوباره تلاش کنید.");
    }
    $insert_stmt->bind_param("ssss", $username, $phone, $national_id, $hashed_password);

    // Handle both mysqli strict-mode exceptions and ordinary execute() failures.
    $inserted = false;
    $insert_error_code = 0;
    $insert_error_message = '';

    try {
        $inserted = $insert_stmt->execute();
        if (!$inserted) {
            $insert_error_code = (int)$insert_stmt->errno;
            $insert_error_message = $insert_stmt->error;
        }
    } catch (mysqli_sql_exception $e) {
        $insert_error_code = (int)$e->getCode();
        $insert_error_message = $e->getMessage();
    }

    if ($inserted) {
        // عضویت خودکار کاربر تازه‌ثبت‌نام‌شده در جامعهٔ مرکزی.
        $new_user_id = (int)$insert_stmt->insert_id;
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
                        } else {
                            error_log("register.php: automatic central-community membership failed: " . $central_insert->error);
                        }
                        $central_insert->close();
                    }
                } else {
                    error_log("register.php: central community was not found.");
                }
            }
            $central_lookup->close();
        } else {
            error_log("register.php: failed to prepare central-community lookup: " . $conn->error);
        }

        // بعد از ثبت، هدایت به صفحه ورود
        header("Location: login.php");
        exit;
    }

    if ($insert_error_code === 1062) {
        // A unique index is the final protection against simultaneous duplicate registrations.
        // Identify which submitted field already exists so the user gets a useful message.
        $duplicate_stmt = $conn->prepare(
            "SELECT phone, national_id FROM users WHERE phone = ? OR national_id = ? LIMIT 1"
        );

        if ($duplicate_stmt) {
            $duplicate_stmt->bind_param("ss", $phone, $national_id);
            try {
                if ($duplicate_stmt->execute()) {
                    $duplicate_result = $duplicate_stmt->get_result();
                    if ($duplicate_result && $duplicate_user = $duplicate_result->fetch_assoc()) {
                        if ($duplicate_user['phone'] === $phone) {
                            http_response_code(409);
                            die("این شماره همراه قبلاً ثبت شده است.");
                        }
                        if ($duplicate_user['national_id'] === $national_id) {
                            http_response_code(409);
                            die("این شماره ملی قبلاً ثبت شده است.");
                        }
                    }
                }
            } catch (mysqli_sql_exception $e) {
                error_log("register.php: duplicate lookup failed: " . $e->getMessage());
            }
        }

        error_log("register.php: unique constraint rejected a duplicate user registration.");
        http_response_code(409);
        die("این شماره همراه یا شماره ملی قبلاً ثبت شده است.");
    }

    error_log("register.php: failed to insert user (code " . $insert_error_code . "): " . $insert_error_message);
    http_response_code(500);
    die("ثبت‌نام انجام نشد. لطفاً بعداً دوباره تلاش کنید.");

} else {
    // نمایش فرم — قبل از خروج از بلوک PHP تکه‌ی HTML را چاپ می‌کنیم
    // گرفتن آمار ساده سایت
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
            برای آزمایش و بررسی امکانات سایت، می‌توانید با اطلاعات غیرواقعی ثبت‌نام کنید و لازم نیست اطلاعات شخصی واقعی خود را وارد کنید.
            فقط توجه داشته باشید شماره همراه آزمایشی باید با 09 شروع شود و ۱۱ رقم داشته باشد و شماره ملی آزمایشی نیز باید ۱۰ رقم باشد. همچنین هر شماره همراه و شماره ملی فقط یک‌بار قابل ثبت است.
            برای حفظ امنیت، از رمز عبوری استفاده کنید که در حساب‌های دیگر خود به کار نمی‌برید.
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
            <input type="text" id="username" name="username" placeholder="مثال: علی رضایی" required>

            <label for="phone">شماره همراه</label>
            <input type="text" id="phone" name="phone" placeholder="مثال: 09121234567" inputmode="tel" required>

            <label for="national_id">شماره ملی</label>
            <input type="text" id="national_id" name="national_id" placeholder="مثال: 1378205308" required>

            <label for="password">رمز عبور</label>
            <input type="password" id="password" name="password" placeholder="رمز عبور" required>

            <button type="submit">ثبت نام</button>
        </form>
    </div>
    </body>
    </html>

    <?php
    // پایان شاخه else و پایان کل فایل
}
?>