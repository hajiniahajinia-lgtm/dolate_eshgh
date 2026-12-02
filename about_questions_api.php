<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
ini_set('display_errors', '0');
error_reporting(E_ALL);

function about_questions_json(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function about_questions_founder(mysqli $conn): bool {
    if (empty($_SESSION['user_id']) || !is_numeric($_SESSION['user_id']) ||
        ($_SESSION['username'] ?? null) !== 'یوسف حاجی نیا') {
        return false;
    }

    $userId = (int)$_SESSION['user_id'];
    // Fail closed if the founder display-name is not unique in the live users table.
    $stmt = $conn->prepare('SELECT COUNT(*) AS total_matches, SUM(id = ?) AS session_match FROM users WHERE username = ?');
    if (!$stmt) return false;
    $founderName = 'یوسف حاجی نیا';
    $stmt->bind_param('is', $userId, $founderName);
    $ok = $stmt->execute();
    $result = $ok ? $stmt->get_result() : false;
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    $isFounder = (int)($row['total_matches'] ?? 0) === 1 && (int)($row['session_match'] ?? 0) === 1;
    $stmt->close();
    return $isFounder;
}

function about_questions_csrf(): string {
    if (empty($_SESSION['about_questions_csrf']) || !is_string($_SESSION['about_questions_csrf'])) {
        $_SESSION['about_questions_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['about_questions_csrf'];
}

try {
    require __DIR__ . '/db.php';
    if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) {
        about_questions_json(503, ['success' => false, 'message' => 'ارتباط با پایگاه داده برقرار نشد.']);
    }

    $isFounder = about_questions_founder($conn);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $csrf = about_questions_csrf();
        if ($isFounder) {
            $result = $conn->query(
                "SELECT id, display_name, question_text, status, answer_text, answer_published, created_at, updated_at
                 FROM about_questions ORDER BY FIELD(status, 'pending', 'approved', 'rejected'), created_at DESC LIMIT 150"
            );
        } else {
            $result = $conn->query(
                "SELECT id, display_name, question_text, status,
                        CASE WHEN answer_published = 1 THEN answer_text ELSE NULL END AS answer_text,
                        answer_published, created_at
                 FROM about_questions WHERE status = 'approved'
                 ORDER BY created_at DESC LIMIT 100"
            );
        }
        if (!$result) {
            about_questions_json(503, ['success' => false, 'message' => 'جدول پرسش‌ها هنوز نصب نشده یا در دسترس نیست.']);
        }
        $items = [];
        while ($row = $result->fetch_assoc()) {
            $items[] = [
                'id' => (int)$row['id'],
                'display_name' => (string)$row['display_name'],
                'question_text' => (string)$row['question_text'],
                'status' => (string)$row['status'],
                'answer_text' => $row['answer_text'] === null ? null : (string)$row['answer_text'],
                'answer_published' => (bool)$row['answer_published'],
                'created_at' => (string)$row['created_at']
            ];
        }
        $result->free();
        about_questions_json(200, ['success' => true, 'is_founder' => $isFounder, 'csrf_token' => $csrf, 'questions' => $items]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        about_questions_json(405, ['success' => false, 'message' => 'روش درخواست پشتیبانی نمی‌شود.']);
    }

    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        about_questions_json(400, ['success' => false, 'message' => 'درخواست قابل خواندن نیست.']);
    }

    $submittedToken = $payload['csrf_token'] ?? '';
    $sessionToken = $_SESSION['about_questions_csrf'] ?? '';
    if (!is_string($submittedToken) || !is_string($sessionToken) ||
        $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        about_questions_json(403, ['success' => false, 'message' => 'نشست شما معتبر نیست؛ صفحه را تازه‌سازی کنید.']);
    }

    $action = (string)($payload['action'] ?? '');
    if ($action === 'submit_question') {
        // Honeypot field for basic automated-spam filtering.
        if (trim((string)($payload['website'] ?? '')) !== '') {
            about_questions_json(200, ['success' => true, 'message' => 'پرسش شما برای بررسی ثبت شد.']);
        }
        $now = time();
        $lastSubmission = (int)($_SESSION['about_questions_last_submission'] ?? 0);
        $dailyCount = (int)($_SESSION['about_questions_daily_count'] ?? 0);
        $dailyDate = (string)($_SESSION['about_questions_daily_date'] ?? '');
        $today = date('Y-m-d');
        if ($dailyDate !== $today) {
            $dailyCount = 0;
            $_SESSION['about_questions_daily_date'] = $today;
        }
        if ($now - $lastSubmission < 30 || $dailyCount >= 8) {
            about_questions_json(429, ['success' => false, 'message' => 'برای جلوگیری از ارسال پیاپی، کمی بعد دوباره تلاش کنید.']);
        }

        $question = trim((string)($payload['question_text'] ?? ''));
        $displayName = trim((string)($payload['display_name'] ?? ''));
        $questionLength = function_exists('mb_strlen') ? mb_strlen($question, 'UTF-8') : strlen($question);
        $nameLength = function_exists('mb_strlen') ? mb_strlen($displayName, 'UTF-8') : strlen($displayName);
        if ($questionLength < 10 || $questionLength > 3000) {
            about_questions_json(422, ['success' => false, 'message' => 'متن پرسش باید بین ۱۰ تا ۳۰۰۰ نویسه باشد.']);
        }
        if ($nameLength > 80) {
            about_questions_json(422, ['success' => false, 'message' => 'نام نمایشی حداکثر ۸۰ نویسه است.']);
        }
        if ($displayName === '') $displayName = 'بازدیدکننده';
        $stmt = $conn->prepare("INSERT INTO about_questions (display_name, question_text, status) VALUES (?, ?, 'pending')");
        if (!$stmt) about_questions_json(503, ['success' => false, 'message' => 'ثبت پرسش در حال حاضر ممکن نیست.']);
        $stmt->bind_param('ss', $displayName, $question);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) about_questions_json(503, ['success' => false, 'message' => 'ثبت پرسش انجام نشد؛ دوباره تلاش کنید.']);
        $_SESSION['about_questions_last_submission'] = $now;
        $_SESSION['about_questions_daily_count'] = $dailyCount + 1;
        about_questions_json(201, ['success' => true, 'message' => 'پرسش شما ثبت شد و پس از بررسی بنیان‌گذار منتشر خواهد شد.']);
    }

    if (!$isFounder) {
        about_questions_json(403, ['success' => false, 'message' => 'این عملیات فقط برای بنیان‌گذار مجاز است.']);
    }

    $questionId = filter_var($payload['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$questionId || $questionId < 1) {
        about_questions_json(422, ['success' => false, 'message' => 'شناسه پرسش معتبر نیست.']);
    }

    if ($action === 'approve' || $action === 'reject') {
        $newStatus = $action === 'approve' ? 'approved' : 'rejected';
        $stmt = $conn->prepare('UPDATE about_questions SET status = ?, answer_published = IF(? = \'rejected\', 0, answer_published), updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        if (!$stmt) about_questions_json(503, ['success' => false, 'message' => 'ذخیره تغییرات ممکن نیست.']);
        $stmt->bind_param('ssi', $newStatus, $newStatus, $questionId);
        $ok = $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        if (!$ok) about_questions_json(503, ['success' => false, 'message' => 'ذخیره تغییرات انجام نشد.']);
        about_questions_json(200, ['success' => true, 'message' => $affected ? 'وضعیت پرسش به‌روزرسانی شد.' : 'تغییری لازم نبود.']);
    }

    if ($action === 'save_answer') {
        $answer = trim((string)($payload['answer_text'] ?? ''));
        $publish = !empty($payload['publish']) ? 1 : 0;
        $answerLength = function_exists('mb_strlen') ? mb_strlen($answer, 'UTF-8') : strlen($answer);
        if ($answer === '' || $answerLength > 6000) {
            about_questions_json(422, ['success' => false, 'message' => 'پاسخ باید بین ۱ تا ۶۰۰۰ نویسه باشد.']);
        }
        $stmt = $conn->prepare(
            "UPDATE about_questions
             SET answer_text = ?, answer_published = ?, answered_at = IF(? = 1, CURRENT_TIMESTAMP, NULL),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status = 'approved'"
        );
        if (!$stmt) about_questions_json(503, ['success' => false, 'message' => 'ذخیره پاسخ ممکن نیست.']);
        $stmt->bind_param('siii', $answer, $publish, $publish, $questionId);
        $ok = $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        if (!$ok) about_questions_json(503, ['success' => false, 'message' => 'ذخیره پاسخ انجام نشد.']);
        if ($affected === 0) {
            $check = $conn->prepare("SELECT id FROM about_questions WHERE id = ? AND status = 'approved' LIMIT 1");
            $check->bind_param('i', $questionId);
            $check->execute();
            $exists = $check->get_result()->num_rows === 1;
            $check->close();
            if (!$exists) about_questions_json(409, ['success' => false, 'message' => 'ابتدا باید پرسش را تأیید کنید.']);
        }
        about_questions_json(200, ['success' => true, 'message' => $publish ? 'پاسخ منتشر شد.' : 'پاسخ به‌صورت پیش‌نویس ذخیره شد.']);
    }

    about_questions_json(400, ['success' => false, 'message' => 'عملیات ناشناخته است.']);
} catch (Throwable $e) {
    error_log('[about questions] ' . $e->getMessage());
    about_questions_json(500, ['success' => false, 'message' => 'خطای داخلی رخ داد. لطفاً بعداً تلاش کنید.']);
}
