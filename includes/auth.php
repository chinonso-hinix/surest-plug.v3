<?php
/**
 * Surest Plug - Authentication and Session Management
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app_config.php';
require_once __DIR__ . '/security.php';

// Firebase ID-token verification and conservative MySQL account linking.
function firebaseAuthProjectId() { return 'sureplug-ce072'; }

function firebaseBase64UrlDecode($value) {
    if (!is_string($value) || $value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) return false;
    return base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
}

function firebaseFetchSigningCertificates() {
    $context = stream_context_create([
        'http' => ['timeout' => 8, 'ignore_errors' => false],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]
    ]);
    $body = @file_get_contents(
        'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com',
        false,
        $context
    );
    $certificates = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($certificates) || !$certificates) {
        throw new RuntimeException('Firebase signing certificates are unavailable or invalid.');
    }
    return $certificates;
}

function verifyFirebaseIdToken($token) {
    if (!is_string($token) || strlen($token) > 12000) throw new RuntimeException('A valid Firebase ID token is required.');
    $parts = explode('.', $token);
    if (count($parts) !== 3) throw new RuntimeException('Firebase ID token format is invalid.');

    $headerJson = firebaseBase64UrlDecode($parts[0]);
    $claimsJson = firebaseBase64UrlDecode($parts[1]);
    $signature = firebaseBase64UrlDecode($parts[2]);
    if ($headerJson === false || $claimsJson === false || $signature === false) {
        throw new RuntimeException('Firebase ID token encoding is invalid.');
    }

    $header = json_decode($headerJson, true);
    $claims = json_decode($claimsJson, true);
    if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
        throw new RuntimeException('Firebase ID token algorithm or key identifier is invalid.');
    }

    $certificates = firebaseFetchSigningCertificates();
    $certificate = $certificates[$header['kid']] ?? null;
    if (!is_string($certificate) || $certificate === '') throw new RuntimeException('Firebase signing key was not recognized.');

    $publicKey = openssl_pkey_get_public($certificate);
    if ($publicKey === false) throw new RuntimeException('Firebase signing certificate is invalid.');
    $verified = openssl_verify($parts[0] . '.' . $parts[1], $signature, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) throw new RuntimeException('Firebase ID token signature verification failed.');

    $now = time();
    $projectId = firebaseAuthProjectId();
    if (($claims['aud'] ?? null) !== $projectId ||
        ($claims['iss'] ?? null) !== 'https://securetoken.google.com/' . $projectId ||
        !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 128 ||
        !isset($claims['exp'], $claims['iat'], $claims['auth_time']) ||
        !is_numeric($claims['exp']) || !is_numeric($claims['iat']) || !is_numeric($claims['auth_time']) ||
        (int)$claims['exp'] <= $now || (int)$claims['iat'] > $now + 300 ||
        (int)$claims['auth_time'] > $now + 300 || (int)$claims['auth_time'] > (int)$claims['iat'] + 300) {
        throw new RuntimeException('Firebase ID token claims are invalid or expired.');
    }

    $email = strtolower(trim((string)($claims['email'] ?? '')));
    if (($claims['email_verified'] ?? false) !== true || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('A verified Firebase email address is required to link this account.');
    }
    return ['uid' => $claims['sub'], 'email' => $email];
}

function linkVerifiedFirebaseAccount(PDO $pdo, array $identity) {
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, role, account_status, firebase_uid
             FROM users WHERE email = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$identity['email']]);
        $user = $stmt->fetch();
        if (!$user || $user['account_status'] !== 'active') {
            throw new RuntimeException('No active MySQL account matches this verified email. Contact support for account review.');
        }
        if (!empty($user['firebase_uid']) && !hash_equals((string)$user['firebase_uid'], $identity['uid'])) {
            throw new RuntimeException('This MySQL account is already linked to a different Firebase account.');
        }
        $uidStmt = $pdo->prepare('SELECT id FROM users WHERE firebase_uid = ? AND id <> ? LIMIT 1');
        $uidStmt->execute([$identity['uid'], $user['id']]);
        if ($uidStmt->fetch()) throw new RuntimeException('This Firebase account is already linked to another MySQL account.');

        if (empty($user['firebase_uid'])) {
            $update = $pdo->prepare('UPDATE users SET firebase_uid = ?, updated_at = NOW() WHERE id = ? AND firebase_uid IS NULL');
            $update->execute([$identity['uid'], $user['id']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Account linking could not be completed safely. Please retry.');
        }
        $pdo->commit();
        unset($user['firebase_uid'], $user['account_status']);
        return $user;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}


/**
 * Get currently authenticated user record from DB
 * @return array|null
 */
function getCurrentUser() {
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    
    $pdo = getDBConnection();
    $stmt = $pdo->prepare("SELECT id, full_name, email, phone, profile_image, role, balance, account_status,
                   referral_code, referral_unlocked, referred_by, referred_by_code,
                   welcome_seen, admin_welcome_seen, created_at, updated_at
            FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    
    if (!$user || $user['account_status'] === 'suspended') {
        // Clear session if suspended or deleted
        unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_name'], $_SESSION['user_email']);
        return null;
    }
    
    return $user;
}

/**
 * Check if a user is logged in
 */
function isLoggedIn() {
    return !empty($_SESSION['user_id']);
}

/**
 * Check if the logged-in user is an administrator
 */
function isAdmin() {
    return isLoggedIn() && !empty($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';
}

/**
 * Require authentication or redirect to login
 */
function requireAuth() {
    if (!isLoggedIn()) {
        $_SESSION['auth_redirect'] = $_SERVER['REQUEST_URI'];
        header('Location: /login.php');
        exit;
    }
}

/**
 * Require admin role or terminate with 403 Forbidden
 */
function requireAdmin() {
    requireAuth();
    if (!isAdmin()) {
        http_response_code(403);
        include __DIR__ . '/../403.php';
        exit;
    }
}

/**
 * Authenticate and log in user
 */
function loginUserSession($user) {
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['user_name'] = $user['full_name'];
    $_SESSION['user_email'] = $user['email'];
}

/**
 * Authenticate an existing MySQL email/password account.
 */
function authenticateUser($email, $password) {
    $email = strtolower(trim($email));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        return ['success' => false, 'error' => 'Invalid email or password.'];
    }

    $pdo = getDBConnection();

    $stmt = $pdo->prepare(
        "SELECT id, full_name, email, password, phone, profile_image, role,
                balance, account_status, referral_code, referral_unlocked,
                referred_by, referred_by_code, welcome_seen, admin_welcome_seen,
                created_at, updated_at
         FROM users WHERE email = ? LIMIT 1"
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || empty($user['password']) || !password_verify($password, $user['password'])) {
        return ['success' => false, 'error' => 'Invalid email or password.'];
    }

    if ($user['account_status'] !== 'active') {
        return ['success' => false, 'error' => 'Your account is suspended. Please contact Surest Plug support.'];
    }

    loginUserSession($user);
    unset($user['password']);

    return ['success' => true, 'user' => $user];
}

/**
 * Register a new user securely
 */
function registerUser($fullName, $email, $password, $confirmPassword) {
    $fullName = trim($fullName);
    $email = strtolower(trim($email));
    
    if (empty($fullName) || empty($email) || empty($password)) {
        return ['success' => false, 'error' => 'All fields are required.'];
    }
    
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Please provide a valid email address.'];
    }
    
    if (strlen($password) < 6) {
        return ['success' => false, 'error' => 'Password must be at least 6 characters long.'];
    }
    
    if ($password !== $confirmPassword) {
        return ['success' => false, 'error' => 'Passwords do not match.'];
    }
    
    $pdo = getDBConnection();
    
    // Check if email already exists
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        return ['success' => false, 'error' => 'An account with this email address already exists.'];
    }
    
    $hashedPassword = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    
    $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password, role, balance, account_status) VALUES (?, ?, ?, 'user', 0.00, 'active')");
    $stmt->execute([$fullName, $email, $hashedPassword]);
    $userId = $pdo->lastInsertId();
    
    // Create welcome notification
    $notifStmt = $pdo->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'system')");
    $notifStmt->execute([$userId, 'Welcome to Surest Plug!', 'Your account has been successfully created. Fund your wallet or explore our digital marketplace services.']);
    
    return [
        'success' => true,
        'user' => [
            'id' => $userId,
            'full_name' => $fullName,
            'email' => $email,
            'role' => 'user'
        ]
    ];
}
