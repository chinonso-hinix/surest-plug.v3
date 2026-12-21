<?php
/**
 * Verify Firebase ID tokens and map Google identities to the authoritative MySQL user.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app_config.php';
require_once __DIR__ . '/security.php';

if (!defined('FIREBASE_PROJECT_ID')) {
    define('FIREBASE_PROJECT_ID', 'sureplug-ce072');
}
if (!defined('FIREBASE_API_KEY')) {
    $firebaseConfigPath = __DIR__ . '/../firebase-applet-config.json';
    $firebaseConfig = is_file($firebaseConfigPath) ? json_decode((string)file_get_contents($firebaseConfigPath), true) : [];
    define('FIREBASE_API_KEY', is_array($firebaseConfig) ? (string)($firebaseConfig['apiKey'] ?? '') : '');
}

/**
 * Validate the token with Firebase Identity Toolkit (signature, issuer, audience,
 * expiry and user status are checked by Google; never trust decoded JWT claims alone).
 */
function verifyFirebaseIdToken(string $idToken): array {
    if ($idToken === '' || FIREBASE_API_KEY === '') {
        return ['success' => false, 'error' => 'Google authentication is not configured.'];
    }
    if (!function_exists('curl_init')) {
        return ['success' => false, 'error' => 'Google authentication is temporarily unavailable.'];
    }

    $ch = curl_init('https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode(FIREBASE_API_KEY));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['idToken' => $idToken]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError || $httpCode !== 200 || !is_string($response) || $response === '') {
        error_log('Firebase token verification failed: ' . ($curlError ?: 'HTTP ' . $httpCode));
        return ['success' => false, 'error' => 'Google sign-in could not be verified. Please try again.'];
    }

    $payload = json_decode($response, true);
    $firebaseUser = is_array($payload) && isset($payload['users'][0]) && is_array($payload['users'][0])
        ? $payload['users'][0] : null;
    if (!$firebaseUser || empty($firebaseUser['localId']) || empty($firebaseUser['email'])) {
        return ['success' => false, 'error' => 'Google account information is incomplete.'];
    }

    return [
        'success' => true,
        'uid' => (string)$firebaseUser['localId'],
        'email' => strtolower(trim((string)$firebaseUser['email'])),
        'email_verified' => !empty($firebaseUser['emailVerified']),
        'name' => (string)($firebaseUser['displayName'] ?? ''),
        'picture' => (string)($firebaseUser['photoUrl'] ?? '')
    ];
}

/**
 * Link a verified Firebase identity to the existing MySQL account by its unique email.
 * Existing wallet and account data are never replaced or reset.
 */
function syncFirebaseUserWithMySQL(string $idToken, ?string $phone = null): array {
    $identity = verifyFirebaseIdToken($idToken);
    if (!$identity['success']) return $identity;
    if (empty($identity['email_verified'])) {
        return ['success' => false, 'error' => 'Please verify your Google email address before signing in.'];
    }

    $firebaseUid = (string)$identity['uid'];
    $email = strtolower(trim((string)$identity['email']));
    $fullName = trim((string)($identity['name'] ?? ''));
    $picture = trim((string)($identity['picture'] ?? ''));

    if ($firebaseUid === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Google account identity is invalid.'];
    }

    $pdo = getDBConnection();
    $pdo->beginTransaction();
    try {
        // Email is the stable bridge between the existing PHP account and Google sign-in.
        $stmt = $pdo->prepare("SELECT id, firebase_uid, full_name, email, phone, profile_image, role, balance,
                                      account_status, referral_code, referral_unlocked, referred_by,
                                      referred_by_code, welcome_seen, admin_welcome_seen, created_at, updated_at
                               FROM users WHERE email = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            if ($user['account_status'] !== 'active') {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'This account has been suspended. Please contact Surest Plug support.'];
            }

            // Do not overwrite profile, wallet, referral, or account status with provider defaults.
            $update = $pdo->prepare(
                "UPDATE users
                 SET firebase_uid = ?,
                     profile_image = CASE
                       WHEN (profile_image IS NULL OR profile_image = '' OR profile_image = 'assets/images/sp-logo.png') AND ? <> ''
                       THEN ? ELSE profile_image END,
                     updated_at = NOW()
                 WHERE id = ?"
            );
            $update->execute([$firebaseUid, $picture, $picture, $user['id']]);
            $userId = (int)$user['id'];
        } else {
            // If this Firebase UID was previously attached to a different email, do not silently merge.
            $uidCheck = $pdo->prepare("SELECT id, email FROM users WHERE firebase_uid = ? LIMIT 1 FOR UPDATE");
            $uidCheck->execute([$firebaseUid]);
            $uidUser = $uidCheck->fetch();
            if ($uidUser && strtolower((string)$uidUser['email']) !== $email) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'This Google identity is already linked to another Surest Plug account. Contact support.'];
            }

            $insert = $pdo->prepare(
                "INSERT INTO users (firebase_uid, full_name, email, phone, profile_image, role, balance, account_status)
                 VALUES (?, ?, ?, ?, ?, 'user', 0.00, 'active')"
            );
            $insert->execute([
                $firebaseUid,
                $fullName !== '' ? mb_substr($fullName, 0, 120) : 'Surest Plug User',
                $email,
                $phone,
                $picture !== '' ? $picture : 'assets/images/sp-logo.png'
            ]);
            $userId = (int)$pdo->lastInsertId();

            $notification = $pdo->prepare(
                "INSERT INTO notifications (user_id, title, message, type)
                 VALUES (?, 'Welcome to Surest Plug!', 'Your account is ready. Fund your wallet or browse available services.', 'system')"
            );
            $notification->execute([$userId]);
        }

        $load = $pdo->prepare(
            "SELECT id, firebase_uid, full_name, email, phone, profile_image, role, balance, account_status,
                    referral_code, referral_unlocked, referred_by, referred_by_code,
                    welcome_seen, admin_welcome_seen, created_at, updated_at
             FROM users WHERE id = ? LIMIT 1"
        );
        $load->execute([$userId]);
        $user = $load->fetch();
        if (!$user) throw new RuntimeException('Unable to load synchronized account.');

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Firebase/MySQL account sync error: ' . $e->getMessage());
        return ['success' => false, 'error' => 'Unable to synchronize your Surest Plug account. Please try again.'];
    }

    loginUserSession($user);
    return ['success' => true, 'user' => $user];
}
