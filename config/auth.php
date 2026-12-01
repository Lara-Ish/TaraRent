<?php
/**
 * RentConnect - Session Management & Role-Based Authentication
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../includes/access_control.php';

class Auth {
    private const REMEMBER_COOKIE = 'tararent_remember';
    private const SAVED_LOGIN_COOKIE = 'tararent_saved_login';
    private const REMEMBER_TTL_SECONDS = 2592000; // 30 days

    public const INACTIVITY_TIMEOUT_SECONDS = 600; // 10 minutes
    public const INACTIVITY_WARNING_GRACE_SECONDS = 20; // 15s countdown + 5s network buffer

    private static ?string $terminationReason = null;
    private static bool $sessionValidatedThisRequest = false;

    /**
     * Return reason why the last session check invalidated authentication ('inactivity', 'session_replaced', 'deactivated', or null).
     */
    public static function getTerminationReason(): ?string {
        return self::$terminationReason;
    }

    /**
     * Pure helper for inactivity expiry evaluation.
     */
    public static function isSessionExpired(int $lastActivity, ?int $now = null, ?int $maxIdleSeconds = null): bool {
        $currentTime = $now ?? time();
        $limit = $maxIdleSeconds ?? (self::INACTIVITY_TIMEOUT_SECONDS + self::INACTIVITY_WARNING_GRACE_SECONDS);
        return ($currentTime - $lastActivity) > $limit;
    }

    /**
     * Constant-time comparison between a session's token and the DB active_session_token.
     */
    public static function validateTokenMatch(string $sessionToken, string $dbToken): bool {
        $s = trim($sessionToken);
        $d = trim($dbToken);
        if ($s === '' || $d === '') {
            return false;
        }
        return hash_equals($d, $s);
    }

    /**
     * Derive a stable server-side HMAC key for Remember Me cookies without altering schema.
     */
    private static function getRememberSecret(): string {
        $envSecret = getenv('APP_KEY') ?: (getenv('APP_SECRET') ?: '');
        if ($envSecret !== '') {
            return (string)$envSecret;
        }
        $dbFile = __DIR__ . '/db.php';
        $anchor = (realpath($dbFile) ?: $dbFile) . '|' . (string)@fileinode($dbFile) . '|' . php_uname('n');
        return hash('sha256', 'TaraRentRememberV1|' . $anchor);
    }

    /**
     * Build a cookie options array compatible with HTTP localhost and HTTPS deployments.
     */
    private static function cookieOptions(int $expires, bool $httpOnly = true): array {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
        return [
            'expires'  => $expires,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => $httpOnly,
            'samesite' => 'Lax'
        ];
    }

    /**
     * Write a cookie safely when headers have not yet been sent.
     */
    private static function safeSetCookie(string $name, string $value, int $expires, bool $httpOnly = true): void {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie($name, $value, self::cookieOptions($expires, $httpOnly));
        }
        if ($expires < time()) {
            unset($_COOKIE[$name]);
        } else {
            $_COOKIE[$name] = $value;
        }
    }

    /**
     * Store user identity fields in the active PHP session.
     */
    private static function populateSession(array $user): void {
        $_SESSION['user_id']              = (int)$user['id'];
        $_SESSION['username']             = $user['username'];
        $_SESSION['name']                 = $user['name'];
        $_SESSION['email']                = $user['email'];
        $_SESSION['role']                 = $user['role'];
        $_SESSION['phone']                = $user['phone'];
        $_SESSION['unit_id']              = !empty($user['unit_id']) ? (int)$user['unit_id'] : null;
        $_SESSION['unit_number']          = $user['unit_number'] ?? null;
        $_SESSION['must_change_password'] = AccessControl::toBoolean($user['must_change_password'] ?? false);
        $_SESSION['user']                 = $user;
    }

    /**
     * Check whether the currently authenticated session requires a mandatory first-login password change.
     */
    public static function mustChangePassword(): bool {
        return !empty($_SESSION['must_change_password']);
    }

    /**
     * Clear the must_change_password flag in the active PHP session after a successful password update.
     */
    public static function clearMustChangePasswordFlag(): void {
        $_SESSION['must_change_password'] = false;
        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            $_SESSION['user']['must_change_password'] = false;
        }
    }

    /**
     * Emit a standardized 403 JSON response blocking API actions until initial password is changed.
     */
    public static function emitPasswordChangeRequiredJson(): void {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            http_response_code(403);
        }
        echo json_encode([
            'status'  => 'error',
            'success' => false,
            'code'    => 'PASSWORD_CHANGE_REQUIRED',
            'message' => 'Please change your initial password before accessing portal features.'
        ]);
        exit;
    }

    /**
     * Validate a new password against TaraRent password policy across all password-change flows.
     * Rules: >= 8 chars, >= 1 digit, matches confirmation, and not equal to current/initial hash.
     */
    public static function validateNewPassword(string $newPassword, string $confirmPassword, ?string $currentHash = null): ?string {
        if (strlen($newPassword) < 8) {
            return 'Password must be at least 8 characters long.';
        }
        if (!preg_match('/[0-9]/', $newPassword)) {
            return 'Password must contain at least 1 number.';
        }
        if ($newPassword !== $confirmPassword) {
            return 'Passwords do not match.';
        }
        if (!empty($currentHash) && password_verify($newPassword, (string)$currentHash)) {
            return 'You cannot use your current/initial password as your new password.';
        }
        return null;
    }

    /**
     * Establish an authenticated per-device session, issuing a unique cryptographic token
     * stored both in users.active_session_token (auto-invalidating any prior device for this user)
     * and in $_SESSION['session_token'], plus setting initial $_SESSION['last_activity'].
     */
    public static function establishAuthenticatedSession(PDO $pdo, array $user, bool $regenerateId = true): string {
        if ($regenerateId && PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }

        self::populateSession($user);

        $userId = (int)$user['id'];
        $token = bin2hex(random_bytes(32)); // 64-char hex token
        $stmt = $pdo->prepare("UPDATE users SET active_session_token = :tok WHERE id = :id");
        $stmt->execute([
            ':tok' => $token,
            ':id'  => $userId,
        ]);

        $_SESSION['session_token'] = $token;
        $_SESSION['last_activity'] = time();
        self::$terminationReason = null;
        self::$sessionValidatedThisRequest = true;

        return $token;
    }

    /**
     * Refresh the active session's server-side inactivity timestamp.
     */
    public static function touchActivity(): void {
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
            $_SESSION['last_activity'] = time();
        }
    }

    /**
     * Sign and set persistent Remember Me token + convenience login identifier cookie.
     */
    private static function issueRememberCookies(array $user, string $loginInput): void {
        $expires = time() + self::REMEMBER_TTL_SECONDS;
        $userId = (int)$user['id'];
        $hashFingerprint = substr((string)($user['password_hash'] ?? ''), 0, 24);
        $payload = $userId . ':' . $expires;
        $sig = hash_hmac('sha256', $payload . ':' . $hashFingerprint, self::getRememberSecret());
        $token = base64_encode($payload . ':' . $sig);

        // Extend active session cookie lifetime to match Remember Me duration
        if (session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie(session_name(), session_id(), self::cookieOptions($expires, true));
        }

        self::safeSetCookie(self::REMEMBER_COOKIE, $token, $expires, true);
        self::safeSetCookie(self::SAVED_LOGIN_COOKIE, $loginInput, $expires, true);
    }

    /**
     * Clear persistent Remember Me cookies.
     */
    public static function clearRememberCookies(bool $clearSavedLogin = false): void {
        $past = time() - 42000;
        self::safeSetCookie(self::REMEMBER_COOKIE, '', $past, true);
        if ($clearSavedLogin) {
            self::safeSetCookie(self::SAVED_LOGIN_COOKIE, '', $past, true);
        }
    }

    /**
     * Return the last remembered login identifier (email/username) if present.
     */
    public static function getSavedLoginIdentifier(): string {
        return isset($_COOKIE[self::SAVED_LOGIN_COOKIE]) ? trim((string)$_COOKIE[self::SAVED_LOGIN_COOKIE]) : '';
    }

    /**
     * Attempt to transparently resume an authenticated session from a valid Remember Me cookie.
     */
    private static function resumeFromRememberCookie(): bool {
        $rawCookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if (!is_string($rawCookie) || $rawCookie === '') {
            return false;
        }

        $decoded = base64_decode($rawCookie, true);
        if ($decoded === false) {
            self::clearRememberCookies(false);
            return false;
        }

        $parts = explode(':', $decoded, 3);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
            self::clearRememberCookies(false);
            return false;
        }

        $userId = (int)$parts[0];
        $expires = (int)$parts[1];
        $providedSig = $parts[2];

        if ($userId <= 0 || $expires < time()) {
            self::clearRememberCookies(false);
            return false;
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT u.id, u.unit_id, u.username, u.name, u.email, u.password_hash, u.role, u.phone, u.is_active,
                       COALESCE(u.must_change_password, FALSE) AS must_change_password,
                       un.unit_number
                FROM users u
                LEFT JOIN units un ON u.unit_id = un.id
                WHERE u.id = :id AND u.is_active = TRUE AND (u.is_archived = FALSE OR u.is_archived IS NULL)
                LIMIT 1
            ");
            $stmt->execute([':id' => $userId]);
            $user = $stmt->fetch();

            if (!$user) {
                self::clearRememberCookies(false);
                return false;
            }

            $hashFingerprint = substr((string)($user['password_hash'] ?? ''), 0, 24);
            $expectedSig = hash_hmac('sha256', $userId . ':' . $expires . ':' . $hashFingerprint, self::getRememberSecret());
            if (!hash_equals($expectedSig, $providedSig)) {
                self::clearRememberCookies(false);
                return false;
            }

            if (strtolower((string)($user['role'] ?? '')) === 'tenant') {
                $tStatus = AccessControl::getTenantStatus($pdo, $userId);
                if ($tStatus['mode'] === 'silent_lockout' || $tStatus['mode'] === 'deactivated') {
                    self::clearRememberCookies(false);
                    return false;
                }
            }

            self::establishAuthenticatedSession($pdo, $user, true);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Check if a user is currently authenticated.
     * Enforces single active device token matching and server-side inactivity expiration.
     *
     * @param bool $touchActivity When false (e.g. background session poll), validates without resetting last_activity
     *                            and does not resurrect expired sessions from Remember Me cookies.
     */
    public static function check(bool $touchActivity = true): bool {
        if (self::$terminationReason !== null) {
            return false;
        }

        if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
            $userId = (int)$_SESSION['user_id'];

            if (self::$sessionValidatedThisRequest) {
                if ($touchActivity) {
                    self::touchActivity();
                }
                return true;
            }

            // 1. Server-side inactivity timeout check
            if (isset($_SESSION['last_activity']) && self::isSessionExpired((int)$_SESSION['last_activity'])) {
                self::$terminationReason = 'inactivity';
                self::logout(true);
                return false;
            }

            // 2. Single-device-per-account token validation against users.active_session_token
            $sessionToken = (string)($_SESSION['session_token'] ?? '');
            try {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("SELECT active_session_token, is_active, COALESCE(must_change_password, FALSE) AS must_change_password FROM users WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => $userId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$row || !filter_var($row['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    self::$terminationReason = 'deactivated';
                    self::logout(false);
                    return false;
                }

                $_SESSION['must_change_password'] = AccessControl::toBoolean($row['must_change_password'] ?? false);

                $dbToken = (string)($row['active_session_token'] ?? '');
                if ($dbToken !== '' && !self::validateTokenMatch($sessionToken, $dbToken)) {
                    self::$terminationReason = 'session_replaced';
                    self::logout(false);
                    return false;
                }
                if ($sessionToken === '' || $dbToken === '') {
                    self::$terminationReason = $dbToken !== '' ? 'session_replaced' : 'unauthorized';
                    self::logout(false);
                    return false;
                }
            } catch (Throwable $e) {
                error_log('[Auth::check] Token verification error: ' . $e->getMessage());
                return false;
            }

            self::$sessionValidatedThisRequest = true;
            if (!isset($_SESSION['last_activity']) || $touchActivity) {
                self::touchActivity();
            }
            return true;
        }

        if (!$touchActivity) {
            return false;
        }

        return self::resumeFromRememberCookie();
    }

    /**
     * Retrieve the current logged-in user data
     */
    public static function user(): ?array {
        if (!self::check()) {
            return null;
        }

        return [
            'id' => (int)$_SESSION['user_id'],
            'username' => $_SESSION['username'] ?? '',
            'name' => $_SESSION['name'] ?? '',
            'email' => $_SESSION['email'] ?? '',
            'role' => $_SESSION['role'] ?? 'tenant',
            'phone' => $_SESSION['phone'] ?? '',
            'unit_id' => isset($_SESSION['unit_id']) ? (int)$_SESSION['unit_id'] : null,
            'unit_number' => $_SESSION['unit_number'] ?? null,
            'unit_name' => $_SESSION['unit_name'] ?? null,
            'must_change_password' => !empty($_SESSION['must_change_password'])
        ];
    }

    /**
     * Check if current user is the Landlord (Admin)
     */
    public static function isLandlord(): bool {
        return self::check() && in_array(strtolower((string)($_SESSION['role'] ?? '')), ['landlord', 'admin'], true);
    }

    /**
     * Check if current user is the Tenant
     */
    public static function isTenant(): bool {
        return self::check() && ($_SESSION['role'] ?? '') === 'tenant';
    }

    /**
     * Build the login redirect URL with the termination reason query param when applicable.
     */
    public static function getLoginRedirectUrl(): string {
        return match (self::$terminationReason) {
            'session_replaced' => 'login.php?msg=session_replaced',
            'inactivity'       => 'login.php?msg=inactivity',
            'deactivated'      => 'login.php?msg=deactivated',
            default            => 'login.php',
        };
    }

    /**
     * Require authentication; redirect to login if guest
     */
    public static function requireAuth(): void {
        if (!self::check(true)) {
            header('Location: ' . self::getLoginRedirectUrl());
            exit;
        }
    }

    /**
     * Require authentication for JSON API endpoints and emit structured 401/403 codes.
     */
    public static function requireAuthJson(?string $requiredRole = null, bool $allowDuringPasswordGate = false): void {
        if (!self::check(true)) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
                http_response_code(401);
            }
            $reason = self::$terminationReason;
            $code = match ($reason) {
                'session_replaced' => 'SESSION_REPLACED',
                'inactivity'       => 'INACTIVITY_TIMEOUT',
                'deactivated'      => 'ACCOUNT_DEACTIVATED',
                default            => 'UNAUTHORIZED',
            };
            $message = match ($reason) {
                'session_replaced' => 'You have been logged out because your account was signed in on another device.',
                'inactivity'       => 'You were logged out due to inactivity.',
                'deactivated'      => 'This account has been deactivated or removed by property management.',
                default            => 'Authentication required. Please log in again.',
            };
            echo json_encode([
                'success'  => false,
                'code'     => $code,
                'message'  => $message,
                'redirect' => self::getLoginRedirectUrl(),
            ]);
            exit;
        }

        if ($requiredRole !== null) {
            $role = strtolower((string)($_SESSION['role'] ?? ''));
            $allowed = ($requiredRole === 'landlord')
                ? in_array($role, ['landlord', 'admin'], true)
                : ($role === strtolower($requiredRole));
            if (!$allowed) {
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=UTF-8');
                    http_response_code(403);
                }
                echo json_encode([
                    'success' => false,
                    'code'    => 'FORBIDDEN',
                    'message' => 'Access denied.',
                ]);
                exit;
            }
        }

        if (!$allowDuringPasswordGate && self::mustChangePassword()) {
            self::emitPasswordChangeRequiredJson();
        }
    }

    /**
     * Guard: Require Landlord role
     */
    public static function requireLandlord(): void {
        self::requireAuth();
        if (!self::isLandlord()) {
            header('Location: tenant_portal.php');
            exit;
        }
    }

    /**
     * Guard: Require Tenant role
     * Checks if tenant account has been archived or deactivated; if so, immediately terminates session
     * and redirects with appropriate reason to prevent forced URL navigation.
     */
    public static function requireTenant(): void {
        self::requireAuth();
        if (!self::isTenant()) {
            header('Location: admin_dashboard.php');
            exit;
        }
        $pdo = Database::getConnection();
        $tenantStatus = AccessControl::getTenantStatus($pdo, (int)($_SESSION['user_id'] ?? 0));

        if (!$tenantStatus['found']) {
            self::logout();
            header('Location: login.php');
            exit;
        }

        // Rule 2: Silent Lockout (Moved Out & Paid)
        // If the tenant's account is marked as moved out AND their outstanding balance is 0 or less,
        // completely deny access. Destroy session and silently redirect back to the login page without any specific error messages or notifications.
        if ($tenantStatus['mode'] === 'silent_lockout') {
            self::logout();
            header('Location: login.php');
            exit;
        }

        if ($tenantStatus['mode'] === 'deactivated') {
            self::logout();
            header('Location: login.php?msg=deactivated');
            exit;
        }
    }

    /**
     * Authenticate user credentials against SQL database and validate account status.
     * Enforces strict RBAC:
     * - Rule 2: Silent Lockout for moved out & paid tenants (denies login with generic invalid credentials)
     * - Rule 3: Debt Collection Mode for moved out & unpaid tenants (allows login)
     */
    public static function validateLogin(string $username, string $password, bool $rememberMe = false): array {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT u.id, u.unit_id, u.username, u.name, u.email, u.password_hash, u.role, u.phone,
                   u.is_active, u.is_archived, u.rental_status, u.deleted_at,
                   COALESCE(u.must_change_password, FALSE) AS must_change_password,
                   un.unit_number
            FROM users u
            LEFT JOIN units un ON u.unit_id = un.id
            WHERE (u.username = :username OR LOWER(u.username) = LOWER(:username))
            LIMIT 1
        ");
        $stmt->execute([':username' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, (string)($user['password_hash'] ?? ''))) {
            return [
                'success' => false,
                'status'  => 'invalid',
                'message' => 'Invalid username or password.'
            ];
        }

        // Role-Based Status Validation
        if (strtolower((string)($user['role'] ?? '')) === 'tenant') {
            $tenantStatus = AccessControl::getTenantStatus($pdo, (int)$user['id']);

            // Rule 2: Silent Lockout (Moved Out & Paid)
            // If the tenant's account is marked as moved out AND their outstanding balance is 0 or less,
            // completely deny access. Prevent login entirely without any specific error messages or notifications.
            if ($tenantStatus['mode'] === 'silent_lockout') {
                self::logout();
                return [
                    'success' => false,
                    'status'  => 'invalid',
                    'message' => 'Invalid username or password.'
                ];
            }

            // Check if account is inactive / deactivated
            if ($tenantStatus['mode'] === 'deactivated') {
                self::logout();
                return [
                    'success' => false,
                    'status'  => 'deactivated',
                    'message' => 'This account has been deactivated or removed by property management.'
                ];
            }
        } else {
            // Landlord / Admin deactivated check
            if (!filter_var($user['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                self::logout();
                return [
                    'success' => false,
                    'status'  => 'deactivated',
                    'message' => 'This account has been deactivated or removed by property management.'
                ];
            }
        }

        self::establishAuthenticatedSession($pdo, $user, true);

        if ($rememberMe) {
            self::issueRememberCookies($user, $username);
        } else {
            self::clearRememberCookies(true);
        }

        return [
            'success' => true,
            'status'  => 'authenticated',
            'user'    => $user
        ];
    }

    /**
     * Authenticate user credentials against SQL database (convenience boolean method)
     */
    public static function attempt(string $username, string $password, bool $rememberMe = false): bool {
        $res = self::validateLogin($username, $password, $rememberMe);
        return !empty($res['success']);
    }

    /**
     * Terminate session and log user out.
     *
     * @param bool $clearDbToken Set false when logging out a superseded session so the newer device's token stays intact.
     */
    public static function logout(bool $clearDbToken = true): void {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $sessionToken = (string)($_SESSION['session_token'] ?? '');

        if ($clearDbToken && $userId > 0 && $sessionToken !== '') {
            try {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare("UPDATE users SET active_session_token = NULL WHERE id = :id AND active_session_token = :tok");
                $stmt->execute([
                    ':id'  => $userId,
                    ':tok' => $sessionToken,
                ]);
            } catch (Throwable $e) {
                error_log('[Auth::logout] Failed to clear active_session_token: ' . $e->getMessage());
            }
        }

        self::$sessionValidatedThisRequest = false;
        $_SESSION = [];
        self::clearRememberCookies(false);
        if (ini_get("session.use_cookies") && PHP_SAPI !== 'cli' && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}
