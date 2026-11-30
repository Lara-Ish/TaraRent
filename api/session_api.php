<?php
/**
 * RentConnect - Session Lifecycle & Single-Device Validation API
 *
 * Actions:
 * - check_session: Validates active single-device token & server-side inactivity WITHOUT updating last_activity.
 * - keepalive: Validates session and explicitly refreshes $_SESSION['last_activity'] ("Stay Logged In").
 * - logout_inactivity: Terminates session cleanly on 15s inactivity countdown completion.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'check_session'));

function emitSessionTerminatedResponse(): void {
    $reason = Auth::getTerminationReason();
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
        default            => 'Your session has expired. Please log in again.',
    };

    http_response_code(401);
    echo json_encode([
        'success'  => false,
        'valid'    => false,
        'code'     => $code,
        'message'  => $message,
        'redirect' => Auth::getLoginRedirectUrl(),
    ]);
    exit;
}

switch ($action) {
    case 'check_session':
        $isValid = Auth::check(false);
        $lastActivity = (int)($_SESSION['last_activity'] ?? time());
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (!$isValid) {
            emitSessionTerminatedResponse();
        }
        echo json_encode([
            'success'       => true,
            'valid'         => true,
            'user_id'       => $userId,
            'last_activity' => $lastActivity,
            'server_now'    => time(),
        ]);
        exit;

    case 'keepalive':
        $isValid = Auth::check(true);
        $lastActivity = (int)($_SESSION['last_activity'] ?? time());
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (!$isValid) {
            emitSessionTerminatedResponse();
        }
        echo json_encode([
            'success'       => true,
            'valid'         => true,
            'user_id'       => $userId,
            'last_activity' => $lastActivity,
            'server_now'    => time(),
        ]);
        exit;

    case 'logout_inactivity':
        Auth::logout(true);
        echo json_encode([
            'success'  => true,
            'valid'    => false,
            'code'     => 'INACTIVITY_TIMEOUT',
            'message'  => 'You were logged out due to inactivity.',
            'redirect' => 'login.php?msg=inactivity',
        ]);
        exit;

    default:
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Unknown session action.',
        ]);
        exit;
}
