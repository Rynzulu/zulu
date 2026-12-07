<?php
/**
 * Authentication & Role-Based Access Control (RBAC) API
 * Endpoints:
 *   POST /api/auth.php?action=login
 *   POST /api/auth.php?action=logout
 *   POST /api/auth.php?action=change_password
 *   GET  /api/auth.php?action=me
 */

require_once __DIR__ . '/../config/AuthHelper.php';
require_once __DIR__ . '/../config/Database.php';

sendApiHeaders('GET, POST, OPTIONS');
startSecureSession();

$action = $_GET['action'] ?? '';

if ($action === 'logout') {
    $_SESSION = [];
    clearPhpAuthCookie();
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        @setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    @session_destroy();
    echo json_encode(['success' => true, 'message' => 'Logged out successfully.']);
    exit;
}

$database = new Database();
try {
    $db = $database->connect(false);
} catch (DatabaseConnectionException $e) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'database_error' => true,
        'connected' => false,
        'message' => $e->getMessage(),
        'hint' => $e->getHint(),
        'database_name' => $e->getDbName(),
    ]);
    exit;
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'database_error' => true,
        'connected' => false,
        'message' => 'Database connection failed. Please verify backend-php/config/Database.php.',
    ]);
    exit;
}

function isMysqlStoreInitialized(PDO $db): bool {
    try {
        $snapStmt = $db->query("SELECT id FROM school_state_snapshots WHERE id = 1 LIMIT 1");
        if ($snapStmt && $snapStmt->fetch()) {
            return true;
        }
    } catch (Exception $e) {
        // Snapshot table may not exist yet
    }
    try {
        $stuStmt = $db->query("SELECT COUNT(*) AS cnt FROM students");
        $row = $stuStmt ? $stuStmt->fetch() : null;
        if ($row && (int)($row['cnt'] ?? 0) > 0) {
            return true;
        }
    } catch (Exception $e) {
        // Ignore
    }
    return false;
}

function appendPhpLoginAudit(PDO $db, array $entry): void {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS school_state_snapshots (
            id TINYINT UNSIGNED PRIMARY KEY,
            state_json LONGTEXT NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $stmt = $db->query("SELECT state_json FROM school_state_snapshots WHERE id = 1 LIMIT 1");
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        $snapData = [];
        if ($row && !empty($row['state_json'])) {
            $decoded = json_decode($row['state_json'], true);
            if (is_array($decoded)) $snapData = $decoded;
        }
        $logs = is_array($snapData['login_audit_logs'] ?? null) ? $snapData['login_audit_logs'] : [];
        array_unshift($logs, array_merge([
            'log_id' => 'lgn_' . time() . '_' . bin2hex(random_bytes(3)),
            'portal' => 'php',
            'ip_address' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            'user_agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Browser'), 0, 140),
            'timestamp' => gmdate('c'),
        ], $entry));
        $snapData['login_audit_logs'] = array_slice($logs, 0, 500);
        $updatedAt = date('Y-m-d H:i:s');
        $up = $db->prepare("INSERT INTO school_state_snapshots (id, state_json, updated_at)
                            VALUES (1, :json, :upd)
                            ON DUPLICATE KEY UPDATE state_json = VALUES(state_json), updated_at = VALUES(updated_at)");
        $up->execute([
            ':json' => json_encode($snapData, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ':upd' => $updatedAt,
        ]);
    } catch (Throwable $e) {
        // Ignore audit write failure so login never breaks
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    $input = json_decode(file_get_contents('php://input'), true);
    $username = trim($input['username'] ?? '');
    $password = trim($input['password'] ?? '');

    if (empty($username) || empty($password)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Username and password are required.']);
        exit;
    }

    try {
        try {
            $stmt = $db->prepare('SELECT id, username, password_hash, role, email, campus_id, privileges FROM users WHERE LOWER(username) = LOWER(:username) OR LOWER(email) = LOWER(:email) LIMIT 1');
            $stmt->execute([':username' => $username, ':email' => $username]);
            $user = $stmt->fetch();
        } catch (PDOException $colErr) {
            if (strpos($colErr->getMessage(), '42S22') !== false || stripos($colErr->getMessage(), 'unknown column') !== false) {
                $stmt = $db->prepare('SELECT id, username, password_hash, role, email FROM users WHERE LOWER(username) = LOWER(:username) OR LOWER(email) = LOWER(:email) LIMIT 1');
                $stmt->execute([':username' => $username, ':email' => $username]);
                $user = $stmt->fetch();
            } else {
                throw $colErr;
            }
        }

        if (!$user) {
            try {
                $admStmt = $db->prepare("SELECT u.id, u.username, u.password_hash, u.role, u.email, u.campus_id, u.privileges FROM users u INNER JOIN students s ON s.user_id = u.id WHERE LOWER(s.admission_no) = LOWER(:adm) AND u.role = 'student' LIMIT 1");
                $admStmt->execute([':adm' => $username]);
                $user = $admStmt->fetch();
            } catch (PDOException $admErr) {
                if (strpos($admErr->getMessage(), '42S22') !== false || stripos($admErr->getMessage(), 'unknown column') !== false) {
                    $admStmt = $db->prepare("SELECT u.id, u.username, u.password_hash, u.role, u.email FROM users u INNER JOIN students s ON s.user_id = u.id WHERE LOWER(s.admission_no) = LOWER(:adm) AND u.role = 'student' LIMIT 1");
                    $admStmt->execute([':adm' => $username]);
                    $user = $admStmt->fetch();
                } else {
                    throw $admErr;
                }
            }
        }
    } catch (PDOException $e) {
        error_log('RYN Login Query Error: ' . $e->getMessage());
        $msgLower = strtolower($e->getMessage());
        if (strpos($msgLower, '42s02') !== false || strpos($msgLower, 'doesn\'t exist') !== false || strpos($msgLower, 'base table') !== false) {
            http_response_code(503);
            echo json_encode([
                'success' => false,
                'database_error' => true,
                'message' => 'Connected to MySQL database "' . $database->getDatabaseName() . '", but required tables are missing. Please import schema.sql in phpMyAdmin first.'
            ]);
            exit;
        }
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'database_error' => true,
            'message' => 'Database query error during login (' . $e->getCode() . '). Please verify schema.sql was imported cleanly.'
        ]);
        exit;
    }

    if ($user && password_verify($password, $user['password_hash'])) {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }

        $storedHash = (string)($user['password_hash'] ?? '');
        unset($user['password_hash']);

        $privs = [];
        if (!empty($user['privileges']) && is_string($user['privileges'])) {
            $decoded = json_decode($user['privileges'], true);
            $privs = is_array($decoded) ? $decoded : [];
        } elseif (is_array($user['privileges'] ?? null)) {
            $privs = $user['privileges'];
        }
        $user['privileges'] = !empty($privs) ? $privs : null;

        $pwdChanged = !empty($privs['password_changed']);
        $firstAck = !empty($privs['first_login_acknowledged']);
        $isDefaultPass = ($password === 'password123') || password_verify('password123', $storedHash);
        $isFirstLogin = (!$pwdChanged && !$firstAck) && ($isDefaultPass || (isset($privs['password_changed']) && $privs['password_changed'] === false));

        $user['password_changed'] = $pwdChanged;
        $user['first_login'] = $isFirstLogin;

        // Fetch role specific metadata
        $profile = [];
        try {
            if ($user['role'] === 'student') {
                $sStmt = $db->prepare('SELECT s.*, c.class_name, c.section FROM students s LEFT JOIN classes c ON s.class_id = c.class_id WHERE s.user_id = :uid LIMIT 1');
                $sStmt->execute([':uid' => $user['id']]);
                $profile = $sStmt->fetch() ?: [];
            } elseif ($user['role'] === 'teacher') {
                $tStmt = $db->prepare('SELECT * FROM teachers WHERE user_id = :uid LIMIT 1');
                $tStmt->execute([':uid' => $user['id']]);
                $profile = $tStmt->fetch() ?: [];
            } elseif ($user['role'] === 'parent') {
                $pStmt = $db->prepare('SELECT s.*, c.class_name, c.section FROM students s LEFT JOIN classes c ON s.class_id = c.class_id WHERE s.parent_id = :pid');
                $pStmt->execute([':pid' => $user['id']]);
                $profile['children'] = $pStmt->fetchAll();
            }
        } catch (Exception $e) {
            $profile = [];
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['user'] = $user;
            $_SESSION['profile'] = $profile;
        }
        $token = createPhpAuthToken($user);
        setPhpAuthCookie($token, !empty($input['rememberMe']));

        appendPhpLoginAudit($db, [
            'user_id' => (int)$user['id'],
            'username' => (string)$user['username'],
            'display_name' => (string)($privs['full_name'] ?? $user['username']),
            'role' => (string)$user['role'],
            'status' => 'success',
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'Login successful',
            'user' => $user,
            'profile' => $profile,
            'token' => $token,
            'initialized' => isMysqlStoreInitialized($db),
        ]);
    } else {
        appendPhpLoginAudit($db, [
            'user_id' => $user ? (int)$user['id'] : null,
            'username' => $user ? (string)$user['username'] : $username,
            'display_name' => $user ? (string)$user['username'] : $username,
            'role' => $user ? (string)$user['role'] : 'unknown',
            'status' => 'failed',
        ]);
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Invalid username or password.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'change_password') {
    $sessionUser = requireAuthenticatedUser();
    $input = json_decode(file_get_contents('php://input'), true);
    $currentPassword = trim($input['current_password'] ?? '');
    $newPassword = trim($input['new_password'] ?? '');

    if (strlen($newPassword) < 6) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters.']);
        exit;
    }

    $stmt = $db->prepare('SELECT id, password_hash FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => (int)$sessionUser['id']]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($currentPassword, $row['password_hash'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Current password is incorrect.']);
        exit;
    }

    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
    $uStmt = $db->prepare('UPDATE users SET password_hash = :ph WHERE id = :id');
    $uStmt->execute([':ph' => $newHash, ':id' => (int)$sessionUser['id']]);

    // Persist password_changed & first_login_acknowledged in privileges JSON (safe on schemas without column)
    try {
        $pFetch = $db->prepare('SELECT privileges FROM users WHERE id = :id LIMIT 1');
        $pFetch->execute([':id' => (int)$sessionUser['id']]);
        $pRow = $pFetch->fetch();
        $privs = [];
        if ($pRow && !empty($pRow['privileges']) && is_string($pRow['privileges'])) {
            $decoded = json_decode($pRow['privileges'], true);
            $privs = is_array($decoded) ? $decoded : [];
        }
        $privs['password_changed'] = true;
        $privs['first_login_acknowledged'] = true;
        $pUpd = $db->prepare('UPDATE users SET privileges = :priv WHERE id = :id');
        $pUpd->execute([':priv' => json_encode($privs), ':id' => (int)$sessionUser['id']]);
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user'])) {
            $_SESSION['user']['privileges'] = $privs;
            $_SESSION['user']['first_login'] = false;
            $_SESSION['user']['password_changed'] = true;
        }
    } catch (PDOException $e) {
        // Ignore if legacy schema lacks privileges column
    }

    echo json_encode(['success' => true, 'message' => 'Password updated successfully on server.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'acknowledge_first_login') {
    $sessionUser = requireAuthenticatedUser();
    $privs = [];
    try {
        $pFetch = $db->prepare('SELECT privileges FROM users WHERE id = :id LIMIT 1');
        $pFetch->execute([':id' => (int)$sessionUser['id']]);
        $pRow = $pFetch->fetch();
        if ($pRow && !empty($pRow['privileges']) && is_string($pRow['privileges'])) {
            $decoded = json_decode($pRow['privileges'], true);
            $privs = is_array($decoded) ? $decoded : [];
        }
        $privs['first_login_acknowledged'] = true;
        $pUpd = $db->prepare('UPDATE users SET privileges = :priv WHERE id = :id');
        $pUpd->execute([':priv' => json_encode($privs), ':id' => (int)$sessionUser['id']]);
    } catch (PDOException $e) {
        // Ignore if legacy schema lacks privileges column
    }

    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user'])) {
        $_SESSION['user']['privileges'] = $privs;
        $_SESSION['user']['first_login'] = false;
    }

    echo json_encode(['success' => true, 'message' => 'First-login option acknowledged.']);
    exit;
}

function loadPhpSnapshotState(PDO $db): array {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS school_state_snapshots (
            id TINYINT UNSIGNED PRIMARY KEY,
            state_json LONGTEXT NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $stmt = $db->query("SELECT state_json FROM school_state_snapshots WHERE id = 1 LIMIT 1");
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        if ($row && !empty($row['state_json'])) {
            $decoded = json_decode($row['state_json'], true);
            if (is_array($decoded)) return $decoded;
        }
    } catch (Exception $e) {
        // Ignore
    }
    return [];
}

function savePhpSnapshotState(PDO $db, array $snapData): string {
    $updatedAt = date('Y-m-d H:i:s');
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS school_state_snapshots (
            id TINYINT UNSIGNED PRIMARY KEY,
            state_json LONGTEXT NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $stmt = $db->prepare("INSERT INTO school_state_snapshots (id, state_json, updated_at)
                              VALUES (1, :json, :upd)
                              ON DUPLICATE KEY UPDATE state_json = VALUES(state_json), updated_at = VALUES(updated_at)");
        $stmt->execute([
            ':json' => json_encode($snapData, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ':upd' => $updatedAt,
        ]);
    } catch (Exception $e) {
        // Ignore if DB write restricted
    }
    return $updatedAt;
}

function hashPhpResetOtp(string $username, string $code): string {
    return hash_hmac('sha256', strtolower(trim($username)) . '|' . trim($code), getPhpAuthSecret());
}

function findPhpUserByLoginIdentifier(PDO $db, string $identifier): ?array {
    $clean = trim($identifier);
    if ($clean === '') return null;
    try {
        $stmt = $db->prepare('SELECT id, username, role, email, privileges FROM users WHERE LOWER(username) = LOWER(:u) OR LOWER(email) = LOWER(:e) LIMIT 1');
        $stmt->execute([':u' => $clean, ':e' => $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;

        $admStmt = $db->prepare("SELECT u.id, u.username, u.role, u.email, u.privileges FROM users u INNER JOIN students s ON s.user_id = u.id WHERE LOWER(s.admission_no) = LOWER(:adm) AND u.role = 'student' LIMIT 1");
        $admStmt->execute([':adm' => $clean]);
        $row2 = $admStmt->fetch(PDO::FETCH_ASSOC);
        if ($row2) return $row2;
    } catch (Exception $e) {
        // Fallback to snapshot
    }
    $snap = loadPhpSnapshotState($db);
    foreach (($snap['users'] ?? []) as $u) {
        if (strcasecmp((string)($u['username'] ?? ''), $clean) === 0 || (!empty($u['email']) && strcasecmp((string)$u['email'], $clean) === 0)) {
            return $u;
        }
    }
    foreach (($snap['students'] ?? []) as $st) {
        if (!empty($st['admission_no']) && strcasecmp((string)$st['admission_no'], $clean) === 0 && !empty($st['user_id'])) {
            foreach (($snap['users'] ?? []) as $u) {
                if ((int)($u['id'] ?? 0) === (int)$st['user_id']) return $u;
            }
        }
    }
    return null;
}

function setPhpUserPasswordAndFlags(PDO $db, int $userId, string $newPassword, bool $pwdChanged, bool $firstAck): bool {
    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
    $stmt = $db->prepare('UPDATE users SET password_hash = :ph WHERE id = :id');
    $stmt->execute([':ph' => $newHash, ':id' => $userId]);
    try {
        $pFetch = $db->prepare('SELECT privileges FROM users WHERE id = :id LIMIT 1');
        $pFetch->execute([':id' => $userId]);
        $pRow = $pFetch->fetch(PDO::FETCH_ASSOC);
        $privs = [];
        if ($pRow && !empty($pRow['privileges']) && is_string($pRow['privileges'])) {
            $decoded = json_decode($pRow['privileges'], true);
            $privs = is_array($decoded) ? $decoded : [];
        }
        $privs['password_changed'] = $pwdChanged;
        $privs['first_login_acknowledged'] = $firstAck;
        $pUpd = $db->prepare('UPDATE users SET privileges = :priv WHERE id = :id');
        $pUpd->execute([':priv' => json_encode($privs), ':id' => $userId]);
    } catch (Exception $e) {
        // Ignore if legacy schema lacks privileges column
    }
    return true;
}

function sendPhpResetEmail(string $toEmail, string $recipientName, string $code, string $schoolName): string {
    $resendKey = trim((string)(getenv('RESEND_API_KEY') ?: ''));
    $phpMailEnabled = strtolower(trim((string)(getenv('PHP_MAIL_ENABLED') ?: ''))) === 'true';

    $subject = "{$schoolName} — Password Reset Verification Code";
    $bodyText = "Hello {$recipientName},\n\nYour password reset verification code is: {$code}\n\nThis code expires in 15 minutes. If you did not request a password reset, please ignore this email.\n\n{$schoolName}";

    if ($resendKey !== '' && function_exists('curl_init')) {
        $fromEmail = trim((string)(getenv('RESET_EMAIL_FROM') ?: 'onboarding@resend.dev'));
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$resendKey}",
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'from' => "{$schoolName} <{$fromEmail}>",
                'to' => [$toEmail],
                'subject' => $subject,
                'text' => $bodyText,
            ]),
            CURLOPT_TIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($resp !== false && $status >= 200 && $status < 300) ? 'sent' : 'failed';
    }

    if ($phpMailEnabled && function_exists('mail')) {
        $fromHeader = trim((string)(getenv('RESET_EMAIL_FROM') ?: ('noreply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'))));
        $headers = "From: {$schoolName} <{$fromHeader}>\r\nContent-Type: text/plain; charset=UTF-8";
        return @mail($toEmail, $subject, $bodyText, $headers) ? 'sent' : 'failed';
    }

    return 'unconfigured';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'request_email_reset') {
    $input = json_decode(file_get_contents('php://input'), true);
    $identifier = trim((string)($input['identifier'] ?? ''));
    if ($identifier === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Please enter your email address, username, or admission number.']);
        exit;
    }

    $resendKey = trim((string)(getenv('RESEND_API_KEY') ?: ''));
    $phpMailEnabled = strtolower(trim((string)(getenv('PHP_MAIL_ENABLED') ?: ''))) === 'true';
    if ($resendKey === '' && !$phpMailEnabled) {
        echo json_encode([
            'success' => true,
            'email_delivery' => 'unconfigured',
            'message' => 'Automated email delivery is not configured on this server. Please submit a Password Reset Request to your School Admin below, or ask your Parent/Guardian to reset your password in the Parents Portal.',
        ]);
        exit;
    }

    $targetUser = findPhpUserByLoginIdentifier($db, $identifier);
    $snap = loadPhpSnapshotState($db);
    $schoolName = (string)($snap['system_info']['school_name'] ?? 'RYN School Management System');

    if ($targetUser && !empty($targetUser['email']) && filter_var($targetUser['email'], FILTER_VALIDATE_EMAIL)) {
        $code = (string)random_int(100000, 999999);
        $tokens = (isset($snap['password_reset_tokens']) && is_array($snap['password_reset_tokens'])) ? $snap['password_reset_tokens'] : [];
        $nowMs = (int)(microtime(true) * 1000);
        foreach ($tokens as $k => $tok) {
            if (empty($tok['expires_at']) || (int)$tok['expires_at'] < $nowMs) {
                unset($tokens[$k]);
            }
        }
        $privs = is_array($targetUser['privileges'] ?? null)
            ? $targetUser['privileges']
            : (is_string($targetUser['privileges'] ?? null) ? (json_decode($targetUser['privileges'], true) ?: []) : []);
        $recName = (string)($privs['full_name'] ?? $targetUser['username']);
        $tokens[(string)$targetUser['id']] = [
            'user_id' => (int)$targetUser['id'],
            'username' => (string)$targetUser['username'],
            'email' => (string)$targetUser['email'],
            'otp_digest' => hashPhpResetOtp((string)$targetUser['username'], $code),
            'expires_at' => $nowMs + (15 * 60 * 1000),
            'attempts' => 0,
            'created_at' => date('c'),
        ];
        $delivery = sendPhpResetEmail((string)$targetUser['email'], $recName, $code, $schoolName);
        if ($delivery === 'sent') {
            $snap['password_reset_tokens'] = $tokens;
            savePhpSnapshotState($db, $snap);
        } elseif ($delivery === 'failed') {
            echo json_encode([
                'success' => true,
                'email_delivery' => 'failed',
                'message' => 'Could not dispatch reset email right now. You can request a reset from School Admin instead.',
            ]);
            exit;
        }
    }

    echo json_encode([
        'success' => true,
        'email_delivery' => 'sent',
        'message' => 'If a matching account with a valid email exists, a 6-digit reset verification code has been sent (valid for 15 minutes).',
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'confirm_email_reset') {
    $input = json_decode(file_get_contents('php://input'), true);
    $identifier = trim((string)($input['identifier'] ?? ''));
    $code = trim((string)($input['code'] ?? ''));
    $newPassword = trim((string)($input['new_password'] ?? ''));

    if ($identifier === '' || !preg_match('/^\d{6}$/', $code)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Enter your username/email and the 6-digit verification code.']);
        exit;
    }
    if (strlen($newPassword) < 6) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters.']);
        exit;
    }

    $targetUser = findPhpUserByLoginIdentifier($db, $identifier);
    $snap = loadPhpSnapshotState($db);
    $tokens = (isset($snap['password_reset_tokens']) && is_array($snap['password_reset_tokens'])) ? $snap['password_reset_tokens'] : [];

    if (!$targetUser) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid or expired verification code.']);
        exit;
    }
    $tokKey = (string)$targetUser['id'];
    $tokRec = $tokens[$tokKey] ?? null;
    $nowMs = (int)(microtime(true) * 1000);
    if (!$tokRec || (int)($tokRec['expires_at'] ?? 0) < $nowMs) {
        unset($tokens[$tokKey]);
        $snap['password_reset_tokens'] = $tokens;
        savePhpSnapshotState($db, $snap);
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid or expired verification code.']);
        exit;
    }
    if ((int)($tokRec['attempts'] ?? 0) >= 5) {
        unset($tokens[$tokKey]);
        $snap['password_reset_tokens'] = $tokens;
        savePhpSnapshotState($db, $snap);
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => 'Too many invalid attempts. Please request a new code.']);
        exit;
    }

    $expectedHex = (string)($tokRec['otp_digest'] ?? '');
    $actualHex = hashPhpResetOtp((string)$targetUser['username'], $code);
    if ($expectedHex === '' || !hash_equals($expectedHex, $actualHex)) {
        $tokRec['attempts'] = (int)($tokRec['attempts'] ?? 0) + 1;
        $tokens[$tokKey] = $tokRec;
        $snap['password_reset_tokens'] = $tokens;
        savePhpSnapshotState($db, $snap);
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid or expired verification code.']);
        exit;
    }

    unset($tokens[$tokKey]);
    $snap['password_reset_tokens'] = $tokens;
    setPhpUserPasswordAndFlags($db, (int)$targetUser['id'], $newPassword, true, true);
    if (!empty($snap['users']) && is_array($snap['users'])) {
        foreach ($snap['users'] as &$su) {
            if ((int)($su['id'] ?? 0) === (int)$targetUser['id']) {
                $su['privileges'] = array_merge(is_array($su['privileges'] ?? null) ? $su['privileges'] : [], [
                    'password_changed' => true,
                    'first_login_acknowledged' => true,
                ]);
            }
        }
        unset($su);
    }
    savePhpSnapshotState($db, $snap);
    echo json_encode(['success' => true, 'message' => 'Password reset successfully! You can now sign in with your new password.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'request_admin_reset') {
    $input = json_decode(file_get_contents('php://input'), true);
    $identifier = trim((string)($input['identifier'] ?? ''));
    $reason = substr(trim((string)($input['reason'] ?? '')), 0, 300);
    if (strlen($identifier) < 2) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Please enter your username, email, or admission number.']);
        exit;
    }

    $targetUser = findPhpUserByLoginIdentifier($db, $identifier);
    $snap = loadPhpSnapshotState($db);
    $requests = (isset($snap['password_reset_requests']) && is_array($snap['password_reset_requests'])) ? $snap['password_reset_requests'] : [];

    foreach ($requests as $r) {
        if (($r['status'] ?? '') === 'pending' && (
            ($targetUser && (int)($r['user_id'] ?? 0) === (int)$targetUser['id']) ||
            strcasecmp((string)($r['username'] ?? ''), $identifier) === 0
        )) {
            echo json_encode(['success' => true, 'message' => 'Your password reset request is already queued for School Admin review.']);
            exit;
        }
    }

    $linkedStudent = null;
    if ($targetUser) {
        foreach (($snap['students'] ?? []) as $st) {
            if ((int)($st['user_id'] ?? 0) === (int)$targetUser['id']) {
                $linkedStudent = $st;
                break;
            }
        }
    }

    $newReq = [
        'request_id' => 'pwr_' . time() . '_' . bin2hex(random_bytes(3)),
        'user_id' => $targetUser ? (int)$targetUser['id'] : null,
        'username' => $targetUser ? (string)$targetUser['username'] : $identifier,
        'email' => $targetUser ? (string)($targetUser['email'] ?? '') : (strpos($identifier, '@') !== false ? $identifier : ''),
        'role' => $targetUser ? (string)$targetUser['role'] : 'unknown',
        'source' => 'login_portal',
        'target_student_id' => $linkedStudent ? (int)$linkedStudent['student_id'] : null,
        'target_student_name' => $linkedStudent ? trim(($linkedStudent['first_name'] ?? '') . ' ' . ($linkedStudent['last_name'] ?? '')) : null,
        'reason' => $reason !== '' ? $reason : 'Forgot password — requested assistance via Login Portal',
        'status' => 'pending',
        'requested_at' => date('c'),
    ];
    array_unshift($requests, $newReq);
    $snap['password_reset_requests'] = array_slice($requests, 0, 250);
    savePhpSnapshotState($db, $snap);

    echo json_encode([
        'success' => true,
        'message' => 'Password reset request submitted to School Administration. An administrator will assign a temporary password shortly.',
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'resolve_reset_request') {
    $adminUser = requireRoles(['superadmin', 'admin', 'headteacher', 'deputy_headteacher']);
    $input = json_decode(file_get_contents('php://input'), true);
    $requestId = trim((string)($input['request_id'] ?? ''));
    $resAction = ($input['action'] ?? '') === 'reject' ? 'reject' : 'approve';
    $newPassword = trim((string)($input['new_password'] ?? ''));
    $adminNote = substr(trim((string)($input['admin_note'] ?? '')), 0, 300);

    if ($requestId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Missing request_id.']);
        exit;
    }

    $snap = loadPhpSnapshotState($db);
    $requests = (isset($snap['password_reset_requests']) && is_array($snap['password_reset_requests'])) ? $snap['password_reset_requests'] : [];
    $foundIdx = -1;
    foreach ($requests as $idx => $r) {
        if ((string)($r['request_id'] ?? '') === $requestId) {
            $foundIdx = $idx;
            break;
        }
    }
    if ($foundIdx === -1) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Password reset request not found.']);
        exit;
    }

    $reqItem = $requests[$foundIdx];
    if ($resAction === 'approve') {
        if (strlen($newPassword) < 6) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters.']);
            exit;
        }
        $targetUser = !empty($reqItem['user_id'])
            ? ['id' => (int)$reqItem['user_id']]
            : findPhpUserByLoginIdentifier($db, (string)($reqItem['username'] ?? ($reqItem['email'] ?? '')));
        if (!$targetUser || empty($targetUser['id'])) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Target user account could not be matched.']);
            exit;
        }
        setPhpUserPasswordAndFlags($db, (int)$targetUser['id'], $newPassword, false, false);
        if (!empty($snap['users']) && is_array($snap['users'])) {
            foreach ($snap['users'] as &$su) {
                if ((int)($su['id'] ?? 0) === (int)$targetUser['id']) {
                    $su['privileges'] = array_merge(is_array($su['privileges'] ?? null) ? $su['privileges'] : [], [
                        'password_changed' => false,
                        'first_login_acknowledged' => false,
                    ]);
                }
            }
            unset($su);
        }
    }

    $adminPrivs = is_array($adminUser['privileges'] ?? null) ? $adminUser['privileges'] : [];
    $reqItem['status'] = $resAction === 'approve' ? 'approved' : 'rejected';
    $reqItem['resolved_at'] = date('c');
    $reqItem['resolved_by'] = (string)($adminPrivs['full_name'] ?? $adminUser['username']);
    if ($adminNote !== '') $reqItem['admin_note'] = $adminNote;
    $requests[$foundIdx] = $reqItem;
    $snap['password_reset_requests'] = $requests;
    $updatedAt = savePhpSnapshotState($db, $snap);

    echo json_encode([
        'success' => true,
        'request' => $reqItem,
        'message' => $resAction === 'approve' ? 'Password updated and reset request marked approved.' : 'Password reset request declined.',
        'updated_at' => $updatedAt,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'admin_set_password') {
    requireRoles(['superadmin', 'admin', 'headteacher', 'deputy_headteacher']);
    $input = json_decode(file_get_contents('php://input'), true);
    $targetUserId = (int)($input['target_user_id'] ?? 0);
    $newPassword = trim((string)($input['new_password'] ?? ''));
    if ($targetUserId <= 0 || strlen($newPassword) < 6) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid target user and password (min 6 chars) required.']);
        exit;
    }

    setPhpUserPasswordAndFlags($db, $targetUserId, $newPassword, true, true);
    $snap = loadPhpSnapshotState($db);
    if (!empty($snap['users']) && is_array($snap['users'])) {
        foreach ($snap['users'] as &$su) {
            if ((int)($su['id'] ?? 0) === $targetUserId) {
                $su['privileges'] = array_merge(is_array($su['privileges'] ?? null) ? $su['privileges'] : [], [
                    'password_changed' => true,
                    'first_login_acknowledged' => true,
                ]);
            }
        }
        unset($su);
    }
    $updatedAt = savePhpSnapshotState($db, $snap);
    echo json_encode(['success' => true, 'message' => 'User password updated on server.', 'updated_at' => $updatedAt]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'parent_reset_child_password') {
    $parentUser = requireRoles(['parent']);
    $input = json_decode(file_get_contents('php://input'), true);
    $studentId = (int)($input['student_id'] ?? 0);
    $newPassword = trim((string)($input['new_password'] ?? ''));

    if ($studentId <= 0 || strlen($newPassword) < 6) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'New child password must be at least 6 characters.']);
        exit;
    }

    $child = null;
    try {
        $cStmt = $db->prepare("SELECT student_id, user_id, parent_id, first_name, last_name FROM students WHERE student_id = :sid AND parent_id = :pid LIMIT 1");
        $cStmt->execute([':sid' => $studentId, ':pid' => (int)$parentUser['id']]);
        $child = $cStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {}

    $snap = loadPhpSnapshotState($db);
    if (!$child) {
        foreach (($snap['students'] ?? []) as $st) {
            if ((int)($st['student_id'] ?? 0) === $studentId && (int)($st['parent_id'] ?? 0) === (int)$parentUser['id']) {
                $child = $st;
                break;
            }
        }
    }

    if (!$child || empty($child['user_id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You can only reset passwords for pupils linked to your parent account.']);
        exit;
    }

    $childUserId = (int)$child['user_id'];
    setPhpUserPasswordAndFlags($db, $childUserId, $newPassword, true, true);
    if (!empty($snap['users']) && is_array($snap['users'])) {
        foreach ($snap['users'] as &$su) {
            if ((int)($su['id'] ?? 0) === $childUserId) {
                $su['privileges'] = array_merge(is_array($su['privileges'] ?? null) ? $su['privileges'] : [], [
                    'password_changed' => true,
                    'first_login_acknowledged' => true,
                ]);
            }
        }
        unset($su);
    }
    $updatedAt = savePhpSnapshotState($db, $snap);

    echo json_encode([
        'success' => true,
        'message' => 'Password updated for ' . trim(($child['first_name'] ?? '') . ' ' . ($child['last_name'] ?? '')) . '.',
        'updated_at' => $updatedAt,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'parent_request_admin_reset') {
    $parentUser = requireRoles(['parent']);
    $input = json_decode(file_get_contents('php://input'), true);
    $targetScope = ($input['target_scope'] ?? '') === 'student' ? 'student' : 'self';
    $studentId = !empty($input['student_id']) ? (int)$input['student_id'] : null;
    $reason = substr(trim((string)($input['reason'] ?? '')), 0, 300);

    $snap = loadPhpSnapshotState($db);
    $targetUser = $parentUser;
    $linkedChild = null;

    if ($targetScope === 'student') {
        try {
            $cStmt = $db->prepare("SELECT student_id, user_id, parent_id, first_name, last_name FROM students WHERE student_id = :sid AND parent_id = :pid LIMIT 1");
            $cStmt->execute([':sid' => (int)$studentId, ':pid' => (int)$parentUser['id']]);
            $linkedChild = $cStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {}
        if (!$linkedChild) {
            foreach (($snap['students'] ?? []) as $st) {
                if ((int)($st['student_id'] ?? 0) === (int)$studentId && (int)($st['parent_id'] ?? 0) === (int)$parentUser['id']) {
                    $linkedChild = $st;
                    break;
                }
            }
        }
        if (!$linkedChild) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Selected pupil is not linked to your parent account.']);
            exit;
        }
        if (!empty($linkedChild['user_id'])) {
            $uStmt = $db->prepare("SELECT id, username, role, email FROM users WHERE id = :id LIMIT 1");
            $uStmt->execute([':id' => (int)$linkedChild['user_id']]);
            $foundChildUser = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($foundChildUser) $targetUser = $foundChildUser;
        }
    }

    $requests = (isset($snap['password_reset_requests']) && is_array($snap['password_reset_requests'])) ? $snap['password_reset_requests'] : [];
    foreach ($requests as $r) {
        if (($r['status'] ?? '') === 'pending' && (int)($r['user_id'] ?? 0) === (int)$targetUser['id']) {
            echo json_encode(['success' => true, 'message' => 'A password reset request for this account is already queued for School Admin.']);
            exit;
        }
    }

    $parentPrivs = is_array($parentUser['privileges'] ?? null) ? $parentUser['privileges'] : [];
    $newReq = [
        'request_id' => 'pwr_' . time() . '_' . bin2hex(random_bytes(3)),
        'user_id' => (int)$targetUser['id'],
        'username' => (string)$targetUser['username'],
        'email' => (string)($targetUser['email'] ?? ''),
        'role' => (string)$targetUser['role'],
        'source' => 'parent_portal',
        'requested_by_user_id' => (int)$parentUser['id'],
        'requested_by_name' => (string)($parentPrivs['full_name'] ?? $parentUser['username']),
        'target_student_id' => $linkedChild ? (int)$linkedChild['student_id'] : null,
        'target_student_name' => $linkedChild ? trim(($linkedChild['first_name'] ?? '') . ' ' . ($linkedChild['last_name'] ?? '')) : null,
        'reason' => $reason !== '' ? $reason : ($targetScope === 'student' ? 'Requested by parent via Parents Portal' : 'Parent requested account reset via Parents Portal'),
        'status' => 'pending',
        'requested_at' => date('c'),
    ];
    array_unshift($requests, $newReq);
    $snap['password_reset_requests'] = array_slice($requests, 0, 250);
    $updatedAt = savePhpSnapshotState($db, $snap);

    echo json_encode([
        'success' => true,
        'request' => $newReq,
        'message' => 'Password reset request sent to School Administration.',
        'updated_at' => $updatedAt,
    ]);
    exit;
}

if ($action === 'me') {
    $authUser = getAuthenticatedUser();
    if ($authUser) {
        // Refresh user attributes from DB if user still exists in MySQL
        try {
            try {
                $uStmt = $db->prepare('SELECT id, username, password_hash, role, email, campus_id, privileges FROM users WHERE id = :id LIMIT 1');
                $uStmt->execute([':id' => (int)($authUser['id'] ?? 0)]);
                $freshUser = $uStmt->fetch();
            } catch (PDOException $colErr) {
                $uStmt = $db->prepare('SELECT id, username, password_hash, role, email FROM users WHERE id = :id LIMIT 1');
                $uStmt->execute([':id' => (int)($authUser['id'] ?? 0)]);
                $freshUser = $uStmt->fetch();
            }
            if ($freshUser) {
                $storedHash = (string)($freshUser['password_hash'] ?? '');
                unset($freshUser['password_hash']);
                $privs = [];
                if (!empty($freshUser['privileges']) && is_string($freshUser['privileges'])) {
                    $decoded = json_decode($freshUser['privileges'], true);
                    $privs = is_array($decoded) ? $decoded : [];
                }
                $freshUser['privileges'] = !empty($privs) ? $privs : null;
                $pwdChanged = !empty($privs['password_changed']);
                $firstAck = !empty($privs['first_login_acknowledged']);
                $isDefaultPass = $storedHash !== '' && password_verify('password123', $storedHash);
                $freshUser['password_changed'] = $pwdChanged;
                $freshUser['first_login'] = (!$pwdChanged && !$firstAck) && ($isDefaultPass || (isset($privs['password_changed']) && $privs['password_changed'] === false));
                $authUser = $freshUser;
            }
        } catch (Exception $e) {
            // Keep token-verified user if DB read fails transiently
        }

        $refreshedToken = createPhpAuthToken($authUser);
        echo json_encode([
            'success' => true,
            'user' => $authUser,
            'profile' => $_SESSION['profile'] ?? [],
            'token' => $refreshedToken,
            'initialized' => isMysqlStoreInitialized($db),
        ]);
    } else {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    }
    exit;
}

http_response_code(404);
echo json_encode(['success' => false, 'message' => 'Action not found.']);
