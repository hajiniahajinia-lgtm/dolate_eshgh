<?php
// Secure, revocable "remember this device" support for نه به من.
// Account-switch release marker: deployed alongside login.php and switch_account.php.
function remember_device_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function remember_device_cookie_options(int $expires): array {
    return [
        'expires' => $expires,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function remember_device_clear_cookie(): void {
    setcookie('nabeman_remember', '', remember_device_cookie_options(time() - 3600));
    unset($_COOKIE['nabeman_remember']);
}

function remember_device_token_hash(string $token): string {
    return hash('sha256', $token, true);
}

function remember_device_try_login(mysqli $conn): bool {
    if (isset($_SESSION['user_id']) || !isset($_COOKIE['nabeman_remember'])) {
        return false;
    }

    $token = $_COOKIE['nabeman_remember'];
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
        remember_device_clear_cookie();
        return false;
    }

    $old_hash = remember_device_token_hash($token);
    // Join users before rotating the token: deleted/orphaned accounts must never
    // receive a session, and username is obtained from the same validated lookup.
    $lookup = $conn->prepare(
        "SELECT rd.id, rd.user_id, u.username
         FROM remembered_devices AS rd
         INNER JOIN users AS u ON u.id = rd.user_id
         WHERE rd.token_hash=? AND rd.expires_at>NOW()
         LIMIT 1"
    );
    if (!$lookup) {
        error_log('remember_device: token lookup prepare failed: ' . $conn->error);
        return false;
    }
    $lookup->bind_param('s', $old_hash);
    if (!$lookup->execute()) {
        error_log('remember_device: token lookup failed: ' . $lookup->error);
        $lookup->close();
        return false;
    }
    $row = $lookup->get_result()->fetch_assoc();
    $lookup->close();

    if (!$row) {
        remember_device_clear_cookie();
        return false;
    }

    // Rotate the bearer token on every successful use to reduce replay risk.
    $new_token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $new_hash = remember_device_token_hash($new_token);
    $update = $conn->prepare(
        "UPDATE remembered_devices SET token_hash=?, expires_at=DATE_ADD(NOW(), INTERVAL 30 DAY), last_used_at=NOW()
         WHERE id=? AND token_hash=? AND expires_at>NOW()"
    );
    if (!$update) {
        error_log('remember_device: token rotation prepare failed: ' . $conn->error);
        return false;
    }
    $device_id = (int)$row['id'];
    $update->bind_param('sis', $new_hash, $device_id, $old_hash);
    $updated = $update->execute() && $update->affected_rows === 1;
    $update->close();
    if (!$updated) {
        remember_device_clear_cookie();
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$row['user_id'];
    $_SESSION['username'] = (string)$row['username'];
    setcookie('nabeman_remember', $new_token, remember_device_cookie_options(time() + 30 * 86400));
    $_COOKIE['nabeman_remember'] = $new_token;
    return true;
}

function remember_device_issue(mysqli $conn, int $user_id): bool {
    // Persistent credentials must never be issued over an unencrypted connection.
    if (!remember_device_is_https()) {
        error_log('remember_device: refusing to issue a persistent token without HTTPS.');
        return false;
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $token_hash = remember_device_token_hash($token);
    $stmt = $conn->prepare(
        "INSERT INTO remembered_devices (user_id, token_hash, expires_at, last_used_at)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY), NOW())"
    );
    if (!$stmt) {
        error_log('remember_device: token insert prepare failed: ' . $conn->error);
        return false;
    }
    $stmt->bind_param('is', $user_id, $token_hash);
    $ok = $stmt->execute();
    if (!$ok) error_log('remember_device: token insert failed: ' . $stmt->error);
    $stmt->close();
    if ($ok) {
        setcookie('nabeman_remember', $token, remember_device_cookie_options(time() + 30 * 86400));
        $_COOKIE['nabeman_remember'] = $token;
    }
    return $ok;
}

function remember_device_revoke_current(mysqli $conn): void {
    $token = $_COOKIE['nabeman_remember'] ?? '';
    if (is_string($token) && preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
        $hash = remember_device_token_hash($token);
        $stmt = $conn->prepare("DELETE FROM remembered_devices WHERE token_hash=?");
        if ($stmt) {
            $stmt->bind_param('s', $hash);
            $stmt->execute();
            $stmt->close();
        }
    }
    remember_device_clear_cookie();
}
