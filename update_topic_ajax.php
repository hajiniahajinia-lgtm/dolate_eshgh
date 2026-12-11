<?php
/**
 * Legacy endpoint retained to return a controlled response instead of a PHP parse error.
 *
 * The former implementation was truncated and used the obsolete day_vote column.
 * Current urgency submissions must use update_urgency.php, which validates membership,
 * CSRF, and the current urgency_units schema.
 */
session_start();
header('Content-Type: application/json; charset=utf-8');
http_response_code(410);

echo json_encode([
    'success' => false,
    'message' => 'این مسیر قدیمی غیرفعال است. برای ثبت فوریت از فرم به‌روزرسانی فوریت در صفحه جامعه استفاده کنید.'
], JSON_UNESCAPED_UNICODE);
exit;
