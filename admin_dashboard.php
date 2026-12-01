<?php
/**
 * RentConnect - Landlord Business Intelligence & Management Dashboard
 * Landlord: Leah Dimaculangan (Role: Landlord)
 * Property Architecture: 1 Apartment with Exactly 3 Units (Unlimited Tenants per Unit)
 * Currency: ₱
 */

declare(strict_types=1);

// Prevent browser caching so Back button cannot display protected dashboard after logout
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
header("Expires: Sat, 26 Jul 1997 05:00:00 GMT");

require_once __DIR__ . '/config/auth.php';
Auth::requireLandlord();

$pdo = Database::getConnection();

// Fetch current authenticated landlord user
$user = Auth::user();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
if ($user && isset($user['id'])) {
    $userStmt = $pdo->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
    $userStmt->execute([':id' => $user['id']]);
    $freshUser = $userStmt->fetch();
    if ($freshUser) {
        $user = $freshUser;
    }
}

// Resolve user avatar image URL dynamically from database record or uploaded face
$userAvatarUrl = '';
if (!empty($user['profile_picture'])) {
    $pic = (string)$user['profile_picture'];
    if (str_starts_with($pic, 'http://') || str_starts_with($pic, 'https://')) {
        $userAvatarUrl = htmlspecialchars($pic);
    } elseif (file_exists(__DIR__ . '/' . $pic)) {
        $userAvatarUrl = htmlspecialchars($pic);
    } elseif (file_exists(__DIR__ . '/uploads/avatars/' . basename($pic))) {
        $userAvatarUrl = 'uploads/avatars/' . htmlspecialchars(basename($pic));
    }
}
if (empty($userAvatarUrl) && !empty($user['live_photo_filename'])) {
    if (file_exists(__DIR__ . '/uploads/id_verifications/' . $user['live_photo_filename'])) {
        $userAvatarUrl = 'uploads/id_verifications/' . htmlspecialchars($user['live_photo_filename']);
    } elseif (file_exists(__DIR__ . '/uploads/live_captures/' . $user['live_photo_filename'])) {
        $userAvatarUrl = 'uploads/live_captures/' . htmlspecialchars($user['live_photo_filename']);
    } elseif (file_exists(__DIR__ . '/uploads/' . $user['live_photo_filename'])) {
        $userAvatarUrl = 'uploads/' . htmlspecialchars($user['live_photo_filename']);
    }
}

// Extract first letter & Proper Case display name for header profile pill (leave raw $user['name'] unchanged)
$rawHeaderName = preg_replace('/\s+/', ' ', trim((string)($user['name'] ?? 'Leah Dimaculangan')));
$displayHeaderName = $rawHeaderName !== '' ? mb_convert_case($rawHeaderName, MB_CASE_TITLE, 'UTF-8') : 'Leah Dimaculangan';
$userFirstName = trim(explode(' ', trim($user['name'] ?? 'U'))[0]);
$userInitial = strtoupper(mb_substr($userFirstName, 0, 1));
if ($userInitial === '') {
    $userInitial = 'U';
}

// Synchronize and auto-archive any moved-out tenants whose bills are fully settled
require_once __DIR__ . '/includes/tenant_service.php';
TenantService::syncMovedOutSettlements($pdo);

// Fetch 3 Units
$unitsStmt = $pdo->query("SELECT * FROM units ORDER BY unit_number ASC");
$units = $unitsStmt->fetchAll();

// Fetch Additional Rental Spaces (Space 1 & Space 2) with active occupancy check
$registrationSpaces = [];
try {
    $regSpacesStmt = $pdo->query("
        SELECT s.id, s.space_number, s.space_name, s.monthly_fee, s.status, s.assigned_tenant_id,
               u.name AS assigned_tenant_name, u.is_active AS tenant_is_active, u.is_archived AS tenant_is_archived
        FROM additional_spaces s
        LEFT JOIN users u ON s.assigned_tenant_id = u.id
        ORDER BY s.space_number ASC
    ");
    $regSpaceRows = $regSpacesStmt->fetchAll();
    foreach ($regSpaceRows as $sr) {
        $hasActiveTenant = !empty($sr['assigned_tenant_id'])
            && (int)($sr['tenant_is_active'] ?? 0) === 1
            && (int)($sr['tenant_is_archived'] ?? 0) === 0;
        $isSpaceOccupied = ($sr['status'] !== 'available') || $hasActiveTenant;
        $registrationSpaces[] = [
            'id' => (int)$sr['id'],
            'space_number' => (int)$sr['space_number'],
            'space_name' => (string)$sr['space_name'],
            'monthly_fee' => ((float)$sr['monthly_fee'] > 0) ? (float)$sr['monthly_fee'] : 1500.00,
            'status' => $isSpaceOccupied ? 'occupied' : 'available',
            'is_occupied' => $isSpaceOccupied,
            'assigned_tenant_name' => $sr['assigned_tenant_name'] ?? null
        ];
    }
} catch (Throwable $spaceQueryEx) {
    $registrationSpaces = [];
}

if (empty($registrationSpaces)) {
    $registrationSpaces = [
        ['id' => 1, 'space_number' => 1, 'space_name' => 'Space 1', 'monthly_fee' => 1500.00, 'status' => 'available', 'is_occupied' => false, 'assigned_tenant_name' => null],
        ['id' => 2, 'space_number' => 2, 'space_name' => 'Space 2', 'monthly_fee' => 1500.00, 'status' => 'available', 'is_occupied' => false, 'assigned_tenant_name' => null],
    ];
}

// Fetch All Active Tenants (Strictly active, non-archived residents, deduplicated by u.id)
$tenantsStmt = $pdo->query("
    SELECT DISTINCT u.id, u.unit_id, u.username, u.name, u.email, u.phone, u.profile_picture,
           u.verification_status, u.is_verified, u.id_type, u.id_photo_filename, u.verification_notes, u.id_submitted_at,
           u.birthday, u.emergency_contact, u.emergency_contact_name,
           u.emergency_contact_relationship, u.emergency_contact_phone,
           u.move_in_date, u.move_out_date, u.rental_status, u.total_occupants, u.adults_count, u.kids_count, u.created_at,
           COALESCE(un.unit_number, u.archived_unit_number, 'Moved Out') AS unit_number, 
           COALESCE(un.monthly_rent, u.archived_monthly_rent, 0.00) AS monthly_rent
    FROM users u
    LEFT JOIN units un ON u.unit_id = un.id
    WHERE u.role = 'tenant' 
      AND u.is_active = TRUE
      AND (u.is_archived = FALSE OR u.is_archived IS NULL)
      AND u.deleted_at IS NULL
    ORDER BY unit_number ASC, u.name ASC
");
$allTenants = $tenantsStmt->fetchAll();

// Group tenants by unit and evaluate payment settlement status
$unitsWithTenants = [];
foreach ($units as $u) {
    $uId = (int)$u['id'];
    $unitsWithTenants[$uId] = $u;
    $unitsWithTenants[$uId]['unit_id'] = $uId;
    $unitsWithTenants[$uId]['is_occupied'] = false;
    $unitsWithTenants[$uId]['is_paid_up'] = null;
    $unitsWithTenants[$uId]['card_state'] = 'available';
    $unitsWithTenants[$uId]['tenants'] = [];
}
function resolveDirectoryTenantAvatarUrl(?string $rawPic): string {
    return TenantService::resolveAvatarUrl($rawPic);
}

function renderOwnerTenantAvatarHtml(string $name, ?string $avatarUrl, ?string $rawPic = null, int $size = 32): string {
    $resolved = trim((string)($avatarUrl ?? ''));
    if ($resolved === '') {
        $resolved = TenantService::resolveAvatarUrl($rawPic);
    }
    $initial = strtoupper(mb_substr(trim($name) ?: 'T', 0, 1, 'UTF-8')) ?: 'T';
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeInitial = htmlspecialchars($initial, ENT_QUOTES, 'UTF-8');
    $fontSize = max(10, (int)round($size * 0.4));
    $fallbackStyle = "width: {$size}px; height: {$size}px; border-radius: 50%; background: linear-gradient(135deg, #B58F53, #56380E); color: #fffdf8; font-weight: 800; font-size: {$fontSize}px; align-items: center; justify-content: center; flex-shrink: 0;";
    if ($resolved !== '') {
        $safeUrl = htmlspecialchars($resolved, ENT_QUOTES, 'UTF-8');
        return "<img src=\"{$safeUrl}\" alt=\"{$safeName}\" style=\"width: {$size}px; height: {$size}px; border-radius: 50%; object-fit: cover; border: 1.5px solid #cbd5e1; flex-shrink: 0; display: block;\" onerror=\"this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='flex';\"><span style=\"display: none; {$fallbackStyle}\">{$safeInitial}</span>";
    }
    return "<span style=\"display: flex; {$fallbackStyle}\">{$safeInitial}</span>";
}

foreach ($allTenants as $t) {
    $uId = (int)($t['unit_id'] ?? 0);
    $tId = (int)$t['id'];
    $summary = TenantService::buildDirectoryBillingSummary($pdo, $t);
    $t['settlement'] = $summary['settlement'];
    $t['is_paid_up'] = $summary['is_paid_up'];
    $t['overdue_days'] = $summary['overdue_days'];
    $t['additional_fee'] = $summary['additional_fee'];
    $t['total_monthly_rent'] = $summary['monthly_rate'];
    $t['monthly_rate'] = $summary['monthly_rate'];
    $t['monthly_rate_formatted'] = $summary['monthly_rate_formatted'];
    $t['total_paid'] = $summary['total_paid'];
    $t['total_paid_formatted'] = $summary['total_paid_formatted'];
    $t['actual_owed'] = $summary['actual_owed'];
    $t['current_balance'] = $summary['current_balance'];
    $t['current_balance_formatted'] = $summary['current_balance_formatted'];
    $t['payment_status'] = $summary['payment_status'];
    $t['standing_label'] = $summary['standing_label'];
    $t['standing_tone'] = $summary['standing_tone'];
    $t['deposit_amount'] = $summary['deposit_amount'];
    $t['deposit_status'] = $summary['deposit_status'];
    $t['deposit_status_label'] = $summary['deposit_status_label'];
    $t['last_paid_date'] = $summary['last_paid_date'];
    $t['last_paid_date_formatted'] = $summary['last_paid_date_formatted'];
    $t['latest_receipt_filename'] = $summary['latest_receipt_filename'];
    $t['next_due_date'] = $summary['next_due_date'];
    $t['next_due_date_formatted'] = $summary['next_due_date_formatted'];
    $t['advance_credit'] = $summary['advance_credit'];
    $t['advance_credit_formatted'] = $summary['advance_credit_formatted'];
    $t['is_credit_balance'] = $summary['is_credit_balance'];
    $t['months_covered_by_credit'] = $summary['months_covered_by_credit'];
    $t['covered_until_display'] = $summary['covered_until_display'];
    $t['is_paid_and_advanced'] = $summary['is_paid_and_advanced'];

    $rawVStatus = strtolower(trim((string)($t['verification_status'] ?? 'unverified')));
    $t['is_verified'] = (filter_var($t['is_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) && $rawVStatus === 'verified') ? 1 : 0;

    $t['avatar_url'] = resolveDirectoryTenantAvatarUrl($t['profile_picture'] ?? null);

    // Resolve uploaded Valid ID image path if tenant is verified
    $resolvedIdUrl = '';
    if ($t['is_verified'] === 1 && !empty($t['id_photo_filename'])) {
        $rawId = trim((string)$t['id_photo_filename']);
        if (str_starts_with($rawId, 'http://') || str_starts_with($rawId, 'https://')) {
            $resolvedIdUrl = $rawId;
        } else {
            $cleanId = ltrim(str_replace('\\', '/', $rawId), '/');
            $baseId = basename($cleanId);
            foreach (array_filter([$cleanId, 'uploads/id_verifications/' . $baseId, 'uploads/id_photos/' . $baseId, 'uploads/' . $baseId]) as $relId) {
                if (is_file(__DIR__ . '/' . $relId) && filesize(__DIR__ . '/' . $relId) > 0) {
                    $resolvedIdUrl = $relId;
                    break;
                }
            }
        }
    } else {
        $t['id_photo_filename'] = null;
    }
    $t['id_photo_url'] = $resolvedIdUrl;

    if ($uId > 0 && ($t['rental_status'] ?? 'active') !== 'moved_out' && isset($unitsWithTenants[$uId])) {
        $unitsWithTenants[$uId]['tenants'][] = $t;
    }
}
$activeUnitsCount = 0;
foreach ($unitsWithTenants as &$uItem) {
    if (!empty($uItem['tenants'])) {
        $activeUnitsCount++;
        $uItem['is_occupied'] = true;
        $allSettled = true;
        $maxUnitOverdueDays = 0;
        foreach ($uItem['tenants'] as $occ) {
            if (empty($occ['is_paid_up'])) {
                $allSettled = false;
            }
            $occOverdue = (int)($occ['overdue_days'] ?? 0);
            if ($occOverdue > $maxUnitOverdueDays) {
                $maxUnitOverdueDays = $occOverdue;
            }
        }
        $uItem['is_paid_up'] = $allSettled;
        $uItem['overdue_days'] = $allSettled ? 0 : $maxUnitOverdueDays;
        $uItem['card_state'] = $allSettled ? 'occupied_paid' : 'occupied_unpaid';
    }
}
unset($uItem);

// Fetch Maintenance Tickets (deduplicated)
$tickets = $pdo->query("
    SELECT DISTINCT mt.*, u.name AS tenant_name, u.email AS tenant_email, u.phone AS tenant_phone, u.profile_picture AS tenant_profile_picture, un.unit_number
    FROM maintenance_tickets mt
    JOIN users u ON mt.tenant_id = u.id
    LEFT JOIN units un ON COALESCE(mt.unit_id, u.unit_id) = un.id
    ORDER BY mt.created_at DESC, mt.id DESC
")->fetchAll();

foreach ($tickets as &$tk) {
    $tk['tenant_avatar_url'] = TenantService::resolveAvatarUrl($tk['tenant_profile_picture'] ?? null);
    $st = strtolower((string)$tk['status']);
    if ($st === 'open' || $st === 'pending') {
        $tk['status'] = 'Pending';
    } elseif ($st === 'in_progress' || $st === 'on-going' || $st === 'ongoing') {
        $tk['status'] = 'On-Going';
    } elseif ($st === 'resolved' || $st === 'closed' || $st === 'done') {
        $tk['status'] = 'Done';
    } else {
        $tk['status'] = 'Pending';
    }
}
unset($tk);

$activeTickets = array_values(array_filter($tickets, fn($t) => in_array($t['status'], ['Pending', 'On-Going'])));
$completedTickets = array_values(array_filter($tickets, fn($t) => $t['status'] === 'Done'));


// Fetch General Tenant Reports (strictly separated from maintenance_tickets, deduplicated)
$tenantReports = $pdo->query("
    SELECT DISTINCT tr.*, u.name AS tenant_name, u.email AS tenant_email, u.phone AS tenant_phone, u.profile_picture AS tenant_profile_picture, un.unit_number, rv.name AS reviewer_name
    FROM tenant_reports tr
    JOIN users u ON tr.tenant_id = u.id
    LEFT JOIN units un ON tr.unit_id = un.id
    LEFT JOIN users rv ON tr.reviewed_by = rv.id
    ORDER BY tr.created_at DESC
")->fetchAll();
foreach ($tenantReports as &$trRow) {
    $trRow['tenant_avatar_url'] = TenantService::resolveAvatarUrl($trRow['tenant_profile_picture'] ?? null);
}
unset($trRow);
$pendingReports = array_values(array_filter($tenantReports, fn($r) => ($r['status'] ?? 'Pending') === 'Pending'));
$reviewedReports = array_values(array_filter($tenantReports, fn($r) => ($r['status'] ?? 'Pending') !== 'Pending'));

// Fetch Payments Ledger & Pending Reviews (Strictly active, non-archived tenants, deduplicated)
$payments = $pdo->query("
    SELECT DISTINCT p.*, u.name AS tenant_name, u.username AS tenant_username, u.move_in_date, u.rental_status, u.profile_picture AS tenant_profile_picture, un.unit_number
    FROM payments p
    JOIN users u ON p.tenant_id = u.id
    LEFT JOIN units un ON COALESCE(p.unit_id, u.unit_id) = un.id
    WHERE (u.is_archived = FALSE OR u.is_archived IS NULL)
      AND u.is_active = TRUE
      AND u.deleted_at IS NULL
    ORDER BY p.id DESC
")->fetchAll();
foreach ($payments as &$payRow) {
    $payRow['tenant_avatar_url'] = TenantService::resolveAvatarUrl($payRow['tenant_profile_picture'] ?? null);
}
unset($payRow);

// Collect distinct billing years from database payment records for filtering
$availablePaymentYears = [];
foreach ($payments as $p) {
    if (!empty($p['billing_cycle'])) {
        $yr = date('Y', strtotime($p['billing_cycle']));
        if (!in_array($yr, $availablePaymentYears, true)) {
            $availablePaymentYears[] = $yr;
        }
    }
}
$currentYear = date('Y');
if (!in_array($currentYear, $availablePaymentYears, true)) {
    $availablePaymentYears[] = $currentYear;
}
rsort($availablePaymentYears);

// Count pending payment receipts for manual review badge (only those with uploaded receipts)
$pendingReviewPayments = array_values(array_filter($payments, fn($p) => $p['status'] === 'pending' && !empty($p['receipt_filename'])));
$pendingReviewCount = count($pendingReviewPayments);

// Initial Live Financial & Portfolio Metrics (1-to-1 parity with api/analytics_api.php)
$finInitCollected = $pdo->query("
    SELECT
        COALESCE(SUM(CASE WHEN status != 'pending_setup' AND COALESCE(payment_type, 'Rent') != 'Advance Payment' THEN COALESCE(amount_due, 0) ELSE 0 END), 0) AS total_billed,
        COALESCE(SUM(CASE WHEN status = 'approved' THEN COALESCE(CASE WHEN COALESCE(amount_paid, 0) > 0 THEN amount_paid ELSE COALESCE(amount_due, 0) END, 0) ELSE 0 END), 0) AS total_collected
    FROM payments
")->fetch() ?: [];
$initUnpaidRent = (float)($pdo->query("
    SELECT COALESCE(SUM(GREATEST(0, tb.tenant_billed - tb.tenant_verified_paid)), 0) AS total_unpaid
    FROM (
        SELECT
            p.tenant_id,
            COALESCE(SUM(CASE WHEN p.status != 'pending_setup' AND COALESCE(p.payment_type, 'Rent') != 'Advance Payment' THEN COALESCE(p.amount_due, 0) ELSE 0 END), 0) AS tenant_billed,
            COALESCE(SUM(CASE WHEN p.status = 'approved' THEN COALESCE(CASE WHEN COALESCE(p.amount_paid, 0) > 0 THEN p.amount_paid ELSE COALESCE(p.amount_due, 0) END, 0) ELSE 0 END), 0) AS tenant_verified_paid
        FROM payments p
        JOIN users usr ON p.tenant_id = usr.id
        WHERE usr.role = 'tenant'
          AND usr.is_active = TRUE
          AND (usr.is_archived = FALSE OR usr.is_archived IS NULL)
          AND usr.deleted_at IS NULL
        GROUP BY p.tenant_id
    ) tb
")->fetchColumn() ?: 0.0);
$initTotalBilled = (float)($finInitCollected['total_billed'] ?? 0);
$initRentCollected = (float)($finInitCollected['total_collected'] ?? 0);
$initCollectionRate = $initTotalBilled > 0 ? round(min(100.0, ($initRentCollected / $initTotalBilled) * 100), 1) : 0.0;

$occupiedUnitsCount = count(array_filter($unitsWithTenants, fn($u) => count($u['tenants']) > 0));
$availableUnitsCount = max(0, count($units) - $occupiedUnitsCount);

// Synchronize settled moved-out tenants automatically before rendering Archived Tenants lists
$unsettledMovedOutList = [];
try {
    $unsettledMovedOutList = TenantService::getMovedOutUnsettledTenants($pdo);
} catch (Throwable $unsettledEx) {
    error_log("Failed to load unsettled moved-out tenants list: " . $unsettledEx->getMessage());
}

$archivedTenantsCount = (int)$pdo->query("
    SELECT COUNT(DISTINCT id) FROM users
    WHERE role = 'tenant' AND (is_archived = TRUE OR deleted_at IS NOT NULL)
")->fetchColumn();
$unsettledMovedOutCount = count($unsettledMovedOutList);
$totalArchivedTabCount = $archivedTenantsCount + $unsettledMovedOutCount;

// Fetch fully settled archived tenant records for initial table rendering
$archivedTenantsList = [];
try {
    $archivedTenantsStmt = $pdo->query("
        SELECT DISTINCT u.id, u.id AS tenant_id, u.name, u.username, u.email, u.phone, u.birthday, 
               u.archived_unit_number, u.archived_monthly_rent, u.archived_spaces_text,
               u.rental_status, u.move_in_date, u.move_out_date, u.deleted_at, u.created_at, u.profile_picture,
               un.unit_number AS current_unit_number
        FROM users u
        LEFT JOIN units un ON u.unit_id = un.id
        WHERE u.role = 'tenant' AND (u.is_archived = TRUE OR u.deleted_at IS NOT NULL)
        ORDER BY COALESCE(u.deleted_at, u.move_out_date) DESC, u.id DESC
    ");
    if ($archivedTenantsStmt) {
        $archivedTenantsList = $archivedTenantsStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($archivedTenantsList as &$archivedRow) {
            $archivedRow['avatar_url'] = resolveDirectoryTenantAvatarUrl($archivedRow['profile_picture'] ?? null);
        }
        unset($archivedRow);
    }
} catch (Exception $e) {
    error_log("Failed to load initial archived tenants list: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>TaraRent – Apartment Management System</title>

  <!-- Global Favicon -->
  <link rel="icon" type="image/png" sizes="16x16" href="assets/images/favicon-16.png">
  <link rel="icon" type="image/png" sizes="32x32" href="assets/images/favicon-32.png">
  <link rel="icon" type="image/png" sizes="64x64" href="assets/images/favicon-64.png">
  <link rel="apple-touch-icon" sizes="192x192" href="assets/images/favicon-192.png">
  <link rel="shortcut icon" href="favicon.ico">
  <link rel="manifest" href="site.webmanifest">

  <!-- Typography -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

  <!-- Claymorphism Base & Owner Warm Cream/Gold Design System -->
  <link rel="stylesheet" href="assets/css/claymorphism.css?v=20261130d">
  <link rel="stylesheet" href="assets/css/admin_theme.css?v=20261202a">

  <!-- Icons, Charts & Shared Sidebar Controller -->
  <script src="https://unpkg.com/lucide@0.469.0/dist/umd/lucide.min.js"></script>
  <script src="assets/js/lucide_init.js?v=20261112"></script>
  <script src="assets/js/chart.umd.min.js"></script>
  <script>window.Chart || document.write('<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"><\/script>')</script>
  <script src="assets/js/sidebar.js?v=20261112"></script>

  <!-- Tailwind CSS (with Preflight disabled to preserve claymorphic layout) -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      corePlugins: {
        preflight: false,
      }
    }
  </script>

  <style>
    /* Interactive Settings & Privacy Action Item Styling */
    #settingsToggleBtn.hover\:bg-gray-200:hover,
    #settingsToggleBtn:hover {
      background-color: #e5e7eb !important;
      color: #2563eb !important;
      cursor: pointer !important;
    }
    #settingsToggleBtn:hover .fb-action-label,
    #settingsToggleBtn:hover .fb-action-arrow,
    #settingsToggleBtn:hover .fb-action-icon-circle {
      color: #2563eb !important;
    }
    #settingsToggleBtn:hover .fb-action-icon-circle {
      background-color: rgba(37, 99, 235, 0.12) !important;
    }

    .modal-backdrop {
      display: none !important;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.45);
      backdrop-filter: blur(4px);
      z-index: 10000;
      align-items: center;
      justify-content: center;
      padding: 20px;
      pointer-events: none !important;
    }
    .modal-backdrop.open { 
      display: flex !important; 
      pointer-events: auto !important;
    }
    .clay-modal {
      width: 100%;
      max-width: 540px;
      background: var(--clay-card-bg);
      border-radius: var(--radius-xl);
      box-shadow: var(--clay-card-shadow-lg);
      border: 1px solid var(--clay-border);
      padding: 34px;
      animation: modalSlide 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
    }
    @keyframes modalSlide {
      from { transform: translateY(20px) scale(0.96); opacity: 0; }
      to { transform: translateY(0) scale(1); opacity: 1; }
    }
    @keyframes spin {
      0% { transform: rotate(0deg); }
      100% { transform: rotate(360deg); }
    }
    .clay-spinner {
      display: inline-block;
      width: 20px;
      height: 20px;
      border: 2.5px solid rgba(181, 143, 83, 0.25);
      border-top-color: #56380E;
      border-radius: 50%;
      animation: spin 0.8s linear infinite;
    }
    .btn-loading-state {
      opacity: 0.75;
      cursor: not-allowed !important;
      pointer-events: none !important;
    }
    .clickable-payment-row,
    .clickable-ticket-row {
      cursor: pointer !important;
      transition: background-color 0.16s ease, transform 0.15s ease, box-shadow 0.16s ease;
    }
    .clickable-payment-row:hover,
    .clickable-ticket-row:hover {
      background-color: rgba(245, 217, 158, 0.34) !important;
    }
    .clickable-payment-row:active,
    .clickable-ticket-row:active {
      background-color: rgba(216, 189, 148, 0.4) !important;
    }

    /* Stacking & Dropdown Visibility */
    .clay-sidebar,
    #appSidebar,
    .sidebar-top-header,
    .sidebar-settings-container,
    .header-settings-container {
      overflow: visible !important;
    }

    #sidebarToggleBtn,
    .sidebar-inner-toggle,
    .clay-toggle-btn {
      position: relative !important;
      z-index: 999 !important;
      pointer-events: auto !important;
      cursor: pointer !important;
    }

    #settingsToggleBtn,
    .sidebar-settings-container > button,
    .sidebar-settings-container .clay-btn,
    .header-settings-container > button,
    .header-settings-container .clay-btn {
      position: relative !important;
      z-index: 999 !important;
      pointer-events: auto !important;
      cursor: pointer !important;
    }

    /* Top-right Profile Pill: Always Proper Case & Full Name (Zero Ellipsis) */
    body.admin-warm-theme .top-nav-bar {
      grid-template-columns: minmax(0, 1fr) minmax(220px, 460px) minmax(0, 1fr);
      gap: 16px;
    }
    body.admin-warm-theme .top-nav-search-wrap {
      width: 100%;
      max-width: 460px;
      margin: 0 auto;
      justify-self: center;
    }
    body.admin-warm-theme .top-nav-right {
      min-width: 0;
      max-width: 100%;
    }
    body.admin-warm-theme .header-owner-trigger {
      width: auto;
      max-width: none;
      min-width: 0;
    }
    body.admin-warm-theme .header-owner-meta {
      min-width: 0;
    }
    body.admin-warm-theme .header-owner-name,
    body.admin-warm-theme .fb-profile-name {
      width: auto;
      max-width: none !important;
      overflow: visible !important;
      text-overflow: clip !important;
      text-transform: capitalize;
    }
    body.admin-warm-theme .header-owner-name {
      white-space: nowrap;
    }
    body.admin-warm-theme .fb-profile-name {
      white-space: normal;
      word-break: break-word;
      overflow-wrap: anywhere;
      line-height: 1.25;
    }
    @media (max-width: 1120px) {
      body.admin-warm-theme .header-owner-name {
        max-width: none !important;
        overflow: visible !important;
        text-overflow: clip !important;
        white-space: normal;
        word-break: break-word;
        overflow-wrap: anywhere;
        line-height: 1.2;
      }
    }
    @media (max-width: 768px) {
      body.admin-warm-theme .top-nav-bar {
        grid-template-columns: auto minmax(0, 1fr);
        grid-template-rows: auto auto;
        height: auto;
        min-height: 70px;
        padding: 10px 16px 12px;
        gap: 10px;
      }
      body.admin-warm-theme .top-nav-left-slot {
        grid-column: 1;
        grid-row: 1;
      }
      body.admin-warm-theme .top-nav-right {
        grid-column: 2;
        grid-row: 1;
        gap: 8px;
        min-width: 0;
        max-width: 100%;
      }
      body.admin-warm-theme .top-nav-search-wrap {
        grid-column: 1 / -1;
        grid-row: 2;
        max-width: 100%;
      }
    }
    @media (max-width: 640px) {
      body.admin-warm-theme .top-nav-bar {
        grid-template-columns: auto minmax(0, 1fr);
        height: auto;
        min-height: 70px;
      }
      body.admin-warm-theme .top-nav-right {
        gap: 8px;
        min-width: 0;
        max-width: 100%;
      }
      body.admin-warm-theme .header-settings-container {
        min-width: 0;
        max-width: 100%;
      }
      body.admin-warm-theme .header-owner-trigger {
        padding: 4px 10px 4px 4px;
        gap: 7px;
        max-width: 100%;
        min-width: 0;
      }
      body.admin-warm-theme .header-owner-meta {
        display: flex !important;
        min-width: 0;
        max-width: 100%;
      }
      body.admin-warm-theme .header-owner-name {
        font-size: 12.5px;
        white-space: normal;
        word-break: break-word;
        overflow-wrap: anywhere;
        line-height: 1.2;
        text-align: left;
      }
    }

    /* Universal Search Grouping, History Search Bars & Claymorphic Pagination */
    .global-search-group-label {
      padding: 6px 12px 4px;
      font-size: 10.5px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: #8C6D43;
      background: rgba(239, 227, 204, 0.45);
      border-top: 1px solid rgba(140, 109, 67, 0.14);
    }
    .global-search-group-label:first-child {
      border-top: none;
    }
    .rc-history-search-wrap {
      position: relative;
      flex: 1 1 240px;
      min-width: 200px;
      max-width: 360px;
    }
    .rc-history-search-input {
      width: 100%;
      box-sizing: border-box;
      padding: 8px 12px 8px 34px;
      font-size: 12.5px;
      font-weight: 600;
      color: #302313;
      background: #FFFDF8;
      border: 1px solid rgba(86, 56, 14, 0.35);
      border-radius: 10px;
      outline: none;
      transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .rc-history-search-input:focus {
      border-color: #8C6D43;
      box-shadow: 0 0 0 3px rgba(181, 143, 83, 0.22);
    }
    .rc-history-search-icon {
      width: 14px;
      height: 14px;
      position: absolute;
      left: 11px;
      top: 50%;
      transform: translateY(-50%);
      color: #8C6D43;
      pointer-events: none;
    }
    #reportsUnifiedToolbar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      margin-bottom: 16px;
    }
    #reportsUnifiedControls {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 10px;
      max-width: 100%;
    }
    #reportsUnifiedControls .kanban-filter-wrap {
      margin-left: 0;
    }
    #reportsUnifiedControls .rc-history-search-wrap {
      flex: 1 1 220px;
      min-width: 190px;
      max-width: 300px;
    }
    #reportsUnifiedControls .rc-history-search-input,
    #reportsUnifiedControls .kanban-filter-select,
    #reportsUnifiedControls #reviewedReportsResetBtn {
      height: 36px;
      box-sizing: border-box;
      display: inline-flex;
      align-items: center;
    }
    #reportsUnifiedControls #reportsCategoryFilter {
      min-width: 160px;
      max-width: 210px;
      padding: 6px 32px 6px 12px;
      font-size: 12.5px;
    }
    #reportsUnifiedControls #reviewedReportsStatusFilter {
      min-width: 130px;
      padding: 6px 30px 6px 12px;
      font-size: 12.5px;
    }
    @media (max-width: 768px) {
      #reportsUnifiedToolbar {
        align-items: stretch;
      }
      #reportsUnifiedControls {
        width: 100%;
        margin-left: 0;
      }
      #reportsUnifiedControls .rc-history-search-wrap {
        flex: 1 1 100%;
        min-width: 0;
        max-width: 100%;
      }
      #reportsUnifiedControls .kanban-filter-wrap {
        flex: 1 1 140px;
        min-width: 0;
        width: auto;
      }
      #reportsUnifiedControls #reportsCategoryFilter,
      #reportsUnifiedControls #reviewedReportsStatusFilter {
        width: 100%;
        min-width: 0;
        max-width: 100%;
      }
      #reportsUnifiedControls #reviewedReportsResetBtn {
        flex: 0 0 auto;
      }
    }
    .rc-pagination-bar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 12px;
      margin-top: 16px;
      padding: 12px 16px;
      background: #F7F1E5;
      border: 1px solid rgba(140, 109, 67, 0.25);
      border-radius: 14px;
    }
    .rc-pagination-summary {
      font-size: 12.5px;
      font-weight: 700;
      color: #6E5330;
    }
    .rc-pagination-controls {
      display: inline-flex;
      align-items: center;
      flex-wrap: wrap;
      gap: 6px;
    }
    .rc-page-btn {
      min-width: 34px;
      height: 34px;
      padding: 0 11px;
      border-radius: 10px;
      border: 1px solid rgba(140, 109, 67, 0.34);
      background: #FAF7F2;
      color: #4A3728;
      font-size: 12.5px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      transition: background-color 0.15s ease, color 0.15s ease, border-color 0.15s ease, transform 0.12s ease;
    }
    .rc-page-btn:hover:not(:disabled):not(.active) {
      background: #EFE3CC;
      border-color: #8C6D43;
    }
    .rc-page-btn.active {
      background: #4A3728;
      color: #FFFFFF;
      border-color: #4A3728;
      box-shadow: 0 3px 8px rgba(74, 55, 40, 0.26);
    }
    .rc-page-btn:disabled {
      opacity: 0.45;
      cursor: not-allowed;
    }
    .rc-page-ellipsis {
      font-size: 12px;
      font-weight: 700;
      color: #8C6D43;
      padding: 0 4px;
    }
    .rc-inline-search-empty {
      margin-top: 12px;
      padding: 28px 18px;
      background: #FAF7F2;
      border: 1px dashed rgba(140, 109, 67, 0.4);
      border-radius: 14px;
      text-align: center;
      color: #6E5330;
      font-size: 13.5px;
      font-weight: 700;
    }
    .rc-search-highlight {
      outline: 2.5px solid #B58F53 !important;
      background-color: #FFF6E0 !important;
      box-shadow: 0 0 0 5px rgba(181, 143, 83, 0.28) !important;
      transition: background-color 0.3s ease, box-shadow 0.3s ease;
    }
    @media (max-width: 768px) {
      .rc-history-search-wrap {
        max-width: 100%;
        flex: 1 1 100%;
      }
      .rc-pagination-bar {
        justify-content: center;
        text-align: center;
        padding: 10px 12px;
      }
    }

    .clay-settings-dropdown {
      z-index: 1050 !important;
      pointer-events: auto !important;
    }

    .settings-dropdown-item {
      position: relative;
      z-index: 1051 !important;
      pointer-events: auto !important;
      cursor: pointer !important;
    }

    .subview-tab-btn {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 10px 20px;
      border-radius: 12px;
      font-size: 13.5px;
      font-weight: 700;
      cursor: pointer;
      transition: all 0.2s ease;
    }
    .subview-tab-btn.active .clay-badge {
      background: rgba(255, 255, 255, 0.25) !important;
      color: #ffffff !important;
    }

    /* Animated Maintenance Details Modal (Fade-In & Scale-Up Transition) */
    #ticketDetailsModal {
      display: flex !important;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.6);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
      z-index: 10000;
      align-items: center;
      justify-content: center;
      padding: 20px;
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transition: opacity 0.24s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.24s ease;
    }
    #ticketDetailsModal.open,
    #ticketDetailsModal.active {
      opacity: 1;
      visibility: visible;
      pointer-events: auto;
    }
    #ticketDetailsModal .ticket-details-modal-box {
      width: 100%;
      max-width: 680px;
      max-height: 90vh;
      overflow-y: auto;
      background: var(--clay-card-bg, #ffffff);
      border-radius: var(--radius-xl, 20px);
      box-shadow: 0 20px 50px -10px rgba(79, 70, 229, 0.3), 0 10px 25px -5px rgba(15, 23, 42, 0.15);
      border: 1.5px solid rgba(166, 180, 204, 0.35);
      padding: 28px;
      transform: scale(0.92) translateY(14px);
      opacity: 0;
      transition: transform 0.26s cubic-bezier(0.34, 1.56, 0.64, 1), opacity 0.22s ease;
    }
    #ticketDetailsModal.open .ticket-details-modal-box,
    #ticketDetailsModal.active .ticket-details-modal-box {
      transform: scale(1) translateY(0);
      opacity: 1;
    }

    /* High Z-Index for Archived Tenant Modal to overlay sidebar and navbar */
    #archivedTenantModal,
    .modal-backdrop#archivedTenantModal {
      z-index: 99999 !important;
      position: fixed !important;
      inset: 0 !important;
    }

    /* Animated Archived Tenant Details Modal (Fade-In & Scale-Up Transition) */
    #archivedTenantDetailsModal {
      display: flex !important;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.6);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
      z-index: 10000;
      align-items: center;
      justify-content: center;
      padding: 20px;
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transition: opacity 0.24s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.24s ease;
    }
    #archivedTenantDetailsModal.open,
    #archivedTenantDetailsModal.active {
      opacity: 1;
      visibility: visible;
      pointer-events: auto;
    }
    #archivedTenantDetailsModal .archived-modal-box {
      width: 100%;
      max-width: 860px;
      max-height: 90vh;
      overflow-y: auto;
      background: var(--clay-card-bg, #ffffff);
      border-radius: var(--radius-xl, 20px);
      box-shadow: 0 20px 50px -10px rgba(79, 70, 229, 0.3), 0 10px 25px -5px rgba(15, 23, 42, 0.15);
      border: 1.5px solid rgba(166, 180, 204, 0.35);
      padding: 28px;
      transform: scale(0.92) translateY(14px);
      opacity: 0;
      transition: transform 0.26s cubic-bezier(0.34, 1.56, 0.64, 1), opacity 0.22s ease;
    }
    #archivedTenantDetailsModal.open .archived-modal-box,
    #archivedTenantDetailsModal.active .archived-modal-box {
      transform: scale(1) translateY(0);
      opacity: 1;
    }

    /* Animated Owner Password Confirmation Modal for Tenant Deletion */
    #ownerDeleteConfirmModal {
      display: flex !important;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.65);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
      z-index: 10050;
      align-items: center;
      justify-content: center;
      padding: 20px;
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transition: opacity 0.22s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.22s ease;
    }
    #ownerDeleteConfirmModal.open,
    #ownerDeleteConfirmModal.active {
      opacity: 1;
      visibility: visible;
      pointer-events: auto;
    }
    #ownerDeleteConfirmModal .owner-delete-modal-box {
      width: 100%;
      max-width: 480px;
      background: var(--clay-card-bg, #ffffff);
      border-radius: var(--radius-xl, 20px);
      box-shadow: 0 24px 55px -12px rgba(225, 29, 72, 0.28), 0 10px 25px -5px rgba(15, 23, 42, 0.2);
      border: 1.5px solid rgba(254, 205, 211, 0.9);
      padding: 26px;
      transform: scale(0.92) translateY(14px);
      opacity: 0;
      transition: transform 0.24s cubic-bezier(0.34, 1.56, 0.64, 1), opacity 0.2s ease;
    }
    #ownerDeleteConfirmModal.open .owner-delete-modal-box,
    #ownerDeleteConfirmModal.active .owner-delete-modal-box {
      transform: scale(1) translateY(0);
      opacity: 1;
    }

    /* Animated Move-Out Confirmation & Settlement Audit Modal */
    #moveOutConfirmModal {
      display: flex !important;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.62);
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
      z-index: 10045;
      align-items: center;
      justify-content: center;
      padding: 20px;
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
      transition: opacity 0.22s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.22s ease;
    }
    #moveOutConfirmModal.open,
    #moveOutConfirmModal.active {
      opacity: 1;
      visibility: visible;
      pointer-events: auto;
    }
    #moveOutConfirmModal .moveout-modal-box {
      width: 100%;
      max-width: 580px;
      max-height: 90vh;
      overflow-y: auto;
      background: var(--clay-card-bg, #fffdf8);
      border-radius: var(--radius-xl, 20px);
      box-shadow: 0 24px 55px -12px rgba(86, 56, 14, 0.28), 0 10px 25px -5px rgba(15, 23, 42, 0.22);
      border: 1.5px solid rgba(181, 143, 83, 0.45);
      padding: 26px;
      transform: scale(0.92) translateY(14px);
      opacity: 0;
      transition: transform 0.24s cubic-bezier(0.34, 1.56, 0.64, 1), opacity 0.2s ease;
    }
    #moveOutConfirmModal.open .moveout-modal-box,
    #moveOutConfirmModal.active .moveout-modal-box {
      transform: scale(1) translateY(0);
      opacity: 1;
    }
    .moveout-audit-grid {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 10px;
      margin-bottom: 12px;
    }
    @media (max-width: 600px) {
      .moveout-audit-grid {
        grid-template-columns: 1fr;
      }
      #archivedTenantDetailsModal .archived-info-grid {
        grid-template-columns: 1fr !important;
      }
    }

    /* =========================================================================
       NEW RESIDENT REGISTRATION FORM MODAL (Matched to Reference Design)
       ========================================================================= */
    #addTenantModal .resident-reg-modal {
      max-width: 560px;
      width: 100%;
      max-height: 92vh;
      overflow-y: auto;
      background: #ffffff;
      border: 2px solid #8c6d46;
      border-radius: 14px;
      padding: 30px 28px 26px;
      box-shadow: 0 24px 55px -12px rgba(43, 30, 12, 0.28);
      position: relative;
      color: #1c140d;
    }
    #addTenantModal .resident-reg-close {
      position: absolute;
      top: 14px;
      right: 14px;
      z-index: 50;
      cursor: pointer;
    }
    #addTenantModal .resident-reg-header {
      text-align: center;
      margin-bottom: 10px;
    }
    #addTenantModal .resident-reg-title {
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 21px;
      font-weight: 800;
      line-height: 1.25;
      letter-spacing: 0.03em;
      color: #1c140d;
      text-transform: uppercase;
      margin: 0;
    }
    #addTenantModal .resident-reg-unit-bar {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      margin-top: 8px;
      flex-wrap: wrap;
    }
    #addTenantModal .resident-reg-unit-label {
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 12.5px;
      font-weight: 600;
      color: #5c4324;
    }
    #addTenantModal .resident-reg-unit-select {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 12px;
      font-weight: 600;
      color: #2b2116;
      background: #f5efe6;
      border: 1px solid #8c6d46;
      border-radius: 9999px;
      padding: 4px 12px;
      outline: none;
      cursor: pointer;
    }
    #addTenantModal .resident-reg-divider {
      border: none;
      border-top: 1.5px solid #8c704c;
      margin: 14px 0 20px;
    }
    #addTenantModal .resident-reg-divider-mid {
      border: none;
      border-top: 1.5px solid #8c704c;
      margin: 22px 0 20px;
    }
    #addTenantModal .resident-reg-row-3 {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 14px;
      margin-bottom: 16px;
    }
    #addTenantModal .resident-reg-row-2 {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 18px;
      margin-bottom: 16px;
    }
    #addTenantModal .resident-reg-field {
      min-width: 0;
    }
    #addTenantModal .resident-reg-label {
      display: block;
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 14.5px;
      font-weight: 500;
      color: #1f170f;
      margin-bottom: 6px;
    }
    #addTenantModal .resident-reg-pill-input {
      width: 100%;
      height: 38px;
      padding: 6px 14px;
      border-radius: 9999px;
      background: #e8e0d5;
      border: 1.2px solid #2b2116;
      box-shadow: 0 3px 6px rgba(0, 0, 0, 0.14);
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 13px;
      color: #1c140d;
      outline: none;
      transition: border-color 0.18s ease, box-shadow 0.18s ease, background-color 0.18s ease;
    }
    #addTenantModal .resident-reg-pill-input:focus {
      border-color: #7c521b;
      background: #efe9e0;
      box-shadow: 0 0 0 3px rgba(150, 97, 28, 0.18), 0 3px 6px rgba(0, 0, 0, 0.14);
    }
    #addTenantModal input[type="date"].resident-reg-date-input::-webkit-calendar-picker-indicator {
      cursor: pointer;
      opacity: 0.78;
    }
    #addTenantModal .resident-reg-box {
      background: #e8e0d5;
      border-radius: 18px;
      border: 1.2px solid #2b2116;
      box-shadow: 0 3px 7px rgba(0, 0, 0, 0.14);
      padding: 14px 20px 18px;
      margin-bottom: 18px;
    }
    #addTenantModal .resident-reg-box-title {
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 15.5px;
      font-weight: 500;
      color: #1f170f;
      margin: 0 0 10px 0;
      text-align: left;
    }
    #addTenantModal .resident-reg-occupant-grid {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 16px;
      align-items: end;
    }
    #addTenantModal .resident-reg-emergency-row {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 16px;
    }
    #addTenantModal .resident-reg-sub-label {
      display: block;
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 11.5px;
      font-weight: 500;
      color: #1f170f;
      margin-bottom: 5px;
    }
    #addTenantModal .resident-reg-rect-input {
      width: 100%;
      height: 34px;
      padding: 5px 10px;
      border-radius: 7px;
      background: #ffffff;
      border: 1.2px solid #2b2116;
      box-shadow: 0 2px 5px rgba(0, 0, 0, 0.12);
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 13px;
      color: #1c140d;
      outline: none;
      transition: border-color 0.18s ease, box-shadow 0.18s ease;
    }
    #addTenantModal .resident-reg-rect-input:focus {
      border-color: #7c521b;
      box-shadow: 0 0 0 3px rgba(150, 97, 28, 0.18), 0 2px 5px rgba(0, 0, 0, 0.12);
    }
    #addTenantModal select.resident-reg-rect-input {
      cursor: pointer;
    }
    #addTenantModal .resident-reg-num-input {
      text-align: center;
      font-weight: 600;
    }
    #addTenantModal .resident-reg-total-wrap {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: flex-end;
    }
    #addTenantModal .resident-reg-total-input {
      width: 100%;
      height: 32px;
      background: transparent;
      border: none;
      border-bottom: 1.5px solid #1c140d;
      border-radius: 0;
      text-align: center;
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 15px;
      font-weight: 700;
      color: #1c140d;
      outline: none;
      cursor: default;
    }
    #addTenantModal .resident-reg-submit-row {
      display: flex;
      justify-content: center;
      margin-top: 20px;
    }
    #addTenantModal .resident-reg-submit-btn {
      min-width: 225px;
      padding: 10px 38px;
      border-radius: 9999px;
      background: #96611c;
      border: 1.2px solid #2b2116;
      box-shadow: 0 3px 7px rgba(0, 0, 0, 0.18);
      color: #1c1206;
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 14px;
      font-weight: 600;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      cursor: pointer;
      transition: transform 0.16s ease, background-color 0.16s ease, box-shadow 0.16s ease;
    }
    #addTenantModal .resident-reg-submit-btn:hover:not(:disabled) {
      background: #845315;
      transform: translateY(-1px);
      box-shadow: 0 5px 12px rgba(0, 0, 0, 0.22);
    }
    #addTenantModal .resident-reg-submit-btn:disabled {
      opacity: 0.7;
      cursor: not-allowed;
    }
    #addTenantModal .resident-reg-box-desc {
      margin: -4px 0 12px;
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 12px;
      line-height: 1.45;
      color: #54412e;
    }
    #addTenantModal .resident-reg-space-list {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 10px;
    }
    #addTenantModal .resident-reg-space-item {
      display: flex;
      align-items: center;
      gap: 7px;
      padding: 9px 10px;
      min-width: 0;
      box-sizing: border-box;
      border-radius: 7px;
      background: #ffffff;
      border: 1.2px solid #2b2116;
      box-shadow: 0 2px 5px rgba(0, 0, 0, 0.12);
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 12.5px;
      font-weight: 600;
      color: #1c140d;
      cursor: pointer;
      user-select: none;
      transition: border-color 0.18s ease, background-color 0.18s ease, box-shadow 0.18s ease;
    }
    #addTenantModal .resident-reg-space-item:hover:not(.is-occupied) {
      border-color: #7c521b;
      background: #fffcf7;
    }
    #addTenantModal .resident-reg-space-item:has(input:checked):not(.is-occupied) {
      border-color: #7c521b;
      background: #fdf6ea;
      box-shadow: 0 0 0 2px rgba(150, 97, 28, 0.16), 0 2px 5px rgba(0, 0, 0, 0.12);
    }
    #addTenantModal .resident-reg-space-item.is-occupied {
      background: #e5dfd6;
      border-color: #9e9384;
      color: #78716c;
      opacity: 0.78;
      cursor: not-allowed;
      box-shadow: none;
    }
    #addTenantModal .resident-reg-space-checkbox {
      width: 16px;
      height: 16px;
      margin: 0;
      flex-shrink: 0;
      accent-color: #96611c;
      cursor: inherit;
    }
    #addTenantModal .resident-reg-space-text {
      flex: 1;
      min-width: 0;
      line-height: 1.25;
      overflow-wrap: break-word;
    }
    #addTenantModal .resident-reg-occupied-tag {
      margin-left: auto;
      flex-shrink: 0;
      padding: 2px 6px;
      border-radius: 9999px;
      background: #d6ccc0;
      color: #4f463c;
      font-size: 9.5px;
      font-weight: 700;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      white-space: nowrap;
    }
    #addTenantModal .resident-reg-space-summary {
      display: flex;
      align-items: baseline;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 8px 16px;
      margin-top: 12px;
      padding-top: 10px;
      border-top: 1px dashed rgba(43, 33, 22, 0.28);
    }
    #addTenantModal .resident-reg-total-rent-preview {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 12.5px;
      font-weight: 600;
      color: #4b3926;
    }
    #addTenantModal .resident-reg-additional-rent {
      margin-left: auto;
      text-align: right;
      font-family: 'Playfair Display', Georgia, 'Times New Roman', serif;
      font-size: 14px;
      font-weight: 700;
      color: #1c140d;
    }
    /* Archived Tenants Redesign - Global Theme Container & Main Actions */
    .archived-tenants-beige-container {
      background: #e8e0d5;
      border-radius: 18px;
      border: 1.2px solid #2b2116;
      box-shadow: 0 4px 14px rgba(43, 33, 22, 0.14);
      padding: 22px 24px 26px;
      margin-top: 8px;
    }
    .archived-main-action-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      padding: 8px 18px;
      border-radius: 9999px;
      background: #96611c;
      border: 1.2px solid #2b2116;
      box-shadow: 0 2px 5px rgba(0, 0, 0, 0.14);
      color: #1c1206 !important;
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      transition: transform 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
      text-decoration: none;
      white-space: nowrap;
    }
    .archived-main-action-btn:hover {
      background: #845315;
      transform: translateY(-1px);
      box-shadow: 0 4px 8px rgba(0, 0, 0, 0.18);
    }
    .archived-main-action-btn.archived-btn-sm {
      padding: 5px 12px;
      font-size: 12px;
    }
    .archived-table-wrapper {
      background: #ffffff;
      border-radius: 12px;
      border: 1.2px solid #2b2116;
      overflow: hidden;
      box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
    }
    .archived-tenant-row {
      cursor: pointer;
      transition: background-color 0.15s ease;
    }
    .archived-tenant-row:hover {
      background-color: rgba(232, 216, 176, 0.5) !important;
    }
    #directoryArchivedView .archived-header-bar {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 12px;
      margin-bottom: 16px;
    }
    #directoryArchivedView .archived-title-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 10px;
    }
    #directoryArchivedView .archived-toolbar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 10px;
      width: 100%;
    }
    #directoryArchivedView .archived-search-wrap {
      position: relative;
      flex: 1 1 240px;
      min-width: 200px;
      max-width: 100%;
    }
    #directoryArchivedView .archived-search-input {
      width: 100%;
      box-sizing: border-box;
      height: 38px;
      padding: 8px 12px 8px 36px;
      font-size: 13px;
      font-weight: 600;
      color: #1f170f;
      background: #FFFDF8;
      border: 1.2px solid #2b2116;
      border-radius: 8px;
      outline: none;
      transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }
    #directoryArchivedView .archived-search-input:focus {
      border-color: #8C6D43;
      box-shadow: 0 0 0 3px rgba(181, 143, 83, 0.22);
    }
    #directoryArchivedView .archived-filter-select {
      box-sizing: border-box;
      height: 38px;
      padding: 7px 12px;
      font-size: 13px;
      font-weight: 600;
      color: #1f170f;
      background: #FFFDF8;
      border: 1.2px solid #2b2116;
      border-radius: 8px;
      cursor: pointer;
      outline: none;
      flex: 0 1 auto;
      min-width: 140px;
      max-width: 100%;
      transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }
    #directoryArchivedView .archived-filter-select:focus {
      border-color: #8C6D43;
      box-shadow: 0 0 0 3px rgba(181, 143, 83, 0.22);
    }
    @media (max-width: 768px) {
      #directoryArchivedView .archived-tenants-beige-container {
        padding: 16px 14px 20px;
      }
      #directoryArchivedView .archived-search-wrap {
        flex: 1 1 100%;
        min-width: 0;
      }
      #directoryArchivedView .archived-filter-select {
        flex: 1 1 140px;
        min-width: 0;
      }
      #directoryArchivedView .archived-main-action-btn {
        flex: 0 0 auto;
      }
    }
    @media (max-width: 560px) {
      #addTenantModal .resident-reg-modal {
        padding: 24px 16px 22px;
      }
      #addTenantModal .resident-reg-row-3,
      #addTenantModal .resident-reg-row-2,
      #addTenantModal .resident-reg-occupant-grid,
      #addTenantModal .resident-reg-space-list,
      #addTenantModal .resident-reg-emergency-row {
        grid-template-columns: 1fr;
        gap: 12px;
      }
      #addTenantModal .resident-reg-additional-rent {
        margin-left: 0;
      }
    }
  </style>
</head>
<body class="admin-warm-theme">

  <?php
  // Shared RBAC-Protected Sidebar Component (Landlord/Owner Context Only)
  $sidebarConfig = [
      'portal' => 'landlord',
      'active_tickets_count' => count($activeTickets),
      'pending_reports_count' => count($pendingReports),
      'pending_payments_count' => $pendingReviewCount,
  ];
  require __DIR__ . '/includes/sidebar.php';
  ?>

    <!-- ===================================================================
         MAIN WORKSPACE AREA
         =================================================================== -->
    <main class="main-content">

      <!-- =================================================================
           STICKY TOP NAVIGATION BAR (Centered Search + Bell + Owner Profile)
           ================================================================= -->
      <header class="top-nav-bar">
        <div class="top-nav-left-slot">
          <button type="button" class="mobile-menu-trigger" onclick="toggleSidebar()" aria-label="Open Navigation Menu" title="Open Menu">
            <i data-lucide="menu" class="w-5 h-5 pointer-events-none" style="pointer-events: none;" aria-hidden="true"></i>
          </button>
          <span class="mobile-brand-chip">TaraRent</span>
        </div>

        <!-- Centered Search Bar -->
        <div class="top-nav-search-wrap">
          <div class="top-search-box">
            <span class="top-search-icon" aria-hidden="true">
              <i data-lucide="search" style="width: 16px; height: 16px;"></i>
            </span>
            <input type="search"
                   id="ownerGlobalSearchInput"
                   autocomplete="off"
                   placeholder="Search tenants, units, tickets, payments..."
                   aria-label="Search owner dashboard">
            <button type="button"
                    id="ownerGlobalSearchClear"
                    class="top-search-clear-btn"
                    onclick="clearGlobalOwnerSearch()"
                    aria-label="Clear search"
                    title="Clear search"><i data-lucide="x" class="w-3.5 h-3.5" aria-hidden="true"></i></button>
          </div>
          <div id="globalSearchDropdown" class="global-search-dropdown" role="listbox" aria-label="Search Results"></div>
        </div>

        <!-- Right Controls: Notification Bell + Owner Profile & Name -->
        <div class="top-nav-right">
          <!-- Notification Bell Trigger and Dropdown Panel -->
          <div class="header-notification-container" style="position: relative; z-index: 1250;">
            <style>
              .top-nav-bar:has(#notificationDropdown.show) { z-index: 1250 !important; }
              #headerNotificationBtn {
                position: relative !important;
                z-index: 1255 !important;
                cursor: pointer !important;
                pointer-events: auto !important;
                touch-action: manipulation;
              }
              #headerNotificationBtn i,
              #headerNotificationBtn svg,
              #headerNotificationBtn .notification-badge {
                pointer-events: none !important;
                cursor: pointer !important;
              }
              #notificationDropdown.notification-dropdown-panel {
                z-index: 1260 !important;
                pointer-events: auto !important;
              }
              #notificationDropdown.notification-dropdown-panel.show {
                display: flex !important;
                flex-direction: column;
              }
            </style>
            <button type="button"
                    class="header-notification-btn"
                    id="headerNotificationBtn"
                    onclick="toggleNotificationPanel(event)"
                    title="Notifications"
                    aria-label="Notifications"
                    aria-haspopup="true"
                    aria-expanded="false"
                    aria-controls="notificationDropdown">
              <i data-lucide="bell" aria-hidden="true"></i>
              <span class="notification-badge" id="notificationBadge" style="display: none;">0</span>
            </button>

            <!-- Notification Dropdown Panel -->
            <div class="clay-settings-dropdown notification-dropdown-panel" id="notificationDropdown" role="region" aria-label="Notifications">
              <div class="notification-panel-header">
                <div class="notification-title-group" style="display: flex; align-items: center; gap: 8px;">
                  <h3 class="notification-heading">Notifications</h3>
                  <span class="notification-counter-pill" id="notificationUnreadPill" style="display: none;">0 new</span>
                </div>
                <button type="button" class="notification-mark-all-btn" id="btnMarkAllRead" onclick="markAllNotificationsAsRead(event)">
                  Mark all as read
                </button>
              </div>

              <div class="notification-items-scroll" id="notificationListContainer">
                <div class="notification-empty-state" id="notificationEmptyFallback">
                  <div class="empty-icon"><i data-lucide="bell-off" aria-hidden="true"></i></div>
                  <h4>No Notifications Yet</h4>
                  <p>You're all caught up! No new notifications at this time.</p>
                </div>
              </div>
            </div>
          </div>

          <!-- Owner Profile Trigger (Avatar/Initial + Owner Name Beside Profile) -->
          <div class="sidebar-settings-container header-settings-container" style="position: relative;">
            <div class="header-owner-trigger" id="headerProfileTrigger" onclick="toggleSettingsMenu(event)" role="button" tabindex="0" title="Account &amp; Settings" aria-label="Owner Account Menu">
              <div class="header-avatar-badge" id="headerAvatarBadge">
                <?php if (!empty($userAvatarUrl)): ?>
                  <img src="<?= $userAvatarUrl ?>" alt="<?= htmlspecialchars($displayHeaderName) ?>" class="header-avatar-img">
                <?php else: ?>
                  <span class="header-avatar-initial"><?= htmlspecialchars($userInitial) ?></span>
                <?php endif; ?>
              </div>
              <div class="header-owner-meta">
                <span class="header-owner-name" id="headerUserName"><?= htmlspecialchars($displayHeaderName) ?></span>
                <span class="header-owner-role" style="display: inline-flex; align-items: center; gap: 4px;"><i data-lucide="circle-user" class="w-3.5 h-3.5" aria-hidden="true"></i>Owner</span>
              </div>
            </div>

            <!-- Preserved Profile Dropdown Menu -->
            <div class="clay-settings-dropdown fb-profile-dropdown" id="settingsDropdown">
              <div class="fb-profile-card">
                <div class="fb-profile-main-row fb-profile-display-only">
                  <div class="fb-profile-avatar-circle">
                    <?php if (!empty($userAvatarUrl)): ?>
                      <img src="<?= $userAvatarUrl ?>" alt="<?= htmlspecialchars($displayHeaderName) ?>">
                    <?php else: ?>
                      <span><?= htmlspecialchars($userInitial) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="fb-profile-main-info">
                    <span class="fb-profile-name" id="profileDropdownName"><?= htmlspecialchars($displayHeaderName) ?></span>
                  </div>
                </div>
              </div>

              <div class="fb-actions-group">
                <a href="settings.php" class="fb-dropdown-action-item cursor-pointer hover:bg-gray-200 hover:text-blue-600 transition-colors duration-150" id="settingsToggleBtn" onclick="openProfileView('accountInfo'); return false;" role="button" title="Settings &amp; privacy">
                  <div class="fb-action-icon-circle">
                    <i data-lucide="settings" style="width: 18px; height: 18px;"></i>
                  </div>
                  <span class="fb-action-label">Settings &amp; privacy</span>
                  <span class="fb-action-arrow">
                    <i data-lucide="chevron-right" style="width: 16px; height: 16px;"></i>
                  </span>
                </a>

                <a href="logout.php" class="fb-dropdown-action-item fb-action-item-danger" title="Sign Out">
                  <div class="fb-action-icon-circle">
                    <i data-lucide="log-out" style="width: 18px; height: 18px;"></i>
                  </div>
                  <span class="fb-action-label">Sign Out</span>
                  <span class="fb-action-arrow">
                    <i data-lucide="chevron-right" style="width: 16px; height: 16px;"></i>
                  </span>
                </a>
              </div>
            </div>
          </div>
        </div>
      </header>

      <!-- Uniform Content Wrapper Shared Across All Owner Modules -->
      <div class="admin-content-container">

      <!-- SECTION 1: OWNER DASHBOARD & BUSINESS ANALYTICS (60-30-10 CLAYMORPHIC THEME) -->
      <section id="sectionAnalytics" class="app-view-section active-section">

        <?php
          $currentMonthPrefix = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m');
          $thisMonthCollectedStmt = $pdo->prepare("
              SELECT COALESCE(SUM(CASE WHEN COALESCE(amount_paid, 0) > 0 THEN amount_paid ELSE COALESCE(amount_due, 0) END), 0)
              FROM payments
              WHERE status = 'approved'
                AND billing_cycle IS NOT NULL
                AND TO_CHAR(billing_cycle::date, 'YYYY-MM') = :ym
          ");
          $thisMonthCollectedStmt->execute([':ym' => $currentMonthPrefix]);
          $thisMonthCollectedInit = (float)($thisMonthCollectedStmt->fetchColumn() ?: 0.0);
          $totalUnitsCountInit = count($units);
          $activeTicketsCountInit = count($activeTickets);
        ?>

        <style>
          /* Scoped 60-30-10 Warm Claymorphic Owner & BA Styles (#sectionAnalytics only) */
          #sectionAnalytics .owner-welcome-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px 24px;
            margin-bottom: 18px;
          }
          body.admin-warm-theme .dashboard-header-bar {
            align-items: center;
            margin-bottom: 18px;
          }
          #sectionAnalytics .owner-welcome-title {
            margin: 0;
            font-size: clamp(1.45rem, 2.2vw, 1.9rem);
            font-weight: 800;
            color: #4A3728;
            letter-spacing: -0.02em;
          }
          #sectionAnalytics .owner-welcome-sub {
            margin: 4px 0 0 0;
            font-size: 13.5px;
            font-weight: 500;
            color: #8C6D43;
          }
          #sectionAnalytics .owner-live-clock {
            font-size: 13px;
            font-weight: 700;
            color: #7A5C38;
            background: #F5F0E6;
            border: 1px solid rgba(140, 109, 67, 0.3);
            border-radius: 10px;
            padding: 7px 14px;
            white-space: nowrap;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.7);
          }

          /* Pillar 4: Recommended Actions for Today Banner */
          #sectionAnalytics .ba-insights-banner {
            background: linear-gradient(145deg, #F5F0E6 0%, #E8D8B0 100%);
            border: 1.5px solid rgba(140, 109, 67, 0.36);
            border-radius: 22px;
            box-shadow: 0 14px 28px -8px rgba(74, 55, 40, 0.22), inset 0 1px 0 rgba(255, 255, 255, 0.78);
            padding: 20px 24px;
            margin-bottom: 24px;
          }
          #sectionAnalytics .ba-insights-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 14px;
          }
          #sectionAnalytics .ba-insights-title-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
          }
          #sectionAnalytics .ba-insights-icon {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: #4A3728;
            color: #F5F0E6;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 6px 14px rgba(74, 55, 40, 0.25);
            flex-shrink: 0;
          }
          #sectionAnalytics .ba-insights-title {
            margin: 0;
            font-size: 17px;
            font-weight: 800;
            color: #4A3728;
          }
          #sectionAnalytics .ba-insights-sub {
            margin: 2px 0 0 0;
            font-size: 12.5px;
            font-weight: 600;
            color: #8C6D43;
          }
          #sectionAnalytics .ba-pillar-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 13px;
            border-radius: 9999px;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.03em;
            background: #4A3728;
            color: #F5F0E6;
          }
          #sectionAnalytics .ba-insights-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
            gap: 14px;
          }
          #sectionAnalytics .ba-insight-item {
            background: rgba(245, 240, 230, 0.94);
            border: 1px solid rgba(140, 109, 67, 0.28);
            border-left: 5px solid #8C6D43;
            border-radius: 14px;
            padding: 14px 16px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 10px;
            box-shadow: 0 6px 14px -4px rgba(74, 55, 40, 0.14);
            transition: transform 0.16s ease;
          }
          #sectionAnalytics .ba-insight-item:hover {
            transform: translateY(-2px);
          }
          #sectionAnalytics .ba-insight-item.sev-urgent {
            border-left-color: #4A3728;
          }
          #sectionAnalytics .ba-insight-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
          }
          #sectionAnalytics .ba-insight-badge {
            font-size: 10.5px;
            font-weight: 800;
            padding: 3px 9px;
            border-radius: 9999px;
            background: #E8D8B0;
            color: #4A3728;
          }
          #sectionAnalytics .ba-insight-item.sev-urgent .ba-insight-badge {
            background: #4A3728;
            color: #F5F0E6;
          }
          #sectionAnalytics .ba-insight-metric {
            font-size: 11.5px;
            font-weight: 800;
            color: #8C6D43;
          }
          #sectionAnalytics .ba-insight-item h4 {
            margin: 6px 0 4px 0;
            font-size: 13.5px;
            font-weight: 800;
            color: #4A3728;
            line-height: 1.3;
          }
          #sectionAnalytics .ba-insight-item p {
            margin: 0;
            font-size: 12.2px;
            font-weight: 500;
            color: #6E5330;
            line-height: 1.42;
          }
          #sectionAnalytics .ba-insight-action-btn {
            align-self: flex-start;
            background: #B89B72;
            color: #F5F0E6;
            border: 1px solid #8C6D43;
            border-radius: 10px;
            padding: 6px 12px;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: background 0.16s ease;
          }
          #sectionAnalytics .ba-insight-action-btn:hover {
            background: #4A3728;
          }

          /* Clickable Priority KPI Cards */
          #sectionAnalytics .kpi-card.clickable-kpi {
            cursor: pointer;
            position: relative;
            justify-content: space-between;
          }
          #sectionAnalytics .kpi-card-top-row {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 8px;
          }
          #sectionAnalytics .kpi-pill-tag {
            font-size: 10.5px;
            font-weight: 800;
            padding: 3px 10px;
            border-radius: 9999px;
            background: rgba(245, 240, 230, 0.88);
            color: #4A3728;
            border: 1px solid rgba(140, 109, 67, 0.25);
          }
          #sectionAnalytics .kpi-pill-tag.accent {
            background: #4A3728;
            color: #F5F0E6;
          }
          #sectionAnalytics .kpi-action-hint {
            margin-top: 10px;
            font-size: 11.5px;
            font-weight: 800;
            color: #4A3728;
            display: inline-flex;
            align-items: center;
            gap: 5px;
          }

          /* Pillar 1: Descriptive BA Metrics Strip */
          #sectionAnalytics .ba-descriptive-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px;
            margin-bottom: 28px;
          }
          #sectionAnalytics .ba-metric-card {
            background: linear-gradient(160deg, #F5F0E6 0%, #E8D8B0 100%);
            border: 1px solid rgba(140, 109, 67, 0.28);
            border-radius: 20px;
            box-shadow: 0 12px 24px -8px rgba(74, 55, 40, 0.22), inset 0 1px 0 rgba(255, 255, 255, 0.72);
            padding: 20px 22px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 8px;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
          }
          #sectionAnalytics .ba-metric-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 16px 28px -8px rgba(74, 55, 40, 0.28);
          }
          #sectionAnalytics .ba-metric-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
          }
          #sectionAnalytics .ba-metric-title {
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 0.02em;
            color: #4A3728;
          }
          #sectionAnalytics .ba-status-chip {
            font-size: 10.5px;
            font-weight: 800;
            padding: 3px 10px;
            border-radius: 9999px;
            background: rgba(184, 155, 114, 0.28);
            color: #4A3728;
            border: 1px solid rgba(140, 109, 67, 0.25);
          }
          #sectionAnalytics .ba-status-chip.accent {
            background: #4A3728;
            color: #F5F0E6;
          }
          #sectionAnalytics .ba-metric-val {
            font-size: clamp(1.5rem, 2.2vw, 2rem);
            font-weight: 800;
            color: #4A3728;
            letter-spacing: -0.025em;
            line-height: 1.1;
          }
          #sectionAnalytics .ba-metric-sub {
            font-size: 12px;
            font-weight: 600;
            color: #8C6D43;
            line-height: 1.35;
          }

          /* Pillar 2 & 3 Two-Column Grids */
          #sectionAnalytics .ba-two-col-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 24px;
            margin-bottom: 28px;
            align-items: stretch;
          }
          #sectionAnalytics .ba-two-col-grid > * {
            min-width: 0;
          }
          #sectionAnalytics .ba-card {
            background: #F5F0E6;
            border: 1.5px solid rgba(140, 109, 67, 0.3);
            border-radius: 24px;
            box-shadow: 0 14px 28px -8px rgba(74, 55, 40, 0.2), inset 0 1px 0 rgba(255, 255, 255, 0.7);
            padding: 24px;
            display: flex;
            flex-direction: column;
            gap: 16px;
            box-sizing: border-box;
            transition: gap 0.32s cubic-bezier(0.4, 0, 0.2, 1);
          }
          #sectionAnalytics .ba-card-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            flex-wrap: nowrap;
            gap: 12px;
            box-sizing: border-box;
          }
          #sectionAnalytics .ba-card-head > div:first-child {
            min-width: 0;
            flex: 1;
          }
          #sectionAnalytics .ba-card-head-actions {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
            margin-left: auto;
          }
          #sectionAnalytics .ba-chart-toggle-btn {
            width: 32px;
            height: 32px;
            border-radius: 9999px;
            border: 1px solid rgba(140, 109, 67, 0.34);
            background: rgba(255, 253, 249, 0.92);
            color: #4A3728;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            flex-shrink: 0;
            box-shadow: 0 2px 6px rgba(74, 55, 40, 0.12);
            transition: background-color 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease, transform 0.16s ease;
          }
          #sectionAnalytics .ba-chart-toggle-btn:hover {
            background: #E8D8B0;
            border-color: #8C6D43;
            color: #3E2723;
            box-shadow: 0 4px 10px rgba(74, 55, 40, 0.2);
          }
          #sectionAnalytics .ba-chart-toggle-btn .ba-toggle-chevron {
            width: 17px;
            height: 17px;
            transition: transform 0.3s ease;
            pointer-events: none;
          }
          #sectionAnalytics .ba-card.is-collapsed {
            gap: 0;
            align-self: start;
          }
          #sectionAnalytics .ba-card.is-collapsed .ba-chart-toggle-btn .ba-toggle-chevron {
            transform: rotate(180deg);
          }
          #sectionAnalytics .ba-card-collapsible {
            flex: 1;
            display: grid;
            grid-template-rows: 1fr;
            opacity: 1;
            pointer-events: auto;
            transition: grid-template-rows 0.32s cubic-bezier(0.4, 0, 0.2, 1), opacity 0.25s ease;
          }
          #sectionAnalytics .ba-card-collapsible-inner {
            overflow: hidden;
            min-height: 0;
            display: flex;
            flex-direction: column;
            gap: 16px;
          }
          #sectionAnalytics .ba-card-collapsible-inner .revenue-chart-stage {
            flex: 1 0 230px;
            min-height: 230px;
          }
          #sectionAnalytics .ba-card-collapsible-inner .ba-chart-box {
            flex: 1 0 210px;
            min-height: 210px;
          }
          #sectionAnalytics .ba-card.is-collapsed .ba-card-collapsible {
            flex: 0 0 auto;
            grid-template-rows: 0fr;
            opacity: 0;
            pointer-events: none;
          }
          #sectionAnalytics .ba-card-head > div:first-child {
            min-width: 0;
            flex: 1;
          }
          #sectionAnalytics .ba-card-title {
            margin: 0;
            font-size: 17px;
            font-weight: 800;
            color: #4A3728;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
          }
          #sectionAnalytics .ba-card-sub {
            margin: 3px 0 0 0;
            font-size: 12.5px;
            font-weight: 500;
            color: #8C6D43;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
          }
          @media (max-width: 640px) {
            #sectionAnalytics .ba-card-title,
            #sectionAnalytics .ba-card-sub {
              white-space: normal;
            }
          }
          #sectionAnalytics .ba-donut-stage {
            position: relative;
            width: 100%;
            height: 245px;
          }
          #sectionAnalytics .ba-donut-center {
            position: absolute;
            inset: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            pointer-events: none;
            text-align: center;
            padding: 0 40px;
          }
          #sectionAnalytics .ba-donut-center-value {
            font-size: clamp(14px, 1.35vw, 17px);
            font-weight: 900;
            color: #4A3728;
            line-height: 1.15;
            white-space: nowrap;
          }
          #sectionAnalytics .ba-donut-center-label {
            font-size: 11px;
            font-weight: 700;
            color: #8C6D43;
            margin-top: 2px;
          }
          #sectionAnalytics .ba-method-legend-list {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            justify-content: center;
          }
          #sectionAnalytics .ba-method-legend-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 10px;
            border-radius: 9999px;
            background: rgba(245, 240, 230, 0.92);
            border: 1px solid rgba(140, 109, 67, 0.24);
            font-size: 11.5px;
            font-weight: 700;
            color: #4A3728;
          }
          #sectionAnalytics .ba-method-swatch {
            width: 9px;
            height: 9px;
            border-radius: 9999px;
            flex-shrink: 0;
          }
          #sectionAnalytics .ba-aging-pills {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 8px;
          }
          @media (max-width: 640px) {
            #sectionAnalytics .ba-aging-pills {
              grid-template-columns: repeat(2, minmax(0, 1fr));
            }
          }
          #sectionAnalytics .ba-aging-pill {
            background: rgba(245, 240, 230, 0.88);
            border: 1px solid rgba(140, 109, 67, 0.22);
            border-radius: 12px;
            padding: 8px 9px;
            display: flex;
            flex-direction: column;
            gap: 2px;
          }
          #sectionAnalytics .ba-aging-pill.tier-minor {
            border-left: 3px solid #F59E0B;
          }
          #sectionAnalytics .ba-aging-pill.tier-moderate {
            border-left: 3px solid #EA580C;
          }
          #sectionAnalytics .ba-aging-pill.tier-serious {
            border-left: 3px solid #E11D48;
          }
          #sectionAnalytics .ba-aging-pill.tier-critical {
            border-left: 3px solid #991B1B;
          }
          #sectionAnalytics .ba-aging-pill-label {
            font-size: 10.5px;
            font-weight: 800;
            color: #8C6D43;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
          }
          #sectionAnalytics .ba-aging-pill-val {
            font-size: 12.5px;
            font-weight: 800;
            color: #4A3728;
            line-height: 1.15;
          }
          #sectionAnalytics .ba-aging-pill-meta {
            font-size: 10.5px;
            font-weight: 600;
            color: #8C6D43;
          }
          #sectionAnalytics .ba-chart-empty-overlay {
            position: absolute;
            inset: 0;
            display: none;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 16px;
            background: rgba(255, 253, 249, 0.88);
            border-radius: 14px;
            border: 1px dashed rgba(140, 109, 67, 0.35);
          }
          #sectionAnalytics .ba-chart-empty-overlay.is-visible {
            display: flex;
          }
          #sectionAnalytics .ba-chart-empty-title {
            font-size: 13.5px;
            font-weight: 800;
            color: #4A3728;
          }
          #sectionAnalytics .ba-chart-empty-sub {
            font-size: 12px;
            color: #8C6D43;
            margin-top: 3px;
            max-width: 280px;
          }

          /* Forecast Hero Strip */
          #sectionAnalytics .ba-forecast-hero {
            background: linear-gradient(135deg, #E8D8B0 0%, #B89B72 100%);
            border: 1px solid rgba(74, 55, 40, 0.22);
            border-radius: 16px;
            padding: 16px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.5);
          }
          #sectionAnalytics .ba-forecast-amount {
            font-size: 1.75rem;
            font-weight: 900;
            color: #4A3728;
            line-height: 1.1;
          }
          #sectionAnalytics .ba-forecast-breakdown {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
          }
          #sectionAnalytics .ba-mini-stat {
            background: rgba(245, 240, 230, 0.85);
            border: 1px solid rgba(140, 109, 67, 0.22);
            border-radius: 12px;
            padding: 10px 12px;
          }
          #sectionAnalytics .ba-mini-stat-label {
            font-size: 11px;
            font-weight: 700;
            color: #8C6D43;
            letter-spacing: 0.02em;
          }
          #sectionAnalytics .ba-mini-stat-val {
            font-size: 14px;
            font-weight: 800;
            color: #4A3728;
            margin-top: 2px;
          }
          #sectionAnalytics .ba-chart-box {
            position: relative;
            width: 100%;
            height: 210px;
            min-height: 210px;
            max-height: 240px;
          }

          /* Readable Tables (Risk & Pareto Breakdown) */
          #sectionAnalytics .ba-risk-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
          }
          #sectionAnalytics .ba-risk-pill {
            font-size: 11px;
            font-weight: 800;
            padding: 4px 11px;
            border-radius: 9999px;
            background: #E8D8B0;
            color: #4A3728;
            border: 1px solid rgba(140, 109, 67, 0.25);
          }
          #sectionAnalytics .ba-risk-pill.high {
            background: #4A3728;
            color: #F5F0E6;
          }
          #sectionAnalytics .ba-table-wrap {
            overflow-x: auto;
            border-radius: 14px;
            border: 1px solid rgba(140, 109, 67, 0.24);
            background: rgba(245, 240, 230, 0.72);
          }
          #sectionAnalytics .ba-data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.2px;
          }
          #sectionAnalytics .ba-data-table th {
            text-align: left;
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #4A3728;
            background: #E8D8B0;
            padding: 10px 11px;
            border-bottom: 1.5px solid rgba(140, 109, 67, 0.28);
            white-space: nowrap;
          }
          #sectionAnalytics .ba-data-table td {
            padding: 10px 11px;
            color: #4A3728;
            font-weight: 600;
            border-bottom: 1px solid rgba(140, 109, 67, 0.14);
            vertical-align: middle;
          }
          #sectionAnalytics .ba-risk-bar-track {
            width: 72px;
            height: 7px;
            border-radius: 9999px;
            background: rgba(140, 109, 67, 0.2);
            overflow: hidden;
            display: inline-block;
            vertical-align: middle;
            margin-right: 6px;
          }
          #sectionAnalytics .ba-risk-bar-fill {
            height: 100%;
            border-radius: 9999px;
          }

          /* Toggle & Unit Watchlist */
          #sectionAnalytics .ba-toggle-group {
            display: inline-flex;
            background: #E8D8B0;
            padding: 3px;
            border-radius: 10px;
            border: 1px solid rgba(140, 109, 67, 0.25);
            gap: 3px;
          }
          #sectionAnalytics .ba-toggle-btn {
            border: none;
            background: transparent;
            color: #8C6D43;
            font-size: 11.5px;
            font-weight: 700;
            padding: 5px 10px;
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.15s ease;
          }
          #sectionAnalytics .ba-toggle-btn.active {
            background: #4A3728;
            color: #F5F0E6;
          }
          #sectionAnalytics .ba-unit-health-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
          }
          #sectionAnalytics .ba-unit-health-row {
            background: rgba(232, 216, 176, 0.35);
            border: 1px solid rgba(140, 109, 67, 0.22);
            border-radius: 14px;
            padding: 11px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
          }
          #sectionAnalytics .ba-empty-box {
            background: rgba(232, 216, 176, 0.35);
            border: 1px dashed rgba(140, 109, 67, 0.4);
            border-radius: 14px;
            padding: 20px 16px;
            text-align: center;
            color: #8C6D43;
            font-size: 12.5px;
            font-weight: 600;
          }

          /* Unified 4-Card KPI Grid (4x1 Desktop, 2x2 Tablet, 1-Col Mobile) */
          #sectionAnalytics .ba-unified-kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 20px;
            margin-bottom: 26px;
            align-items: stretch;
          }
          #sectionAnalytics .ba-unified-kpi-grid > * {
            min-width: 0;
          }
          #sectionAnalytics .ba-unified-kpi-grid .kpi-card {
            justify-content: space-between;
          }
          #sectionAnalytics .ba-unified-kpi-grid .kpi-value {
            font-size: clamp(1.38rem, 1.85vw, 1.95rem);
          }
          @media (max-width: 1180px) {
            #sectionAnalytics .ba-unified-kpi-grid {
              grid-template-columns: repeat(2, minmax(0, 1fr));
            }
          }
          @media (max-width: 1024px) {
            #sectionAnalytics .ba-two-col-grid {
              grid-template-columns: 1fr;
            }
            #sectionAnalytics .ba-descriptive-grid {
              grid-template-columns: repeat(2, minmax(0, 1fr));
            }
          }
          @media (max-width: 768px) {
            #sectionAnalytics .ba-unified-kpi-grid {
              grid-template-columns: repeat(2, minmax(0, 1fr));
              gap: 10px;
              margin-bottom: 20px;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-card {
              min-height: 92px;
              padding: 12px 12px;
              border-radius: 14px;
              align-items: center;
              text-align: center;
              justify-content: space-between;
              gap: 6px;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-card > div:last-child {
              width: 100%;
              display: flex;
              flex-direction: column;
              align-items: center;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-card-top-row {
              flex-direction: column;
              align-items: center;
              justify-content: center;
              gap: 4px;
              margin-bottom: 2px;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-label {
              font-size: 10px;
              line-height: 1.2;
              text-align: center;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-pill-tag {
              font-size: 9px;
              padding: 2px 7px;
              max-width: 100%;
              white-space: nowrap;
              overflow: hidden;
              text-overflow: ellipsis;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-value {
              font-size: clamp(1rem, 4.1vw, 1.3rem);
              line-height: 1.15;
              margin-bottom: 2px;
              text-align: center;
              word-break: normal;
              overflow-wrap: anywhere;
            }
            #sectionAnalytics .ba-unified-kpi-grid .kpi-subtitle {
              margin-top: 2px;
              font-size: 9.8px;
              line-height: 1.25;
              justify-content: center;
              text-align: center;
              display: -webkit-box;
              -webkit-line-clamp: 2;
              -webkit-box-orient: vertical;
              overflow: hidden;
            }
          }
          @media (max-width: 640px) {
            #sectionAnalytics .ba-descriptive-grid,
            #sectionAnalytics .ba-forecast-breakdown {
              grid-template-columns: 1fr;
            }
            #sectionAnalytics .owner-live-clock {
              white-space: normal;
              width: 100%;
              text-align: center;
              font-size: 12px;
            }
            #sectionAnalytics .ba-card {
              padding: 18px 16px;
              border-radius: 20px;
            }
            #sectionAnalytics .ba-card-head {
              flex-wrap: wrap;
              gap: 10px;
            }
            #sectionAnalytics .ba-chart-box {
              min-height: 220px;
              width: 100%;
            }
          }
        </style>

        <?php
          $ownerFullName = trim((string)($user['name'] ?? 'Owner'));
          $ownerNameParts = preg_split('/\s+/', $ownerFullName);
          $ownerFirstName = !empty($ownerNameParts[0]) ? $ownerNameParts[0] : 'Owner';
          $ownerManilaNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
          $ownerHour = (int)$ownerManilaNow->format('G');
          $ownerGreetingText = ($ownerHour >= 5 && $ownerHour < 12)
            ? 'Good Morning'
            : (($ownerHour >= 12 && $ownerHour < 18) ? 'Good Afternoon' : 'Good Evening');
          $ownerClockDisplay = $ownerManilaNow->format('l, F j, Y') . ' • ' . $ownerManilaNow->format('g:i:s A');
        ?>
        <!-- Dynamic Time-Based Greeting & Real-Time Clock -->
        <div class="owner-welcome-bar">
          <div>
            <h1 class="owner-welcome-title">
              <span id="ownerGreetingPrefix"><?= htmlspecialchars($ownerGreetingText) ?></span>, <?= htmlspecialchars($ownerFirstName) ?>!
            </h1>
          </div>
          <div id="ownerLiveDateTime" class="owner-live-clock" aria-live="off"><?= htmlspecialchars($ownerClockDisplay) ?></div>
        </div>

        <!-- 1. TOP: UNIFIED 4-CARD KPI GRID -->
        <div class="ba-unified-kpi-grid">
          <!-- 1. Total Rent Collected -->
          <div class="kpi-card">
            <div class="kpi-card-top-row">
              <span class="kpi-label" style="margin:0;">Total Rent Collected</span>
              <span class="kpi-pill-tag" id="kpiPaidTag"><?= number_format($initCollectionRate, 1) ?>% Paid</span>
            </div>
            <div>
              <div class="kpi-value" id="kpiRevenue">₱<?= number_format($initRentCollected, 2) ?></div>
              <div class="kpi-subtitle" id="kpiRevenueSubtitle">
                <?= $thisMonthCollectedInit > 0 ? 'All-time verified · This month (' . date('M Y') . '): ₱' . number_format($thisMonthCollectedInit, 2) : 'All-time verified rent collected' ?>
              </div>
            </div>
          </div>

          <!-- 2. Pending & Unpaid Rent -->
          <div class="kpi-card">
            <div class="kpi-card-top-row">
              <span class="kpi-label" style="margin:0;">Pending &amp; Unpaid Rent</span>
              <span class="kpi-pill-tag <?= $pendingReviewCount > 0 ? 'accent' : '' ?>" id="kpiPendingApprovalTag">
                <?= $pendingReviewCount > 0 ? $pendingReviewCount . ' Waiting for Approval' : 'Up to Date' ?>
              </span>
            </div>
            <div>
              <div class="kpi-value" id="kpiOutstanding">₱<?= number_format($initUnpaidRent, 2) ?></div>
              <div class="kpi-subtitle" id="kpiPendingPaymentsSub">
                Unpaid rent balance across active leases
              </div>
            </div>
          </div>

          <!-- 3. Open Requests (Maintenance + Tenant Requests combined once) -->
          <div class="kpi-card">
            <div class="kpi-card-top-row">
              <span class="kpi-label" style="margin:0;">Open Requests</span>
              <span class="kpi-pill-tag <?= ($activeTicketsCountInit + count($pendingReports)) > 0 ? 'accent' : '' ?>" id="kpiMaintStatusTag">
                <?= ($activeTicketsCountInit + count($pendingReports)) > 0 ? 'Needs Attention' : 'All Clear' ?>
              </span>
            </div>
            <div>
              <div class="kpi-value" id="kpiOpenRequestsCount"><?= $activeTicketsCountInit + count($pendingReports) ?></div>
              <div class="kpi-subtitle" id="kpiOpenRequestsSub">
                <?= $activeTicketsCountInit ?> Maintenance · <?= count($pendingReports) ?> Tenant Request<?= count($pendingReports) === 1 ? '' : 's' ?>
              </div>
            </div>
          </div>

          <!-- 4. Next-Month Expected Cash Flow -->
          <div class="kpi-card">
            <div class="kpi-card-top-row">
              <span class="kpi-label" style="margin:0;">Next-Month Expected Cash Flow</span>
              <span class="kpi-pill-tag accent" id="baForecastConfidenceBadge">Collection Rate: 0%</span>
            </div>
            <div>
              <div class="kpi-value" id="baForecastExpected">₱0.00</div>
              <div class="kpi-subtitle" id="baForecastSub">Loading upcoming cash flow projection...</div>
            </div>
          </div>
        </div>

        <!-- 2. MIDDLE: BALANCED 2x2 BUSINESS ANALYTICS GRID -->
        <!-- ANALYTICS GRID ROW 1: PAYMENT METHOD BREAKDOWN & OVERDUE AGING -->
        <div class="ba-two-col-grid">
          <!-- 1. Payment Method Breakdown (Donut Graph) -->
          <div class="ba-card" id="baCardPaymentMethods">
            <div class="ba-card-head">
              <div>
                <h2 class="ba-card-title">Payment Method Breakdown</h2>
                <p class="ba-card-sub">Verified payment share across collection methods</p>
              </div>
              <div class="ba-card-head-actions">
                <span class="widget-badge" id="baPaymentMethodsCountBadge">0 Verified</span>
                <button type="button"
                        class="ba-chart-toggle-btn"
                        onclick="toggleDashboardChartCard(this)"
                        title="Show/Hide Graph"
                        aria-label="Show or hide Payment Method Breakdown graph"
                        aria-expanded="true">
                  <i data-lucide="chevron-up" class="ba-toggle-chevron" aria-hidden="true"></i>
                </button>
              </div>
            </div>
            <div class="ba-card-collapsible">
              <div class="ba-card-collapsible-inner">
                <div class="ba-donut-stage">
                  <canvas id="chartPaymentMethods"></canvas>
                  <div class="ba-donut-center" id="baPaymentMethodsCenter">
                    <div class="ba-donut-center-value" id="baPaymentMethodsCenterValue">₱0.00</div>
                    <div class="ba-donut-center-label" id="baPaymentMethodsCenterLabel">0 Payments</div>
                  </div>
                  <div id="baPaymentMethodsEmpty" class="ba-chart-empty-overlay">
                    <div class="ba-chart-empty-title">No Verified Payments Yet</div>
                    <div class="ba-chart-empty-sub">Approved GCash, Maya, Cash, and Bank Transfer payments will appear here.</div>
                  </div>
                </div>
                <div class="ba-method-legend-list" id="baPaymentMethodsLegend"></div>
              </div>
            </div>
          </div>

          <!-- 2. Overdue Aging Analysis -->
          <div class="ba-card" id="baCardOverdueAging">
            <div class="ba-card-head">
              <div>
                <h2 class="ba-card-title">Overdue Aging Analysis</h2>
                <p class="ba-card-sub">Unpaid rent balances grouped by days past due</p>
              </div>
              <div class="ba-card-head-actions">
                <span class="widget-badge" id="baOverdueAgingBadge">₱0.00 Overdue</span>
                <button type="button"
                        class="ba-chart-toggle-btn"
                        onclick="toggleDashboardChartCard(this)"
                        title="Show/Hide Graph"
                        aria-label="Show or hide Overdue Aging Analysis graph"
                        aria-expanded="true">
                  <i data-lucide="chevron-up" class="ba-toggle-chevron" aria-hidden="true"></i>
                </button>
              </div>
            </div>
            <div class="ba-card-collapsible">
              <div class="ba-card-collapsible-inner">
                <div class="ba-aging-pills" id="baOverdueAgingPills">
                  <div class="ba-aging-pill tier-minor">
                    <div class="ba-aging-pill-label">1–7 Days Late</div>
                    <div class="ba-aging-pill-val">₱0.00</div>
                    <div class="ba-aging-pill-meta">0 tenants</div>
                  </div>
                  <div class="ba-aging-pill tier-moderate">
                    <div class="ba-aging-pill-label">8–14 Days Late</div>
                    <div class="ba-aging-pill-val">₱0.00</div>
                    <div class="ba-aging-pill-meta">0 tenants</div>
                  </div>
                  <div class="ba-aging-pill tier-serious">
                    <div class="ba-aging-pill-label">15–30 Days Late</div>
                    <div class="ba-aging-pill-val">₱0.00</div>
                    <div class="ba-aging-pill-meta">0 tenants</div>
                  </div>
                  <div class="ba-aging-pill tier-critical">
                    <div class="ba-aging-pill-label">30+ Days Late</div>
                    <div class="ba-aging-pill-val">₱0.00</div>
                    <div class="ba-aging-pill-meta">0 tenants</div>
                  </div>
                </div>
                <div class="ba-chart-box" style="height: 210px; min-height: 210px; max-height: 240px; width: 100%;">
                  <canvas id="chartOverdueAging"></canvas>
                  <div id="baOverdueAgingEmpty" class="ba-chart-empty-overlay">
                    <div class="ba-chart-empty-title">No Overdue Balances</div>
                    <div class="ba-chart-empty-sub">All active rent bills are settled or within their grace period.</div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ANALYTICS GRID ROW 2: MAINTENANCE REQUESTS BY CATEGORY & NEXT-MONTH CASH FLOW -->
        <div class="ba-two-col-grid">
          <!-- 3. Maintenance Requests by Category (Sorted Horizontal Bar Chart) -->
          <div class="ba-card" id="baCardMaintenancePareto">
            <div class="ba-card-head">
              <div>
                <h2 class="ba-card-title">Maintenance by Category</h2>
                <p class="ba-card-sub">Request volume sorted highest to lowest</p>
              </div>
              <div class="ba-card-head-actions">
                <span class="widget-badge" id="baMaintenanceTotalBadge">Request Volume</span>
                <button type="button"
                        class="ba-chart-toggle-btn"
                        onclick="toggleDashboardChartCard(this)"
                        title="Show/Hide Graph"
                        aria-label="Show or hide Maintenance by Category graph"
                        aria-expanded="true">
                  <i data-lucide="chevron-up" class="ba-toggle-chevron" aria-hidden="true"></i>
                </button>
              </div>
            </div>
            <div class="ba-card-collapsible">
              <div class="ba-card-collapsible-inner">
                <div class="ba-forecast-breakdown">
                  <div class="ba-mini-stat">
                    <div class="ba-mini-stat-label">Most Frequent Issue</div>
                    <div class="ba-mini-stat-val" id="baMaintenanceTopCat">No Requests Yet</div>
                  </div>
                  <div class="ba-mini-stat">
                    <div class="ba-mini-stat-label">Total Logged Requests</div>
                    <div class="ba-mini-stat-val" id="baMaintenanceTotalRequests">0 Requests</div>
                  </div>
                </div>
                <div class="ba-chart-box" style="height: 210px; min-height: 210px; max-height: 240px; width: 100%;">
                  <canvas id="chartMaintenanceCategory"></canvas>
                  <div id="baMaintenanceEmpty" class="ba-chart-empty-overlay">
                    <div class="ba-chart-empty-title">No Maintenance Requests Yet</div>
                    <div class="ba-chart-empty-sub">Submitted repair and maintenance tickets will rank here by request count.</div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- 4. Next-Month Cash Flow Forecast Bar Chart -->
          <div class="ba-card" id="baCardCashFlowForecast">
            <div class="ba-card-head">
              <div>
                <h2 class="ba-card-title">Next-Month Cash Flow</h2>
                <p class="ba-card-sub">Expected base rent, projected collection &amp; add-ons</p>
              </div>
              <div class="ba-card-head-actions">
                <span class="widget-badge" id="baForecastMonthBadge">Projection</span>
                <button type="button"
                        class="ba-chart-toggle-btn"
                        onclick="toggleDashboardChartCard(this)"
                        title="Show/Hide Graph"
                        aria-label="Show or hide Next-Month Cash Flow graph"
                        aria-expanded="true">
                  <i data-lucide="chevron-up" class="ba-toggle-chevron" aria-hidden="true"></i>
                </button>
              </div>
            </div>

            <div class="ba-card-collapsible">
              <div class="ba-card-collapsible-inner">
                <div class="ba-forecast-breakdown">
                  <div class="ba-mini-stat">
                    <div class="ba-mini-stat-label">Total Projected Inflow</div>
                    <div class="ba-mini-stat-val" id="baForecastProjectedTotal">₱0.00</div>
                  </div>
                  <div class="ba-mini-stat">
                    <div class="ba-mini-stat-label">Occupied Base + Add-ons</div>
                    <div class="ba-mini-stat-val" id="baForecastRent">₱0.00</div>
                  </div>
                </div>

                <div class="ba-chart-box" style="height: 210px; min-height: 210px; max-height: 240px; width: 100%;">
                  <canvas id="chartCashFlowForecast"></canvas>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- FULL-WIDTH UNIT COLLECTION & WATCHLIST (RECONCILED WITH TOTAL RENT COLLECTED) -->
        <div class="ba-card" id="baCardUnitCollection" style="margin-bottom: 24px;">
          <div class="ba-card-head">
            <div>
              <h2 class="ba-card-title">Unit Collection &amp; Watchlist</h2>
              <p class="ba-card-sub">All-time verified rent collections, unpaid balance &amp; open requests by unit</p>
            </div>
            <div class="ba-card-head-actions">
              <span class="widget-badge" id="baUnitCollectionBadge">All-Time Verified</span>
              <button type="button"
                      class="ba-chart-toggle-btn"
                      onclick="toggleDashboardChartCard(this)"
                      title="Show/Hide Unit Collection"
                      aria-label="Show or hide Unit Collection and Watchlist"
                      aria-expanded="true">
                <i data-lucide="chevron-up" class="ba-toggle-chevron" aria-hidden="true"></i>
              </button>
            </div>
          </div>

          <div class="ba-card-collapsible">
            <div class="ba-card-collapsible-inner">
              <div class="ba-table-wrap">
                <table class="ba-data-table">
                  <thead>
                    <tr>
                      <th>Unit</th>
                      <th>Collected (All-Time)</th>
                      <th>Unpaid</th>
                      <th>Requests</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody id="baUnitOverviewTableBody">
                    <tr><td colspan="5" style="text-align:center;color:#8C6D43;padding:24px;">Loading unit summary...</td></tr>
                  </tbody>
                  <tfoot id="baUnitOverviewTableFoot"></tfoot>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- 3. BOTTOM: PILLAR 4 (PRESCRIPTIVE): RECOMMENDED ACTIONS FOR TODAY -->
        <div class="ba-insights-banner" id="recommendedActionsCard" style="margin-bottom: 0;">
          <div class="ba-insights-header">
            <div class="ba-insights-title-wrap">
              <div class="ba-insights-icon"><i data-lucide="sparkles"></i></div>
              <div>
                <h2 class="ba-insights-title">Recommended Actions for Today</h2>
                <p class="ba-insights-sub">Practical suggestions based on tenant payment reliability, approvals, and unit activity</p>
              </div>
            </div>
            <span class="ba-pillar-pill" id="smartInsightsBadge">Decision Support</span>
          </div>
          <div class="ba-insights-grid" id="smartInsightsList">
            <div class="ba-empty-box">Reviewing your latest property activity...</div>
          </div>
        </div>

      </section>

      <!-- SECTION 2: TENANT DIRECTORY (ACTIVE TENANTS + ARCHIVED TENANTS) -->
      <section id="sectionDirectory" class="app-view-section">

        <div class="dashboard-header-bar">
          <div class="dashboard-title-group">
            <h1>Tenant Directory</h1>
          </div>
        </div>

        <!-- PERSISTENT TABBED FOLDER CONTAINER -->
        <div class="maintenance-folder-shell" id="directoryFolderShell">
          <div class="maintenance-folder-tabs" role="tablist" aria-label="Tenant Directory Views">
            <button type="button"
                    class="maintenance-folder-tab active"
                    id="btnTabActiveDirectory"
                    role="tab"
                    aria-selected="true"
                    aria-controls="directoryActiveView"
                    onclick="switchDirectoryTab('active')">
              <span>Active Tenants</span>
              <span id="directoryActiveCountBadge" class="folder-tab-count"><?= $activeUnitsCount ?></span>
            </button>
            <button type="button"
                    class="maintenance-folder-tab"
                    id="btnTabArchivedDirectory"
                    role="tab"
                    aria-selected="false"
                    aria-controls="directoryArchivedView"
                    onclick="switchDirectoryTab('archived')">
              <span>Archived Tenants</span>
              <span id="directoryArchivedCountBadge" class="folder-tab-count"><?= (int)$totalArchivedTabCount ?></span>
            </button>
          </div>

          <div class="maintenance-folder-body" id="directoryFolderBody">
            <!-- 1. ACTIVE TENANTS VIEW (UNIT CARDS GRID) -->
            <div id="directoryActiveView" role="tabpanel" aria-labelledby="btnTabActiveDirectory" style="display: block;">
              <div class="directory-toolbar" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                <div class="directory-active-counter" id="directoryActiveUnitsCounter">
                  <?= $activeUnitsCount ?> active unit<?= $activeUnitsCount === 1 ? '' : 's' ?>
                </div>
                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                  <div class="rc-history-search-wrap" style="min-width: 190px;">
                    <input type="text"
                           id="activeDirectorySearchInput"
                           class="rc-history-search-input"
                           placeholder="Search unit, tenant, username..."
                           aria-label="Search active units and tenants"
                           oninput="applyActiveDirectoryFilters()">
                    <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                  </div>
                  <div class="kanban-filter-wrap" style="min-width: 145px;">
                    <select id="activeDirectoryStatusFilter"
                            class="kanban-filter-select"
                            aria-label="Filter active directory by status"
                            onchange="applyActiveDirectoryFilters()">
                      <option value="all">All Units</option>
                      <option value="occupied">Occupied Only</option>
                      <option value="available">Available Only</option>
                      <option value="paid">Paid / Advance</option>
                      <option value="overdue">Overdue</option>
                      <option value="moved_out">Moved Out Pending</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap" style="min-width: 135px;">
                    <select id="activeDirectorySortOrder"
                            class="kanban-filter-select"
                            aria-label="Sort active units"
                            onchange="applyActiveDirectoryFilters()">
                      <option value="unit_asc">Unit (A–Z)</option>
                      <option value="unit_desc">Unit (Z–A)</option>
                      <option value="tenant_asc">Tenant (A–Z)</option>
                      <option value="status_overdue">Overdue First</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <button type="button" class="clay-btn clay-btn-secondary" onclick="resetActiveDirectoryFilters()" style="padding: 7px 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;">
                    ↺ Reset
                  </button>
                </div>
              </div>

              <div class="directory-units-grid" id="directoryUnitsGrid">
                <?php foreach ($unitsWithTenants as $u):
                  $uId = (int)$u['id'];
                  $isOccupied = !empty($u['tenants']);
                  $primaryTenant = $isOccupied ? $u['tenants'][0] : null;
                  $isPaidUp = $isOccupied ? !empty($u['is_paid_up']) : false;
                  $unitOverdueDays = $isOccupied ? (int)($u['overdue_days'] ?? ($primaryTenant['overdue_days'] ?? 0)) : 0;
                  $cardClass = $isOccupied ? 'unit-dir-card--occupied' : 'unit-dir-card--available';
                  $pillClass = !$isOccupied
                    ? 'unit-dir-status-pill--available'
                    : ($isPaidUp ? 'unit-dir-status-pill--paid' : 'unit-dir-status-pill--unpaid');
                  $pillText = $isOccupied ? 'OCCUPIED' : 'AVAILABLE';
                  $brCount = (int)($u['bedrooms'] ?? 1);
                  $crRaw = rtrim(rtrim(number_format((float)($u['bathrooms'] ?? 1), 1), '0'), '.');
                  $crCount = $crRaw !== '' ? $crRaw : '1';
                  $isMovedOutPending = $primaryTenant && (($primaryTenant['rental_status'] ?? 'active') === 'moved_out');
                ?>
                  <article class="unit-dir-card <?= $cardClass ?>"
                           id="unit-directory-card-<?= $uId ?>"
                           data-unit-id="<?= $uId ?>"
                           data-card-state="<?= htmlspecialchars((string)$u['card_state']) ?>"
                           tabindex="0"
                           role="button"
                           aria-label="<?= htmlspecialchars((string)$u['unit_number']) ?> - <?= $pillText ?>"
                           onclick="handleUnitCardClick(<?= $uId ?>)"
                           onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();handleUnitCardClick(<?= $uId ?>);}">
                    <div class="unit-dir-header">
                      <h2 class="unit-dir-title"><?= htmlspecialchars(strtoupper((string)$u['unit_number'])) ?></h2>
                      <div class="unit-dir-specs"><?= $brCount ?> BR | <?= htmlspecialchars($crCount) ?> CR</div>
                      <?php if ($isOccupied && $primaryTenant):
                        $primaryAvatarUrl = trim((string)($primaryTenant['avatar_url'] ?? ''));
                        $primaryInitial = strtoupper(mb_substr(trim((string)($primaryTenant['name'] ?? 'T')), 0, 1, 'UTF-8')) ?: 'T';
                        $primaryUsername = trim((string)($primaryTenant['username'] ?? ''));
                      ?>
                        <div style="display: flex; align-items: center; gap: 10px; margin-top: 2px;">
                          <div style="width: 34px; height: 34px; border-radius: 50%; overflow: hidden; flex-shrink: 0; background: #FAF4EC; border: 2px solid rgba(255, 255, 255, 0.78); display: flex; align-items: center; justify-content: center; box-shadow: 0 2px 6px rgba(34, 23, 9, 0.22);">
                            <?php if ($primaryAvatarUrl !== ''): ?>
                              <img src="<?= htmlspecialchars($primaryAvatarUrl) ?>"
                                   alt="<?= htmlspecialchars((string)$primaryTenant['name']) ?>"
                                   style="width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: block;"
                                   onerror="this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='flex';">
                              <span style="display: none; width: 100%; height: 100%; align-items: center; justify-content: center; font-weight: 900; font-size: 13px; color: #1E160E;"><?= htmlspecialchars($primaryInitial) ?></span>
                            <?php else: ?>
                              <span style="font-weight: 900; font-size: 13px; color: #1E160E;"><?= htmlspecialchars($primaryInitial) ?></span>
                            <?php endif; ?>
                          </div>
                          <div style="min-width: 0;">
                            <div class="unit-dir-occupant" style="padding-left: 0;">OCCUPANT: <?= htmlspecialchars(strtoupper((string)$primaryTenant['name'])) ?></div>
                            <?php if ($primaryUsername !== ''): ?>
                              <div style="font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 11px; font-weight: 700; color: rgba(246, 241, 229, 0.82); letter-spacing: 0.04em;"><?= htmlspecialchars(strtoupper($primaryUsername)) ?></div>
                            <?php endif; ?>
                          </div>
                        </div>
                        <?php if ($isMovedOutPending): ?>
                          <span class="unit-dir-movedout-tag">Moved Out (Pending Settlement)</span>
                        <?php endif; ?>
                      <?php endif; ?>
                    </div>

                    <?php if ($isOccupied): ?>
                      <div class="unit-dir-divider"></div>
                    <?php endif; ?>

                    <div class="unit-dir-footer">
                      <?php if ($isOccupied): ?>
                        <?php
                          $standingLabel = trim((string)($primaryTenant['standing_label'] ?? ''));
                          $standingTone = trim((string)($primaryTenant['standing_tone'] ?? ''));
                          if ($standingLabel === '') {
                            $primaryAdvanceMonths = (int)($primaryTenant['months_covered_by_credit'] ?? 0);
                            $primaryCoveredUntil = trim((string)($primaryTenant['covered_until_display'] ?? ''));
                            if (!$isPaidUp && $unitOverdueDays > 0) {
                              $standingLabel = 'Overdue (' . $unitOverdueDays . ' ' . ($unitOverdueDays === 1 ? 'day' : 'days') . ' late)';
                              $standingTone = 'danger';
                            } elseif (!$isPaidUp) {
                              $standingLabel = 'Unpaid Balance';
                              $standingTone = 'warning';
                            } elseif ($primaryAdvanceMonths > 0) {
                              $standingLabel = $primaryCoveredUntil !== '' ? ('Paid until ' . $primaryCoveredUntil) : 'Paid in Advance';
                              $standingTone = 'success';
                            } else {
                              $standingLabel = 'Up to Date';
                              $standingTone = 'success';
                            }
                          }
                          $standingToneClass = match ($standingTone) {
                            'danger' => 'unit-dir-standing-pill--danger',
                            'warning' => 'unit-dir-standing-pill--warning',
                            default => 'unit-dir-standing-pill--success',
                          };
                        ?>
                        <span class="unit-dir-standing-pill <?= $standingToneClass ?>" title="<?= htmlspecialchars($standingLabel) ?>"><?= htmlspecialchars($standingLabel) ?></span>
                      <?php endif; ?>
                      <span class="unit-dir-status-pill <?= $pillClass ?>" id="unit-folder-badge-<?= $uId ?>"><?= $pillText ?></span>
                    </div>
                  </article>
                <?php endforeach; ?>
              </div>
            </div> <!-- /#directoryActiveView -->

            <!-- 2. ARCHIVED TENANTS VIEW (Split: Moved-Out Unsettled vs Fully Settled Archived) -->
            <div id="directoryArchivedView" role="tabpanel" aria-labelledby="btnTabArchivedDirectory" style="display: none;">
              <!-- Beige Container Box with Rounded Corners, Thin Dark Brown Border, and Drop Shadow -->
              <div class="archived-tenants-beige-container">
                <div class="archived-header-bar">
                  <div class="archived-title-row">
                    <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                      <h2 style="font-size: 20px; font-weight: 800; color: #1f170f; margin: 0; font-family: 'Playfair Display', Georgia, serif;">Archived &amp; Moved-Out Accounts</h2>
                      <span id="unsettledMovedOutCountBadge" class="clay-badge" style="font-size: 12px; padding: 4px 12px; background: #fef3c7; color: #92400e; border: 1.2px solid #92400e; font-weight: 800; border-radius: 9999px;"><?= (int)$unsettledMovedOutCount ?> Unsettled Moved-Out</span>
                      <span id="archivedTenantCountBadge" class="clay-badge" style="font-size: 12px; padding: 4px 12px; background: #dcfce7; color: #166534; border: 1.2px solid #166534; font-weight: 800; border-radius: 9999px;"><?= (int)$archivedTenantsCount ?> Settled Archived</span>
                    </div>
                  </div>
                  <div class="archived-toolbar" id="archivedTenantsToolbar">
                    <div class="archived-search-wrap">
                      <input type="text" id="archivedTenantSearchInput" class="archived-search-input" placeholder="Search by name, email, or unit..." aria-label="Search archived tenants" oninput="applyArchivedFilters(true)">
                      <i data-lucide="search" aria-hidden="true" style="width: 17px; height: 17px; position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #6e5539; pointer-events: none;"></i>
                    </div>
                    <select id="archivedUnitFilter" class="archived-filter-select" aria-label="Filter archived tenants by unit" onchange="applyArchivedFilters(true)">
                      <option value="">All Units</option>
                    </select>
                    <select id="archivedMoveOutFilter" class="archived-filter-select" aria-label="Filter archived tenants by move-out month" onchange="applyArchivedFilters(true)">
                      <option value="">All Move-Out Dates</option>
                    </select>
                    <select id="archivedSortOrder" class="archived-filter-select" aria-label="Sort archived tenants" onchange="applyArchivedFilters(true)">
                      <option value="newest">Newest Move-Out</option>
                      <option value="oldest">Oldest Move-Out</option>
                      <option value="name_asc">Name (A–Z)</option>
                      <option value="name_desc">Name (Z–A)</option>
                      <option value="unit_asc">Unit (A–Z)</option>
                    </select>
                    <button type="button" class="clay-btn clay-btn-secondary" onclick="resetArchivedFilters()" style="padding: 7px 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;" title="Reset archived filters">
                      ↺ Reset
                    </button>
                    <button type="button" class="archived-main-action-btn" onclick="refreshArchivedTenants()" title="Refresh Archived Records">
                      <i data-lucide="refresh-cw" class="w-4 h-4" aria-hidden="true"></i>
                      <span>Refresh</span>
                    </button>
                  </div>
                </div>

                <!-- SECTION 1: MOVED-OUT TENANTS WITH UNSETTLED BILLS -->
                <div id="unsettledMovedOutSection" style="margin-bottom: 8px;">
                  <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-bottom: 10px;">
                    <div>
                      <h3 style="margin: 0; font-size: 15.5px; font-weight: 800; color: #7c2d12; display: flex; align-items: center; gap: 8px;">
                        <i data-lucide="clock-alert" class="w-4 h-4" aria-hidden="true"></i>
                        <span>Moved-Out — Unsettled Balances</span>
                      </h3>
                      <p style="margin: 2px 0 0; font-size: 12px; color: #5c462d; font-weight: 600;">
                        Former occupants with unpaid bills or payments waiting for approval. Automatically moves to Archived once settled.
                      </p>
                    </div>
                  </div>
                  <div class="archived-table-wrapper" style="border-color: #9a3412;">
                    <div class="w-full rc-archived-scroll-wrap">
                      <table class="w-full table-fixed rc-archived-table" style="border-collapse: collapse; text-align: left; font-size: 13.5px;">
                        <thead>
                          <tr style="border-bottom: 1.5px solid #9a3412; color: #431407; font-weight: 700; background: #fef3c7;">
                            <th class="w-[34%]" style="padding: 13px 16px;">Tenant Name</th>
                            <th class="w-[18%]" style="padding: 13px 14px;">Date of Move-Out</th>
                            <th class="w-[26%]" style="padding: 13px 14px;">Due Date / Days Overdue</th>
                            <th class="w-[22%]" style="padding: 13px 14px;">Status</th>
                          </tr>
                        </thead>
                        <tbody id="unsettledMovedOutTableBody">
                          <?php if (empty($unsettledMovedOutList)): ?>
                            <tr>
                              <td colspan="4" style="text-align: center; padding: 26px 14px; color: #6b563c; font-size: 13px;">
                                <strong>No moved-out tenants with unsettled balances.</strong>
                              </td>
                            </tr>
                          <?php else: ?>
                            <?php foreach ($unsettledMovedOutList as $uRow):
                              $uName = htmlspecialchars((string)($uRow['name'] ?? ''), ENT_QUOTES, 'UTF-8');
                              $uUnit = htmlspecialchars((string)($uRow['archived_unit_number'] ?? 'Unit N/A'), ENT_QUOTES, 'UTF-8');
                              $uMoveOut = htmlspecialchars((string)($uRow['formatted_move_out'] ?? 'Not set'), ENT_QUOTES, 'UTF-8');
                              $uDueDisplay = htmlspecialchars((string)($uRow['due_overdue_display'] ?? '0 days'), ENT_QUOTES, 'UTF-8');
                              $uDaysOv = (int)($uRow['days_overdue'] ?? 0);
                              $uStatusLabel = htmlspecialchars((string)($uRow['unsettled_status_label'] ?? 'Not Paid Yet'), ENT_QUOTES, 'UTF-8');
                              $uIsWait = ($uRow['unsettled_status_type'] ?? '') === 'waiting_approval';
                              $uPillStyle = $uIsWait
                                ? 'background: #FEF3C7; color: #92400E; border: 1px solid rgba(217, 119, 6, 0.45);'
                                : 'background: #FEE2E2; color: #991B1B; border: 1px solid rgba(220, 38, 38, 0.4);';
                            ?>
                              <tr class="cursor-pointer hover:bg-[#FEF3C7]/45 transition-colors archived-tenant-row"
                                  onclick="openArchivedModal(<?= (int)$uRow['id'] ?>)"
                                  title="Click to inspect unsettled bills, payments, and tenant details"
                                  style="border-bottom: 1px solid rgba(181, 143, 83, 0.25);">
                                <td style="padding: 13px 16px; font-weight: 700; color: #0f172a;">
                                  <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                                    <?= renderOwnerTenantAvatarHtml((string)($uRow['name'] ?? 'Tenant'), $uRow['avatar_url'] ?? null, $uRow['profile_picture'] ?? null, 34) ?>
                                    <div style="min-width: 0;">
                                      <div class="truncate" title="<?= $uName ?>"><?= $uName ?></div>
                                      <span class="clay-badge" style="margin-top: 2px; background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 10.5px; padding: 1px 7px;"><?= $uUnit ?></span>
                                    </div>
                                  </div>
                                </td>
                                <td style="padding: 13px 14px; color: #7c2d12; font-weight: 700; font-size: 13px;"><?= $uMoveOut ?></td>
                                <td style="padding: 13px 14px; font-size: 12.5px; font-weight: 700; color: <?= $uDaysOv > 0 ? '#b91c1c' : '#475569' ?>;"><?= $uDueDisplay ?></td>
                                <td style="padding: 13px 14px;">
                                  <span class="clay-badge" style="<?= $uPillStyle ?> font-weight: 800; font-size: 11.5px; padding: 4px 10px; border-radius: 9999px; display: inline-block;">
                                    <?= $uStatusLabel ?>
                                  </span>
                                </td>
                              </tr>
                            <?php endforeach; ?>
                          <?php endif; ?>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>

                <!-- CLEAN VISUAL DIVIDER BETWEEN UNSETTLED MOVED-OUT AND FULLY SETTLED ARCHIVED -->
                <div style="border-top: 2px dashed rgba(139, 98, 43, 0.4); margin: 24px 0 20px;"></div>

                <!-- SECTION 2: ARCHIVED TENANTS (FULLY SETTLED) -->
                <div style="margin-bottom: 10px;">
                  <h3 style="margin: 0; font-size: 15.5px; font-weight: 800; color: #166534; display: flex; align-items: center; gap: 8px;">
                    <i data-lucide="archive" class="w-4 h-4" aria-hidden="true"></i>
                    <span>Archived Tenants (Fully Settled)</span>
                  </h3>
                  <p style="margin: 2px 0 0; font-size: 12px; color: #5c462d; font-weight: 600;">
                    Moved-out residents with ₱0.00 remaining balance and complete archived history.
                  </p>
                </div>

                <!-- Archived Tenants Table Card (Fluid Desktop, Stacked Mobile Cards) -->
                <div class="archived-table-wrapper">
                  <div class="w-full rc-archived-scroll-wrap">
                    <table class="w-full table-fixed rc-archived-table" style="border-collapse: collapse; text-align: left; font-size: 13.5px;">
                      <thead>
                        <tr style="border-bottom: 1.5px solid #2b2116; color: #1c140d; font-weight: 700; background: #fdf6ea;">
                          <th class="w-[20%]" style="padding: 14px 16px;">Tenant Name</th>
                          <th class="w-[11%]" style="padding: 14px 14px;">Unit Number</th>
                          <th class="w-[22%]" style="padding: 14px 14px;">Email Address</th>
                          <th class="w-[14%]" style="padding: 14px 14px;">Contact Number</th>
                          <th class="w-[16%]" style="padding: 14px 14px;">Date of Moving In</th>
                          <th class="w-[17%]" style="padding: 14px 14px;">Move-Out Date</th>
                        </tr>
                      </thead>
                      <tbody id="archivedTenantsTableBody">
                        <?php if (empty($archivedTenantsList)): ?>
                          <tr>
                            <td colspan="6" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 13.5px;">
                              <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;"><i data-lucide="folder-open" class="w-7 h-7"></i></div>
                              <strong>No settled archived tenant accounts found.</strong>
                              <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">Moved-out and fully settled tenant records will appear here with full historical logs.</div>
                            </td>
                          </tr>
                        <?php else: ?>
                          <?php foreach ($archivedTenantsList as $row): 
                            $rowName = htmlspecialchars($row['name'] ?? '', ENT_QUOTES, 'UTF-8');
                            $rowUnit = htmlspecialchars($row['archived_unit_number'] ?: ($row['current_unit_number'] ? 'Unit ' . $row['current_unit_number'] : 'Unit N/A'), ENT_QUOTES, 'UTF-8');
                            $rowEmail = htmlspecialchars($row['email'] ?? '—', ENT_QUOTES, 'UTF-8');
                            $rowContact = htmlspecialchars($row['phone'] ?? '—', ENT_QUOTES, 'UTF-8');
                            $rowMoveIn = htmlspecialchars(!empty($row['move_in_date']) ? date('M j, Y', strtotime($row['move_in_date'])) : '—', ENT_QUOTES, 'UTF-8');
                            $rowMoveOut = htmlspecialchars(!empty($row['move_out_date']) ? date('M j, Y', strtotime($row['move_out_date'])) : (!empty($row['deleted_at']) ? date('M j, Y', strtotime($row['deleted_at'])) : 'Not set'), ENT_QUOTES, 'UTF-8');
                            $rowMoveOutRaw = !empty($row['move_out_date']) ? $row['move_out_date'] : ($row['deleted_at'] ?? '');
                            $rowAvatar = htmlspecialchars($row['avatar_url'] ?? '', ENT_QUOTES, 'UTF-8');
                          ?>
                            <tr id="archived-row-<?= (int)$row['tenant_id'] ?>"
                                class="cursor-pointer hover:bg-[#E8D8B0]/50 transition-colors archived-tenant-row"
                                onclick="openArchivedModal(<?= $row['tenant_id'] ?>)"
                                data-id="<?= (int)$row['tenant_id'] ?>"
                                data-name="<?= $rowName ?>"
                                data-unit="<?= $rowUnit ?>"
                                data-email="<?= $rowEmail ?>"
                                data-contact="<?= $rowContact ?>"
                                data-move-in="<?= $rowMoveIn ?>"
                                data-move-out="<?= $rowMoveOut ?>"
                                data-move-out-raw="<?= htmlspecialchars($rowMoveOutRaw, ENT_QUOTES, 'UTF-8') ?>"
                                data-avatar="<?= $rowAvatar ?>"
                                title="Click to view archived tenant details"
                                style="border-bottom: 1px solid rgba(166, 180, 204, 0.25);">
                              <td style="padding: 14px 16px; font-weight: 700; color: #0f172a;">
                                <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                                  <?= renderOwnerTenantAvatarHtml((string)($row['name'] ?? 'Tenant'), $row['avatar_url'] ?? null, $row['profile_picture'] ?? null, 34) ?>
                                  <span class="truncate" title="<?= $rowName ?>"><?= $rowName ?></span>
                                </div>
                              </td>
                              <td style="padding: 14px 14px;">
                                <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11.5px; padding: 3px 9px;">
                                  <?= $rowUnit ?>
                                </span>
                              </td>
                              <td class="truncate" style="padding: 14px 14px; color: #334155; font-size: 13px;" title="<?= $rowEmail ?>">
                                <?= $rowEmail ?>
                              </td>
                              <td style="padding: 14px 14px; color: #334155; font-size: 13px;"><?= $rowContact ?></td>
                              <td style="padding: 14px 14px; color: var(--text-muted); font-size: 12.5px;"><?= $rowMoveIn ?></td>
                              <td style="padding: 14px 14px; color: #92400e; font-weight: 700; font-size: 12.5px;"><?= $rowMoveOut ?></td>
                            </tr>
                          <?php endforeach; ?>
                        <?php endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
                <div id="archivedTenantsPagination" class="rc-pagination-bar" style="display: none;"></div>
              </div> <!-- /.archived-tenants-beige-container -->
            </div> <!-- /#directoryArchivedView -->
          </div>
        </div>

      </section>

      <!-- SECTION 3: MAINTENANCE TICKETS (ACTIVE / ON-GOING VS COMPLETED) -->
      <section id="sectionTickets" class="app-view-section">

        <div class="dashboard-header-bar">
          <div class="dashboard-title-group">
            <h1>Maintenance Requests</h1>
          </div>
        </div>

        <!-- PERSISTENT TABBED FOLDER CONTAINER -->
        <div class="maintenance-folder-shell" id="maintenanceFolderShell">
          <div class="maintenance-folder-tabs" role="tablist" aria-label="Maintenance Views">
            <button type="button"
                    class="maintenance-folder-tab active"
                    id="btnTabActiveTickets"
                    role="tab"
                    aria-selected="true"
                    aria-controls="paneActiveTickets"
                    onclick="switchTicketTab('active')">
              <span>Fixes Needed</span>
              <span id="activeTicketCountBadge" class="folder-tab-count"><?= count($activeTickets) ?></span>
            </button>
            <button type="button"
                    class="maintenance-folder-tab"
                    id="btnTabCompletedTickets"
                    role="tab"
                    aria-selected="false"
                    aria-controls="paneCompletedTickets"
                    onclick="switchTicketTab('completed')">
              <span>Completed Fixes</span>
              <span id="completedTicketCountBadge" class="folder-tab-count"><?= count($completedTickets) ?></span>
            </button>
          </div>

          <div class="maintenance-folder-body" id="maintenanceFolderBody">
            <!-- PANE 1: ACTIVE / ON-GOING MAINTENANCE (SINGLE UNIFIED VIEW) -->
            <div id="paneActiveTickets" role="tabpanel" aria-labelledby="btnTabActiveTickets" style="display: block;">
              <div class="kanban-toolbar" style="flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center;">
                <div class="kanban-toolbar-hint">
                  <span id="kanbanCategoryStateLabel">All Fixes Needed</span>
                </div>
                <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                  <div class="rc-history-search-wrap" style="min-width: 185px;">
                    <input type="text"
                           id="activeTicketsSearchInput"
                           class="rc-history-search-input"
                           placeholder="Search #MT-ID, tenant, unit, issue..."
                           aria-label="Search active maintenance tickets"
                           oninput="renderMaintenanceUnifiedView(true)">
                    <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                  </div>
                  <div class="kanban-filter-wrap">
                    <select id="activeStatusDropdown"
                            class="kanban-filter-select"
                            aria-label="Filter maintenance status"
                            onchange="handleActiveStatusDropdownChange(this.value)">
                      <option value="All" selected>All Statuses</option>
                      <option value="Pending">Pending</option>
                      <option value="On-Going">On-going</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap">
                    <select id="activeTicketsCategoryFilter"
                            class="kanban-filter-select"
                            aria-label="Filter active tickets by category"
                            onchange="renderMaintenanceUnifiedView(true)">
                      <option value="all">All Categories</option>
                      <option value="plumbing">Plumbing</option>
                      <option value="electrical">Electrical</option>
                      <option value="hvac">HVAC</option>
                      <option value="appliance">Appliance</option>
                      <option value="structural">Structural</option>
                      <option value="carpentry">Carpentry</option>
                      <option value="general">General</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap">
                    <select id="activeTicketsPriorityFilter"
                            class="kanban-filter-select"
                            aria-label="Filter active tickets by priority"
                            onchange="renderMaintenanceUnifiedView(true)">
                      <option value="all">All Priorities</option>
                      <option value="urgent">Urgent</option>
                      <option value="high">High</option>
                      <option value="medium">Medium</option>
                      <option value="low">Low</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap">
                    <select id="activeTicketsSortOrder"
                            class="kanban-filter-select"
                            aria-label="Sort active tickets"
                            onchange="renderMaintenanceUnifiedView(true)">
                      <option value="newest">Newest First</option>
                      <option value="oldest">Oldest First</option>
                      <option value="priority_desc">Highest Priority</option>
                      <option value="priority_asc">Lowest Priority</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <button type="button" class="clay-btn clay-btn-secondary" onclick="resetActiveTicketsFilters()" style="padding: 7px 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;">
                    ↺ Reset
                  </button>
                </div>
              </div>

              <div class="maintenance-unified-box" id="maintenanceUnifiedBox" data-board-status="All">
                <div class="maintenance-unified-grid" id="maintenanceUnifiedGrid"></div>
              </div>
              <div id="activeTicketsPagination" class="rc-pagination-bar" style="display: none;"></div>
            </div>

            <!-- PANE 2: COMPLETED MAINTENANCE -->
            <div id="paneCompletedTickets" role="tabpanel" aria-labelledby="btnTabCompletedTickets" style="display: none;">
              <div class="kanban-toolbar" style="margin-bottom: 16px; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                <div class="kanban-toolbar-hint">
                  <span>Completed Maintenance Archive</span>
                </div>
                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                  <div class="kanban-filter-wrap" style="min-width: 145px;">
                    <select id="completedTicketsCategoryFilter"
                            class="kanban-filter-select"
                            aria-label="Filter completed fixes by category"
                            onchange="renderCompletedTicketsView(true)"
                            style="min-width: 145px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                      <option value="all">All Categories</option>
                      <option value="plumbing">Plumbing</option>
                      <option value="electrical">Electrical</option>
                      <option value="hvac">HVAC</option>
                      <option value="appliance">Appliance</option>
                      <option value="structural">Structural</option>
                      <option value="carpentry">Carpentry</option>
                      <option value="general">General</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap" style="min-width: 130px;">
                    <select id="completedTicketsPriorityFilter"
                            class="kanban-filter-select"
                            aria-label="Filter completed fixes by priority"
                            onchange="renderCompletedTicketsView(true)"
                            style="min-width: 130px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                      <option value="all">All Priorities</option>
                      <option value="urgent">Urgent</option>
                      <option value="high">High</option>
                      <option value="medium">Medium</option>
                      <option value="low">Low</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap" style="min-width: 135px;">
                    <select id="completedTicketsSortOrder"
                            class="kanban-filter-select"
                            aria-label="Sort completed fixes"
                            onchange="renderCompletedTicketsView(true)"
                            style="min-width: 135px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                      <option value="newest">Newest First</option>
                      <option value="oldest">Oldest First</option>
                      <option value="priority_desc">Highest Priority</option>
                      <option value="priority_asc">Lowest Priority</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="rc-history-search-wrap">
                    <input type="text"
                           id="completedTicketsSearchInput"
                           class="rc-history-search-input"
                           placeholder="Search #MT-ID, tenant, unit, issue, date..."
                           aria-label="Search completed fixes"
                           oninput="renderCompletedTicketsView(true)">
                    <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                  </div>
                  <button type="button" class="clay-btn clay-btn-secondary" onclick="resetCompletedTicketsFilters()" style="padding: 7px 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;">
                    ↺ Reset
                  </button>
                  <span id="completedTicketsCountBadge" class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-size: 11.5px; font-weight: 800; padding: 7px 14px; border-radius: 8px;">
                    Showing <?= count($completedTickets) ?> Records
                  </span>
                </div>
              </div>
              <div class="maintenance-completed-card">
                <div style="overflow-x: auto;">
                  <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13.5px;">
                    <thead>
                      <tr style="border-bottom: 2px solid rgba(166, 180, 204, 0.3); color: #422B0B; font-weight: 800; background: #EFE3CC;">
                        <th style="padding: 14px 16px;">Ticket Number</th>
                        <th style="padding: 14px 16px;">Tenant Name</th>
                        <th style="padding: 14px 16px;">Unit</th>
                        <th style="padding: 14px 16px;">Issue Description</th>
                        <th style="padding: 14px 16px;">Date Submitted</th>
                        <th style="padding: 14px 16px;">Priority</th>
                        <th style="padding: 14px 16px;">Status</th>
                      </tr>
                    </thead>
                    <tbody id="completedTicketsTableBody">
                      <?php if (empty($completedTickets)): ?>
                      <tr id="emptyCompletedTicketsRow">
                        <td colspan="7" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 14px;">
                          <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;"><i data-lucide="clipboard-list" class="w-8 h-8" aria-hidden="true"></i></div>
                          <strong>No completed maintenance records yet.</strong>
                          <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">Resolved tickets will be archived here for historical review.</div>
                        </td>
                      </tr>
                      <?php else: ?>
                      <?php foreach ($completedTickets as $tk): ?>
                      <tr class="clickable-ticket-row ticket-record-row"
                          id="ticket-row-<?= $tk['id'] ?>"
                          data-ticket-id="<?= $tk['id'] ?>"
                          style="border-bottom: 1px solid rgba(166, 180, 204, 0.15);"
                          onclick="openTicketDetailsModal(<?= htmlspecialchars(json_encode($tk), ENT_QUOTES, 'UTF-8') ?>)"
                          title="Click to view maintenance ticket details">
                        <td style="padding: 14px 16px; font-weight: 700; color: #56380E; white-space: nowrap;">#MT-<?= str_pad((string)$tk['id'], 4, '0', STR_PAD_LEFT) ?></td>
                        <td style="padding: 14px 16px; font-weight: 600; color: #0f172a; white-space: nowrap;">
                          <div style="display: flex; align-items: center; gap: 9px;">
                            <?= renderOwnerTenantAvatarHtml((string)($tk['tenant_name'] ?? 'Tenant'), $tk['tenant_avatar_url'] ?? null, $tk['tenant_profile_picture'] ?? null, 30) ?>
                            <span><?= htmlspecialchars($tk['tenant_name']) ?></span>
                          </div>
                        </td>
                        <td style="padding: 14px 16px; white-space: nowrap;">
                          <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11px;">
                            <?= htmlspecialchars($tk['unit_number'] ?? ('Unit ' . $tk['unit_id'])) ?>
                          </span>
                        </td>
                        <td style="padding: 14px 16px; max-width: 320px;">
                          <div style="font-weight: 600; color: #1e293b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($tk['title']) ?>">
                            <?= htmlspecialchars($tk['title']) ?>
                          </div>
                          <?php if (!empty($tk['description'])): ?>
                            <div style="font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px;" title="<?= htmlspecialchars($tk['description']) ?>">
                              <?= htmlspecialchars(mb_strimwidth($tk['description'], 0, 60, '...')) ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td style="padding: 14px 16px; font-size: 12.5px; color: var(--text-muted); white-space: nowrap;">
                          <?= date('M j, Y', strtotime($tk['created_at'])) ?>
                        </td>
                        <td style="padding: 14px 16px; white-space: nowrap;">
                          <span class="clay-badge badge-<?= strtolower($tk['priority']) ?>" style="font-weight: 700; font-size: 11px; padding: 3px 8px;">
                            <?= ucfirst(strtolower($tk['priority'])) ?>
                          </span>
                        </td>
                        <td style="padding: 14px 16px; white-space: nowrap;">
                          <span id="ticket-badge-<?= $tk['id'] ?>" class="clay-badge badge-done" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                            <?= htmlspecialchars($tk['status']) ?>
                          </span>
                        </td>
                      </tr>
                      <?php endforeach; ?>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
              <div id="completedTicketsPagination" class="rc-pagination-bar" style="display: none;"></div>
            </div>
          </div>
        </div>

      </section>

      <!-- SECTION 3B: GENERAL TENANT REPORTS MANAGEMENT -->
      <section id="sectionReports" class="app-view-section">

        <div class="dashboard-header-bar">
          <div class="dashboard-title-group">
            <h1>Tenant Requests</h1>
          </div>
        </div>

        <!-- PERSISTENT TABBED FOLDER CONTAINER -->
        <div class="maintenance-folder-shell" id="reportsFolderShell">
          <div class="maintenance-folder-tabs" role="tablist" aria-label="Tenant Request Views">
            <button type="button"
                    class="maintenance-folder-tab active"
                    id="btnTabPendingReports"
                    role="tab"
                    aria-selected="true"
                    aria-controls="panePendingReports"
                    onclick="switchReportTab('pending')">
              <span>Waiting for Review</span>
              <span id="pendingReportsCountBadge" class="folder-tab-count"><?= count($pendingReports) ?></span>
            </button>
            <button type="button"
                    class="maintenance-folder-tab"
                    id="btnTabReviewedReports"
                    role="tab"
                    aria-selected="false"
                    aria-controls="paneReviewedReports"
                    onclick="switchReportTab('reviewed')">
              <span>Reviewed Requests</span>
              <span id="reviewedReportsCountBadge" class="folder-tab-count"><?= count($reviewedReports) ?></span>
            </button>
          </div>

          <div class="maintenance-folder-body" id="reportsFolderBody">
            <div class="kanban-toolbar" id="reportsUnifiedToolbar">
              <div class="kanban-toolbar-hint" style="display: inline-flex; align-items: center; flex-wrap: wrap; gap: 10px;">
                <span id="reportsFolderStateLabel">Pending Tenant Requests</span>
                <span id="reviewedReportsToolbarCount" class="clay-badge" style="display: none; background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-size: 11.5px; font-weight: 800; padding: 6px 12px; border-radius: 8px;">
                  Showing <?= count($reviewedReports) ?> Records
                </span>
              </div>
              <div id="reportsUnifiedControls">
                <div class="rc-history-search-wrap" id="pendingReportsSearchWrap" style="display: block;">
                  <input type="text"
                         id="pendingReportsSearchInput"
                         class="rc-history-search-input"
                         placeholder="Search #GR-ID, tenant, unit, subject..."
                         aria-label="Search pending requests"
                         oninput="renderReportsFolderViews(true)">
                  <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                </div>
                <div class="rc-history-search-wrap" id="reviewedReportsSearchWrap" style="display: none;">
                  <input type="text"
                         id="reviewedReportsSearchInput"
                         class="rc-history-search-input"
                         placeholder="Search #GR-ID, tenant, unit, category, status..."
                         aria-label="Search reviewed requests"
                         oninput="renderReportsFolderViews(true)">
                  <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                </div>
                <div class="kanban-filter-wrap">
                  <select id="reportsCategoryFilter"
                          class="kanban-filter-select"
                          aria-label="Filter requests by category"
                          onchange="renderReportsFolderViews(true)">
                    <option value="ALL">All Categories</option>
                    <option value="Unit Customization">Unit Customization</option>
                    <option value="Pet Addition">Pet Addition</option>
                    <option value="Appliance or Wi-Fi Installation">Appliance or Wi-Fi Installation</option>
                    <option value="Additional Occupant">Additional Occupant</option>
                    <option value="Vehicle Parking Request">Vehicle Parking Request</option>
                    <option value="Move-Out or Lease Renewal Notice">Move-Out or Lease Renewal Notice</option>
                    <option value="Key Duplication or Replacement">Key Duplication or Replacement</option>
                    <option value="Others">Others</option>
                  </select>
                  <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                </div>
                <div class="kanban-filter-wrap" id="reviewedReportsStatusWrap" style="display: none; min-width: 130px;">
                  <select id="reviewedReportsStatusFilter"
                          class="kanban-filter-select"
                          aria-label="Filter reviewed requests by status"
                          onchange="renderReportsFolderViews(true)">
                    <option value="all">All Statuses</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                  </select>
                  <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                </div>
                <div class="kanban-filter-wrap" id="reportsSortWrap" style="min-width: 135px;">
                  <select id="reportsSortOrder"
                          class="kanban-filter-select"
                          aria-label="Sort requests"
                          onchange="renderReportsFolderViews(true)">
                    <option value="newest">Newest First</option>
                    <option value="oldest">Oldest First</option>
                    <option value="tenant_asc">Tenant (A–Z)</option>
                  </select>
                  <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                </div>
                <button type="button" id="reviewedReportsResetBtn" class="clay-btn clay-btn-secondary" onclick="resetReviewedReportsFilters()" style="display: inline-flex; padding: 0 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;">
                  ↺ Reset
                </button>
              </div>
            </div>

            <!-- PANE 1: PENDING REPORTS -->
            <div id="panePendingReports" role="tabpanel" aria-labelledby="btnTabPendingReports" style="display: block;">
              <div class="maintenance-unified-box" id="reportsPendingUnifiedBox">
                <div class="maintenance-unified-grid" id="reportsPendingGrid"></div>
              </div>
            </div>

            <!-- PANE 2: REVIEWED REPORTS (APPROVED / REJECTED) -->
            <div id="paneReviewedReports" role="tabpanel" aria-labelledby="btnTabReviewedReports" style="display: none;">
              <div class="maintenance-completed-card">
                <div style="overflow-x: auto;">
                  <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13.5px;">
                    <thead>
                      <tr style="border-bottom: 2px solid rgba(166, 180, 204, 0.3); color: #422B0B; font-weight: 800; background: #EFE3CC;">
                        <th style="padding: 14px 16px;">Request Number</th>
                        <th style="padding: 14px 16px;">Tenant Name</th>
                        <th style="padding: 14px 16px;">Unit</th>
                        <th style="padding: 14px 16px;">Request Description</th>
                        <th style="padding: 14px 16px;">Date Submitted</th>
                        <th style="padding: 14px 16px;">Status</th>
                      </tr>
                    </thead>
                    <tbody id="reviewedReportsTableBody">
                      <tr id="emptyReviewedReportsRow">
                        <td colspan="6" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 14px;">
                          <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;"><i data-lucide="clipboard-list" class="w-8 h-8" aria-hidden="true"></i></div>
                          <strong>No reviewed tenant requests yet.</strong>
                          <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">Approved and rejected requests will appear here for historical review.</div>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>
              <div id="reviewedReportsPagination" class="rc-pagination-bar" style="display: none;"></div>
            </div>
          </div>
        </div>

      </section>

      <!-- SECTION 4: PAYMENTS WAITING FOR APPROVAL & PAYMENT HISTORY -->
      <section id="sectionPayments" class="app-view-section">
        <div class="dashboard-header-bar">
          <div class="dashboard-title-group">
            <h1>Rent Payments &amp; Approvals</h1>
          </div>
        </div>

        <?php
          // Filter payments that have already been processed (i.e. not pending verification)
          $historyPayments = array_values(array_filter($payments, fn($p) => $p['status'] !== 'pending'));
        ?>

        <!-- PERSISTENT TABBED FOLDER CONTAINER (MATCHING MAINTENANCE & TENANT REPORTS) -->
        <div class="maintenance-folder-shell" id="paymentsFolderShell">
          <div class="maintenance-folder-tabs" role="tablist" aria-label="Payment Verification Views">
            <button type="button"
                    class="maintenance-folder-tab active"
                    id="btnTabPendingPayments"
                    role="tab"
                    aria-selected="true"
                    aria-controls="panePendingPayments"
                    onclick="switchPaymentTab('pending')">
              <span>Payments Waiting for Approval</span>
              <span id="pendingVerificationCountBadge" class="folder-tab-count"><?= $pendingReviewCount ?></span>
            </button>
            <button type="button"
                    class="maintenance-folder-tab"
                    id="btnTabPaymentHistory"
                    role="tab"
                    aria-selected="false"
                    aria-controls="panePaymentHistory"
                    onclick="switchPaymentTab('history')">
              <span>Payment History</span>
              <span id="paymentHistoryCountBadge" class="folder-tab-count"><?= count($historyPayments) ?></span>
            </button>
          </div>

          <div class="maintenance-folder-body" id="paymentsFolderBody">
            <!-- PANE 1: PAYMENTS WAITING FOR APPROVAL -->
            <div id="panePendingPayments" role="tabpanel" aria-labelledby="btnTabPendingPayments" style="display: block;">
              <div class="kanban-toolbar" style="flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center;">
                <div class="kanban-toolbar-hint">
                  <span id="pendingVerificationToolbarLabel">Payments Waiting for Approval</span>
                </div>
                <div class="kanban-toolbar-actions" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                  <div class="rc-history-search-wrap" style="min-width: 185px;">
                    <input type="text"
                           id="pendingPaymentsSearchInput"
                           class="rc-history-search-input"
                           placeholder="Search tenant, unit, ref, method..."
                           aria-label="Search pending payments"
                           oninput="applyPendingPaymentFilters(true)">
                    <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                  </div>
                  <div class="kanban-filter-wrap" style="min-width: 135px;">
                    <select id="pendingPaymentsFilter"
                            class="kanban-filter-select"
                            aria-label="Filter pending payments"
                            onchange="applyPendingPaymentFilters(true)">
                      <option value="all">All Submissions</option>
                      <option value="ontime">On Time</option>
                      <option value="late">Submitted Late</option>
                      <option value="rent">Monthly Rent</option>
                      <option value="advance">Advance Payment</option>
                      <option value="deposit">Advance Deposit</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <div class="kanban-filter-wrap" style="min-width: 135px;">
                    <select id="pendingPaymentsSortOrder"
                            class="kanban-filter-select"
                            aria-label="Sort pending payments"
                            onchange="applyPendingPaymentFilters(true)">
                      <option value="newest">Newest First</option>
                      <option value="oldest">Oldest First</option>
                      <option value="amount_desc">Highest Amount</option>
                      <option value="amount_asc">Lowest Amount</option>
                      <option value="tenant_asc">Tenant (A–Z)</option>
                    </select>
                    <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                  </div>
                  <button type="button" class="clay-btn clay-btn-secondary" onclick="resetPendingPaymentFilters()" style="padding: 7px 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;">
                    ↺ Reset
                  </button>
                  <span id="pendingVerificationStatusBadge" class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-size: 11.5px; font-weight: 800; padding: 6px 14px; border-radius: 8px;">
                    <?= $pendingReviewCount === 1 ? '1 payment waiting for approval' : $pendingReviewCount . ' payments waiting for approval' ?>
                  </span>
                </div>
              </div>

              <!-- Table Card for Payments Needing Verification -->
              <style>
                #panePendingPayments .pending-payments-table-wrap {
                  width: 100%;
                  overflow-x: visible;
                }
                #panePendingPayments .pending-payments-table {
                  width: 100%;
                  border-collapse: collapse;
                  text-align: left;
                  font-size: 13.5px;
                }
                #panePendingPayments .pending-payments-table th,
                #panePendingPayments .pending-payments-table td {
                  padding: 14px 12px;
                  vertical-align: middle;
                }
                #panePendingPayments .pending-payments-table tbody tr.pending-verification-row {
                  cursor: pointer;
                  background: #FFFDF9;
                  border-bottom: 1px solid #EFE7DA;
                  transition: background-color 0.16s ease;
                }
                #panePendingPayments .pending-payments-table tbody tr.pending-verification-row:hover {
                  background: #F5EDDE !important;
                }
              </style>
              <div class="maintenance-completed-card">
                <div class="pending-payments-table-wrap">
                  <table class="pending-payments-table">
                    <thead>
                      <tr style="border-bottom: 2px solid rgba(166, 180, 204, 0.3); color: #422B0B; font-weight: 800; background: #EFE3CC;">
                        <th>Tenant Name</th>
                        <th>Unit</th>
                        <th>Amount Due</th>
                        <th>Submitted Amount</th>
                        <th>Method &amp; Ref No.</th>
                        <th>Date Submitted</th>
                        <th style="text-align: center;">Status</th>
                      </tr>
                    </thead>
                    <tbody id="pendingVerificationTableBody">
                      <?php if (empty($pendingReviewPayments)): ?>
                      <tr id="emptyPendingVerificationRow">
                        <td colspan="7" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 14px;">
                          <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #9E6E2E;"><i data-lucide="check-circle" class="w-8 h-8" aria-hidden="true"></i></div>
                          <strong style="color: #302313;">All payment submissions are verified!</strong>
                          <div style="font-size: 12px; color: #7A6245; margin-top: 4px;">There are currently no tenant payment submissions awaiting manual verification.</div>
                        </td>
                      </tr>
                      <?php else: ?>
                      <?php foreach ($pendingReviewPayments as $pending):
                        $pUnitRaw = trim((string)($pending['unit_number'] ?? ''));
                        $pUnitLabel = $pUnitRaw !== ''
                          ? (preg_match('/^unit\b/i', $pUnitRaw) ? $pUnitRaw : 'Unit ' . $pUnitRaw)
                          : ('Unit ' . (string)($pending['unit_id'] ?? ''));

                        $rawMethodStr = trim((string)($pending['payment_method'] ?? 'Bank Transfer'));
                        $methodName = $rawMethodStr;
                        $refNoDisplay = trim((string)($pending['reference_number'] ?? ''));
                        if (preg_match('/^(.*?)\s*\(Ref:\s*([^)]+)\)\s*$/i', $rawMethodStr, $refMatches)) {
                          $methodName = trim($refMatches[1]) ?: $rawMethodStr;
                          if ($refNoDisplay === '') {
                            $refNoDisplay = trim($refMatches[2]);
                          }
                        }
                        $cycleHint = !empty($pending['billing_cycle']) ? date('M Y', strtotime($pending['billing_cycle'])) : '';
                        $pendingSubRaw = rcPickSubmissionTimestamp($pending['created_at'] ?? null, $pending['payment_date'] ?? null);
                        $pendingSubFormatted = rcFormatManilaDateTime($pendingSubRaw) ?: '—';
                        $pendingDaysLate = TenantService::computeDaysLate($pending['due_date'] ?? null, $pendingSubRaw);
                        $pendingPayTypeLower = strtolower(trim((string)($pending['payment_type'] ?? 'rent')));
                        $pendingSortTs = !empty($pendingSubRaw) ? (int)strtotime($pendingSubRaw) : 0;
                        $pendingSortAmt = (float)($pending['amount_paid'] ?? 0);
                        $pendingSearchHay = strtolower(trim('#PAY-' . str_pad((string)$pending['id'], 4, '0', STR_PAD_LEFT) . ' ' . ($pending['tenant_name'] ?? '') . ' ' . $pUnitLabel . ' ' . $methodName . ' ' . $refNoDisplay . ' ' . $cycleHint . ' ' . ($pending['payment_type'] ?? 'Rent') . ' ' . number_format($pendingSortAmt, 2) . ' ' . $pendingSortAmt . ' ' . $pendingSubFormatted));
                      ?>
                      <tr class="clickable-payment-row pending-verification-row"
                          id="pending-row-<?= $pending['id'] ?>"
                          data-id="<?= $pending['id'] ?>"
                          data-tenant-id="<?= (int)$pending['tenant_id'] ?>"
                          data-tenant-name="<?= htmlspecialchars(strtolower((string)($pending['tenant_name'] ?? ''))) ?>"
                          data-pay-type="<?= htmlspecialchars($pendingPayTypeLower) ?>"
                          data-timeliness="<?= ($pendingDaysLate !== null && $pendingDaysLate > 0) ? 'late' : 'ontime' ?>"
                          data-sort-date="<?= $pendingSortTs ?>"
                          data-sort-amount="<?= $pendingSortAmt ?>"
                          data-search="<?= htmlspecialchars($pendingSearchHay) ?>"
                          data-status="pending"
                          onclick="openPaymentDetailsModal(<?= htmlspecialchars(json_encode($pending), ENT_QUOTES, 'UTF-8') ?>)"
                          title="Click to inspect payment proof and Approve or Reject">
                        <td style="font-weight: 600; color: #0f172a; min-width: 150px;">
                          <div style="display: flex; align-items: center; gap: 8px;">
                            <?= renderOwnerTenantAvatarHtml((string)($pending['tenant_name'] ?? 'Tenant'), $pending['tenant_avatar_url'] ?? null, $pending['tenant_profile_picture'] ?? null, 30) ?>
                            <span style="line-height: 1.3; word-break: break-word;"><?= htmlspecialchars((string)($pending['tenant_name'] ?? '')) ?></span>
                          </div>
                        </td>
                        <td style="white-space: nowrap;">
                          <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11.5px;">
                            <?= htmlspecialchars($pUnitLabel) ?>
                          </span>
                        </td>
                        <td style="font-weight: 700; color: #302313; white-space: nowrap;">
                          ₱<?= number_format((float)$pending['amount_due'], 2) ?>
                        </td>
                        <td style="font-weight: 800; color: #047857; white-space: nowrap;">
                          ₱<?= number_format((float)$pending['amount_paid'], 2) ?>
                        </td>
                        <td style="font-size: 12.5px; color: #56380E; word-break: break-word;">
                          <div style="font-weight: 700; color: #422B0B; line-height: 1.3;">
                            <?= htmlspecialchars($methodName) ?>
                          </div>
                          <?php if ($refNoDisplay !== '' || $cycleHint !== ''): ?>
                            <div style="font-size: 11.5px; color: #7A6245; margin-top: 2px; line-height: 1.3;">
                              <?= $refNoDisplay !== '' ? 'Ref: ' . htmlspecialchars($refNoDisplay) : htmlspecialchars($cycleHint) ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td style="font-size: 12.5px; color: #56380E; font-weight: 600; white-space: nowrap;">
                          <?= htmlspecialchars($pendingSubFormatted) ?>
                        </td>
                        <td style="text-align: center; white-space: nowrap;">
                          <span class="clay-badge" style="background: #FEF3C7; color: #92400E; border: 1px solid rgba(217, 119, 6, 0.35); font-weight: 800; font-size: 11.5px; padding: 4px 12px; border-radius: 9999px; display: inline-block;">
                            Pending
                          </span>
                          <?php if ($pendingDaysLate !== null): ?>
                            <div style="margin-top: 5px;">
                              <?php if ($pendingDaysLate > 0): ?>
                                <span class="clay-badge" style="background: #FEE2E2; color: #991B1B; border: 1px solid rgba(220, 38, 38, 0.35); font-weight: 800; font-size: 10.5px; padding: 3px 9px; border-radius: 9999px; display: inline-block;">
                                  Submitted <?= (int)$pendingDaysLate ?> <?= (int)$pendingDaysLate === 1 ? 'day' : 'days' ?> late
                                </span>
                              <?php else: ?>
                                <span class="clay-badge" style="background: #DCFCE7; color: #166534; border: 1px solid rgba(22, 163, 74, 0.35); font-weight: 800; font-size: 10.5px; padding: 3px 9px; border-radius: 9999px; display: inline-block;">
                                  Submitted On Time
                                </span>
                              <?php endif; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                      </tr>
                      <?php endforeach; ?>
                      <tr id="pendingPaymentsNoFilterResultsRow" style="display: none;">
                        <td colspan="7" style="text-align: center; padding: 32px 14px; color: var(--text-muted); font-size: 13.5px;">
                          No matching records found. <a href="javascript:void(0)" onclick="resetPendingPaymentFilters()" style="color: #8C6D43; font-weight: 700; text-decoration: underline;">Reset filters</a>
                        </td>
                      </tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
              <div id="pendingPaymentsPagination" class="rc-pagination-bar" style="display: none;"></div>
            </div>

            <!-- PANE 2: PAYMENT HISTORY & PROCESSED RECORDS -->
            <div id="panePaymentHistory" role="tabpanel" aria-labelledby="btnTabPaymentHistory" style="display: none;">
              <!-- Toolbar with Filter Dropdowns and Search -->
              <div class="kanban-toolbar" style="margin-bottom: 16px; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;">
                <div class="kanban-toolbar-hint">
                  <span id="paymentHistoryToolbarLabel">All Processed Invoices &amp; Historical Ledgers</span>
                </div>

                <!-- Filters: Status, Month, Year, Search, and Reset -->
                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                  <!-- Status Filter -->
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <label for="paymentFilterStatus" style="font-size: 12px; font-weight: 700; color: #56380E;">Status:</label>
                    <div class="kanban-filter-wrap" style="min-width: 125px;">
                      <select id="paymentFilterStatus" class="kanban-filter-select" onchange="applyPaymentFilters(true)" style="min-width: 125px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                        <option value="all">All Statuses</option>
                        <option value="approved">Verified</option>
                        <option value="rejected">Rejected</option>
                        <option value="unpaid">Unpaid</option>
                        <option value="pending_setup">Awaiting Setup</option>
                      </select>
                      <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                    </div>
                  </div>

                  <!-- Month Filter -->
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <label for="paymentFilterMonth" style="font-size: 12px; font-weight: 700; color: #56380E;">Month:</label>
                    <div class="kanban-filter-wrap" style="min-width: 125px;">
                      <select id="paymentFilterMonth" class="kanban-filter-select" onchange="applyPaymentFilters(true)" style="min-width: 125px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                        <option value="all">All Months</option>
                        <option value="01">January</option>
                        <option value="02">February</option>
                        <option value="03">March</option>
                        <option value="04">April</option>
                        <option value="05">May</option>
                        <option value="06">June</option>
                        <option value="07">July</option>
                        <option value="08">August</option>
                        <option value="09">September</option>
                        <option value="10">October</option>
                        <option value="11">November</option>
                        <option value="12">December</option>
                      </select>
                      <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                    </div>
                  </div>

                  <!-- Year Filter -->
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <label for="paymentFilterYear" style="font-size: 12px; font-weight: 700; color: #56380E;">Year:</label>
                    <div class="kanban-filter-wrap" style="min-width: 105px;">
                      <select id="paymentFilterYear" class="kanban-filter-select" onchange="applyPaymentFilters(true)" style="min-width: 105px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                        <option value="all">All Years</option>
                        <?php foreach ($availablePaymentYears as $yr): ?>
                          <option value="<?= htmlspecialchars($yr) ?>"><?= htmlspecialchars($yr) ?></option>
                        <?php endforeach; ?>
                      </select>
                      <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                    </div>
                  </div>

                  <!-- Sort Order -->
                  <div style="display: flex; align-items: center; gap: 6px;">
                    <label for="paymentSortOrder" style="font-size: 12px; font-weight: 700; color: #56380E;">Sort:</label>
                    <div class="kanban-filter-wrap" style="min-width: 135px;">
                      <select id="paymentSortOrder" class="kanban-filter-select" onchange="applyPaymentFilters(true)" style="min-width: 135px; padding: 7px 30px 7px 12px; font-size: 12.5px;">
                        <option value="newest">Newest First</option>
                        <option value="oldest">Oldest First</option>
                        <option value="amount_desc">Highest Amount</option>
                        <option value="amount_asc">Lowest Amount</option>
                        <option value="tenant_asc">Tenant (A–Z)</option>
                      </select>
                      <span class="kanban-filter-caret" aria-hidden="true">▼</span>
                    </div>
                  </div>

                  <!-- Search Input -->
                  <div class="rc-history-search-wrap">
                    <input type="text" id="paymentHistorySearchInput" class="rc-history-search-input" placeholder="Search tenant, unit, ref, method, amount, date..." aria-label="Search payment history" oninput="applyPaymentFilters(true)">
                    <i data-lucide="search" class="rc-history-search-icon" aria-hidden="true"></i>
                  </div>

                  <button type="button" class="clay-btn clay-btn-secondary" onclick="resetPaymentFilters()" style="padding: 7px 14px; font-size: 12.5px; border-radius: 8px; font-weight: 700;" title="Reset filters to show all records">
                    ↺ Reset
                  </button>

                  <span id="paymentFilterCountBadge" class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-size: 11.5px; font-weight: 800; padding: 7px 14px; border-radius: 8px;">
                    Showing <?= count($historyPayments) ?> Records
                  </span>
                </div>
              </div>

              <!-- Table Card for Payment History -->
              <div class="maintenance-completed-card">
                <div style="overflow-x: auto;">
                  <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13.5px;">
                    <thead>
                      <tr style="border-bottom: 2px solid rgba(166, 180, 204, 0.3); color: #422B0B; font-weight: 800; background: #EFE3CC;">
                        <th style="padding: 14px 16px;">Payment / Ref No.</th>
                        <th style="padding: 14px 16px;">Tenant Name</th>
                        <th style="padding: 14px 16px;">Unit</th>
                        <th style="padding: 14px 16px;">Payment Details</th>
                        <th style="padding: 14px 16px;">Date Verified</th>
                        <th style="padding: 14px 16px;">Status</th>
                      </tr>
                    </thead>
                    <tbody id="paymentRecordsTableBody">
                      <?php if (empty($historyPayments)): ?>
                      <tr id="paymentEmptyStateRow">
                        <td colspan="6" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 14px;">
                          <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;"><i data-lucide="receipt" class="w-8 h-8" aria-hidden="true"></i></div>
                          <strong style="color: #302313;">No processed payment records found.</strong>
                          <div style="font-size: 12px; color: #7A6245; margin-top: 4px;">Verified, approved, and archived payment records will appear here.</div>
                        </td>
                      </tr>
                      <?php else: ?>
                      <?php foreach ($historyPayments as $pm):
                        $pmUnitRaw = trim((string)($pm['unit_number'] ?? ''));
                        $pmUnitLabel = $pmUnitRaw !== ''
                          ? (preg_match('/^unit\b/i', $pmUnitRaw) ? $pmUnitRaw : 'Unit ' . $pmUnitRaw)
                          : ('Unit ' . (string)($pm['unit_id'] ?? ''));
                        $rawPType = trim((string)($pm['payment_type'] ?? 'Rent'));
                        $pmTypeLabel = ($rawPType === 'Advance Deposit')
                          ? 'Advance Deposit'
                          : (($rawPType === 'Advance Payment') ? 'Advance Payment' : 'Monthly Rent');
                        $pmPeriodStr = !empty($pm['billing_cycle']) ? date('F Y', strtotime($pm['billing_cycle'])) . ' • ' . $pmTypeLabel : $pmTypeLabel;
                        $pmAmountVal = ((float)($pm['amount_paid'] ?? 0) > 0) ? (float)$pm['amount_paid'] : (float)($pm['amount_due'] ?? 0);
                        $pmSubmittedRaw = rcPickSubmissionTimestamp($pm['created_at'] ?? null, $pm['payment_date'] ?? null);
                        $pmSubmittedFmt = !empty($pmSubmittedRaw) ? rcFormatManilaDateTime($pmSubmittedRaw) : '';
                        $pmVerifiedFmt = !empty($pm['verified_at']) ? rcFormatManilaDateTime((string)$pm['verified_at']) : '';
                        $pmDateRaw = !empty($pm['verified_at']) ? $pm['verified_at'] : $pmSubmittedRaw;
                        $pmDateFmt = $pmVerifiedFmt !== '' ? $pmVerifiedFmt : ($pmSubmittedFmt !== '' ? $pmSubmittedFmt : '—');
                        $pmSortTs = !empty($pmDateRaw) ? (int)strtotime($pmDateRaw) : (!empty($pm['billing_cycle']) ? (int)strtotime($pm['billing_cycle']) : 0);
                        $pmRefDisplay = '#PAY-' . str_pad((string)$pm['id'], 4, '0', STR_PAD_LEFT);
                        $pmStatusNorm = strtolower(trim((string)($pm['status'] ?? '')));
                        $pmRawMethod = trim((string)($pm['payment_method'] ?? ''));
                        $pmExtraRef = trim((string)($pm['reference_number'] ?? ''));
                        $pmSearchHaystack = strtolower(trim($pmRefDisplay . ' ' . $pmExtraRef . ' ' . ($pm['tenant_name'] ?? '') . ' ' . $pmUnitLabel . ' ' . $pmRawMethod . ' ' . $pmPeriodStr . ' ' . number_format($pmAmountVal, 2) . ' ' . $pmAmountVal . ' ' . $pmDateFmt . ' ' . $pmSubmittedFmt . ' ' . $pmStatusNorm));
                      ?>
                      <tr class="clickable-payment-row payment-record-row"
                          id="payment-row-<?= $pm['id'] ?>"
                          data-id="<?= $pm['id'] ?>"
                          data-tenant-id="<?= (int)$pm['tenant_id'] ?>"
                          data-tenant-name="<?= htmlspecialchars(strtolower($pm['tenant_name'] ?? '')) ?>"
                          data-unit="<?= htmlspecialchars(strtolower($pm['unit_number'] ?? '')) ?>"
                          data-month="<?= !empty($pm['billing_cycle']) ? date('m', strtotime($pm['billing_cycle'])) : '' ?>"
                          data-year="<?= !empty($pm['billing_cycle']) ? date('Y', strtotime($pm['billing_cycle'])) : '' ?>"
                          data-sort-date="<?= $pmSortTs ?>"
                          data-sort-amount="<?= $pmAmountVal ?>"
                          data-status="<?= htmlspecialchars($pm['status']) ?>"
                          data-search="<?= htmlspecialchars($pmSearchHaystack) ?>"
                          style="border-bottom: 1px solid rgba(166, 180, 204, 0.15);"
                          onclick="openPaymentDetailsModal(<?= htmlspecialchars(json_encode($pm), ENT_QUOTES, 'UTF-8') ?>)"
                          title="Click to view detailed payment verification &amp; audit">
                        <td style="padding: 14px 16px; font-weight: 700; color: #56380E; white-space: nowrap;">
                          <?= htmlspecialchars($pmRefDisplay) ?>
                        </td>
                        <td style="padding: 14px 16px; font-weight: 600; color: #0f172a; white-space: nowrap;">
                          <div style="display: flex; align-items: center; gap: 9px;">
                            <?= renderOwnerTenantAvatarHtml((string)($pm['tenant_name'] ?? 'Tenant'), $pm['tenant_avatar_url'] ?? null, $pm['tenant_profile_picture'] ?? null, 30) ?>
                            <span><?= htmlspecialchars($pm['tenant_name'] ?? '-') ?></span>
                          </div>
                        </td>
                        <td style="padding: 14px 16px; white-space: nowrap;">
                          <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11px;">
                            <?= htmlspecialchars($pmUnitLabel) ?>
                          </span>
                        </td>
                        <td style="padding: 14px 16px; max-width: 320px;">
                          <div style="font-weight: 600; color: #1e293b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($pmPeriodStr) ?>">
                            <?= htmlspecialchars($pmPeriodStr) ?>
                          </div>
                          <div style="font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px;">
                            PHP <?= number_format($pmAmountVal, 2) ?>
                          </div>
                        </td>
                        <td style="padding: 14px 16px; font-size: 12.5px; color: var(--text-muted); white-space: nowrap;">
                          <div style="font-weight: 600; color: #302313;"><?= htmlspecialchars($pmDateFmt) ?></div>
                          <?php if ($pmVerifiedFmt !== '' && $pmSubmittedFmt !== '' && $pmSubmittedFmt !== $pmVerifiedFmt): ?>
                            <div style="font-size: 11px; color: #7A6245; margin-top: 2px;">Submitted <?= htmlspecialchars($pmSubmittedFmt) ?></div>
                          <?php endif; ?>
                        </td>
                        <td style="padding: 14px 16px; white-space: nowrap;">
                          <?php if (in_array($pmStatusNorm, ['approved', 'verified', 'paid'], true)): ?>
                            <span class="clay-badge badge-approved" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                              Verified
                            </span>
                          <?php elseif ($pmStatusNorm === 'rejected'): ?>
                            <span class="clay-badge badge-rejected" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                              Rejected
                            </span>
                          <?php elseif ($pmStatusNorm === 'pending_setup'): ?>
                            <span class="clay-badge badge-pending" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                              Pending Setup
                            </span>
                          <?php elseif ($pmStatusNorm === 'unpaid'): ?>
                            <span class="clay-badge badge-rejected" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                              Unpaid
                            </span>
                          <?php else: ?>
                            <span class="clay-badge badge-<?= htmlspecialchars($pmStatusNorm) ?>" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                              <?= htmlspecialchars(ucfirst($pmStatusNorm ?: 'Processed')) ?>
                            </span>
                          <?php endif; ?>
                        </td>
                      </tr>
                      <?php endforeach; ?>
                      <tr id="paymentNoFilterResultsRow" style="display: none;">
                        <td colspan="6" style="text-align: center; padding: 32px 14px; color: var(--text-muted); font-size: 13.5px;">
                          No matching records found. <a href="javascript:void(0)" onclick="resetPaymentFilters()" style="color: var(--clay-primary); font-weight: 700; text-decoration: underline;">Reset filters</a>
                        </td>
                      </tr>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
              <div id="paymentHistoryPagination" class="rc-pagination-bar" style="display: none;"></div>
            </div>
          </div>
        </div>
      </section>

      <!-- SECTION 5: LANDLORD PROFILE (SETTINGS INTERFACE) -->
      <section id="sectionProfile" class="app-view-section">
        <!-- Main Header -->
        <h1 class="tararent-settings-title">ADMIN PROFILE SETTINGS</h1>

        <div class="tararent-settings-shell">
          <!-- Left Nav Container -->
          <div class="tararent-settings-nav">
            <button type="button" class="tararent-settings-nav-btn profile-subnav-item active" id="adminSubnavAccount" onclick="switchProfileSubTab('accountInfo', this)">
              <span class="tab-icon"><i data-lucide="user" class="w-4 h-4" aria-hidden="true"></i></span>
              <span>ACCOUNT INFORMATION</span>
            </button>
            <button type="button" class="tararent-settings-nav-btn profile-subnav-item" id="adminSubnavPassword" onclick="switchProfileSubTab('changePassword', this)">
              <span class="tab-icon"><i data-lucide="lock" class="w-4 h-4" aria-hidden="true"></i></span>
              <span>CHANGE PASSWORD</span>
            </button>
          </div>

          <!-- Right Content Main Card -->
          <div class="tararent-settings-card">

            <!-- Sub-Tab 1: Account Information -->
            <div id="paneAccountInfo" class="profile-tab-pane active-pane">
              <div>
                <!-- Top Row: Avatar + Name / Username + Role -->
                <div class="tararent-settings-header" style="justify-content: space-between; flex-wrap: wrap; gap: 16px;">
                  <div style="display: flex; align-items: center; gap: 18px;">
                    <!-- Hidden profile picture form -->
                    <form id="profilePictureForm" method="POST" action="api/profile_api.php" enctype="multipart/form-data" style="display: none;">
                      <input type="hidden" name="action" value="upload_profile_picture">
                      <input type="hidden" name="user_id" value="<?= (int)($user['id'] ?? 0) ?>">
                      <input type="file" id="profile_picture" name="profile_picture" accept="image/*" onchange="previewProfilePicture(event)">
                    </form>

                    <!-- Circular Avatar Column with Change Profile Label Below (Fits properly, no overlap) -->
                    <div class="tararent-avatar-column">
                      <div class="tararent-settings-avatar-wrap" onclick="triggerProfilePictureInput()" title="Click to change profile picture" role="button" tabindex="0">
                        <?php if (!empty($userAvatarUrl)): ?>
                          <img id="avatarPreviewImg" src="<?= htmlspecialchars($userAvatarUrl) ?>" alt="Profile Photo" class="tararent-avatar-img">
                          <div id="avatarFallbackInitial" class="tararent-avatar-initial" style="display: none !important;"></div>
                        <?php else: ?>
                          <div id="avatarFallbackInitial" class="tararent-avatar-initial"><?= htmlspecialchars($userInitial) ?></div>
                          <img id="avatarPreviewImg" src="" alt="Profile Photo" class="tararent-avatar-img" style="display: none !important;">
                        <?php endif; ?>
                        <div class="tararent-avatar-hover-overlay" title="Change Profile Picture">
                          <i data-lucide="camera" class="w-5 h-5 text-white"></i>
                        </div>
                      </div>

                      <button type="button" class="tararent-change-profile-link" onclick="triggerProfilePictureInput()" title="Change Profile Picture">
                        <i data-lucide="camera" class="w-3 h-3"></i> Change Profile
                      </button>
                    </div>

                    <!-- Name and Handle -->
                    <div class="tararent-settings-title-group">
                      <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <h2 class="tararent-settings-user-name" id="profileFullName" style="margin: 0;"><?= htmlspecialchars($user['name'] ?? 'Admin') ?></h2>
                        <span style="font-size: 11px; font-weight: 800; background: #5E3F12; color: #FFFDF8; border-radius: 9999px; padding: 2px 10px; text-transform: uppercase; letter-spacing: 0.04em;">Administrator</span>
                      </div>
                      <div class="tararent-settings-user-handle">@<?= htmlspecialchars($user['username'] ?? 'admin') ?></div>
                    </div>
                  </div>
                </div>

                <!-- Avatar Pending Save Actions -->
                <div id="avatarPendingActions" style="display: none; align-items: center; gap: 8px; margin-bottom: 20px;">
                  <button type="button" class="tararent-settings-save-btn" id="btnSaveAvatar" onclick="submitProfilePictureUpload()" style="padding: 6px 18px; font-size: 12.5px;">Save Photo</button>
                  <button type="button" class="tararent-settings-save-btn" id="btnCancelAvatar" onclick="cancelProfilePictureSelection()" style="padding: 6px 14px; font-size: 12.5px; background: #EFE7DA;">Cancel</button>
                </div>

                <!-- 1. ADMINISTRATOR PERSONAL INFORMATION SUBCARD -->
                <div class="tararent-settings-subcard">
                  <div class="tararent-subcard-header">
                    <h3 class="tararent-subcard-title">
                      <i data-lucide="user-check" class="w-4 h-4"></i> Administrator Personal Information
                    </h3>
                  </div>
                  <div class="tararent-subcard-grid">
                    <div class="tararent-info-field">
                      <span class="tararent-field-label">Full Name</span>
                      <span class="tararent-field-value"><?= htmlspecialchars($user['name'] ?? 'Admin') ?></span>
                    </div>
                    <div class="tararent-info-field">
                      <span class="tararent-field-label">Username</span>
                      <span class="tararent-field-value font-mono">@<?= htmlspecialchars($user['username'] ?? 'admin') ?></span>
                    </div>
                    <div class="tararent-info-field">
                      <span class="tararent-field-label">Residential Address</span>
                      <span class="tararent-field-value"><?= htmlspecialchars(!empty($user['address']) ? $user['address'] : 'Namunga, Rosario, Batangas') ?></span>
                    </div>
                    <div class="tararent-info-field">
                      <span class="tararent-field-label">Phone Number</span>
                      <span class="tararent-field-value"><?= htmlspecialchars($user['phone'] ?? '+63 912 345 6789') ?></span>
                    </div>
                    <div class="tararent-info-field">
                      <span class="tararent-field-label">Email Address</span>
                      <span class="tararent-field-value"><?= htmlspecialchars($user['email'] ?? 'admin@tararent.ph') ?></span>
                    </div>
                  </div>
                </div>

              </div>
            </div>

            <!-- Sub-Tab 2: Change Password -->
            <div id="paneChangePassword" class="profile-tab-pane">
              <div class="tararent-settings-pwd-header">
                <h2 class="tararent-settings-pwd-title">Change Password</h2>
                <p class="tararent-settings-pwd-sub">Protect your account by using a strong, unique password.</p>
              </div>

              <form id="changePasswordForm">
                <style>
                  #paneChangePassword .rc-pwd-wrap { position: relative !important; width: 100% !important; max-width: 540px; display: flex !important; align-items: center !important; }
                  #paneChangePassword .rc-pwd-wrap .tararent-settings-input { width: 100% !important; padding-right: 42px !important; box-sizing: border-box !important; margin: 0 !important; }
                  #paneChangePassword .rc-pwd-eye { position: absolute !important; right: 12px !important; top: 50% !important; transform: translateY(-50%) !important; background: transparent !important; border: none !important; color: #5C4028 !important; cursor: pointer !important; padding: 4px !important; margin: 0 !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; z-index: 2 !important; border-radius: 6px !important; line-height: 1 !important; transition: color 0.15s ease, background-color 0.15s ease !important; }
                  #paneChangePassword .rc-pwd-eye:hover { color: #3E2723 !important; background: rgba(92, 64, 40, 0.12) !important; }
                  #paneChangePassword .rc-pwd-eye i, #paneChangePassword .rc-pwd-eye svg { width: 18px !important; height: 18px !important; pointer-events: none !important; display: block !important; }
                  #paneChangePassword .rc-pwd-rules { margin: 8px 0 0 0; padding: 8px 12px; border-radius: 10px; background: rgba(245, 238, 224, 0.72); border: 1px solid rgba(184, 155, 114, 0.35); display: flex; flex-direction: column; gap: 4px; font-size: 12px; font-weight: 700; max-width: 540px; }
                  #paneChangePassword .rc-pwd-rule-item { display: flex; align-items: center; gap: 6px; color: #7A6245; }
                  #paneChangePassword .rc-pwd-rule-item.is-met { color: #047857; }
                </style>
                <div class="tararent-settings-form-group">
                  <label class="tararent-settings-form-label" for="profCurrentPass">Current Password<span class="req">*</span></label>
                  <div class="rc-pwd-wrap">
                    <input type="password" id="profCurrentPass" class="tararent-settings-input" style="padding-right: 42px;" placeholder="" required autocomplete="current-password">
                    <button type="button" class="rc-pwd-eye" onclick="window.toggleAdminPwdVisibility('profCurrentPass', this, event)" aria-label="Show or hide current password" aria-pressed="false" title="Show Password"><i data-lucide="eye" style="width: 18px; height: 18px; pointer-events: none;" aria-hidden="true"></i></button>
                  </div>
                </div>

                <div class="tararent-settings-form-group">
                  <label class="tararent-settings-form-label" for="profNewPass">New Password<span class="req">*</span></label>
                  <div class="rc-pwd-wrap">
                    <input type="password" id="profNewPass" class="tararent-settings-input" style="padding-right: 42px;" placeholder="" minlength="8" required autocomplete="new-password">
                    <button type="button" class="rc-pwd-eye" onclick="window.toggleAdminPwdVisibility('profNewPass', this, event)" aria-label="Show or hide new password" aria-pressed="false" title="Show Password"><i data-lucide="eye" style="width: 18px; height: 18px; pointer-events: none;" aria-hidden="true"></i></button>
                  </div>
                  <div id="adminProfPwdRules" class="rc-pwd-rules">
                    <div class="rc-pwd-rule-item" data-rule="length"><span class="rc-pwd-rule-dot">•</span><span>At least 8 characters</span></div>
                    <div class="rc-pwd-rule-item" data-rule="number"><span class="rc-pwd-rule-dot">•</span><span>At least 1 number</span></div>
                    <div class="rc-pwd-rule-item" data-rule="match"><span class="rc-pwd-rule-dot">•</span><span>Passwords match</span></div>
                  </div>
                </div>

                <div class="tararent-settings-form-group">
                  <label class="tararent-settings-form-label" for="profConfirmPass">Confirm Password<span class="req">*</span></label>
                  <div class="rc-pwd-wrap">
                    <input type="password" id="profConfirmPass" class="tararent-settings-input" style="padding-right: 42px;" placeholder="" minlength="8" required autocomplete="new-password">
                    <button type="button" class="rc-pwd-eye" onclick="window.toggleAdminPwdVisibility('profConfirmPass', this, event)" aria-label="Show or hide confirm password" aria-pressed="false" title="Show Password"><i data-lucide="eye" style="width: 18px; height: 18px; pointer-events: none;" aria-hidden="true"></i></button>
                  </div>
                </div>

                <div style="text-align: right; max-width: 540px; margin-top: 24px;">
                  <button type="submit" class="tararent-settings-save-btn" id="btnSavePassword">
                    save password
                  </button>
                </div>
              </form>
            </div>

          </div>
        </div>

        <!-- Admin ID Viewing Modal -->
        <div id="modalAdminProfileId" class="clay-modal" style="display: none;" onclick="if(event.target === this) closeModal('modalAdminProfileId')">
          <div class="clay-modal-content" style="max-width: 480px; background: #FAF3E7; border-radius: 20px; padding: 24px; border: 1.5px solid #8C6D43; box-shadow: 0 10px 30px rgba(0,0,0,0.25);">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
              <h3 style="font-weight: 900; color: #1E160E; margin: 0; font-size: 17px; text-transform: uppercase;">Administrator Identification</h3>
              <button type="button" onclick="closeModal('modalAdminProfileId')" style="background: none; border: none; font-size: 20px; cursor: pointer; color: #1E160E; font-weight: bold; line-height: 1;">✕</button>
            </div>
            <div style="text-align: center; padding: 24px 16px; background: #DECBB3; border-radius: 14px;">
              <?php
                $adminIdSrc = '';
                if (!empty($user['id_photo_filename'])) {
                    $rawAdminId = trim((string)$user['id_photo_filename']);
                    if (str_starts_with($rawAdminId, 'http://') || str_starts_with($rawAdminId, 'https://')) {
                        $adminIdSrc = $rawAdminId;
                    } elseif (is_file(__DIR__ . '/' . ltrim($rawAdminId, '/'))) {
                        $adminIdSrc = ltrim($rawAdminId, '/');
                    } elseif (is_file(__DIR__ . '/uploads/id_verifications/' . basename($rawAdminId))) {
                        $adminIdSrc = 'uploads/id_verifications/' . basename($rawAdminId);
                    }
                }
              ?>
              <?php if ($adminIdSrc !== ''): ?>
                <img src="<?= htmlspecialchars($adminIdSrc) ?>" alt="Admin ID Photo" style="max-width: 100%; max-height: 75vh; object-fit: contain; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15);" onerror="this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='block';">
                <div style="display: none;">
                  <div style="font-size: 42px; margin-bottom: 10px;">🛡️</div>
                  <div style="font-size: 16px; font-weight: 800; color: #1E160E;">No valid ID photo available</div>
                </div>
              <?php else: ?>
                <div style="font-size: 42px; margin-bottom: 10px;">🛡️</div>
                <div style="font-size: 16px; font-weight: 800; color: #1E160E;">Verified Property Administrator</div>
                <p style="font-size: 13px; color: #4A3E31; margin: 6px 0 0 0; font-weight: 600;">Official Property Manager credentials verified by TaraRent System.</p>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </section>

      </div> <!-- /.admin-content-container -->

    </main>

  </div>

  <!-- =====================================================================
       MODAL: COMPREHENSIVE PAYMENT DETAILS & MANUAL VERIFICATION AUDIT
       Sections:
         A. Billing Information (Month, Year, Unit, Tenant, Move-in, Due, Paid, Remaining Balance, Status, Due Date)
         B. Payment Information (Method, Submission Date, Ref Number, Receipt Proof Preview/Inspect, Tenant Remarks)
         C. Verification Actions (Remarks/Reason, Approve, Reject, Double-click protection)
       ===================================================================== -->
  <div class="modal-backdrop" id="paymentDetailsModal">
    <div class="clay-modal" style="max-width: 640px; max-height: 92vh; overflow-y: auto;">
      
      <!-- Modal Header -->
      <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 18px; border-bottom: 1px solid var(--clay-border); padding-bottom: 14px;">
        <div style="display: flex; align-items: center; gap: 12px;">
          <div style="width: 44px; height: 44px; border-radius: 12px; background: linear-gradient(135deg, #B58F53, #56380E); color: #fffdf8; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 12px rgba(86, 56, 14, 0.24);">
            <i data-lucide="credit-card" class="w-5 h-5" aria-hidden="true"></i>
          </div>
          <div>
            <h2 style="font-size: 20px; font-weight: 800; color: #0f172a; margin: 0; line-height: 1.2;">Payment Verification &amp; Details</h2>
            <p style="font-size: 12.5px; color: var(--text-muted); margin-top: 3px;">
              Review billing metrics, inspect uploaded proof slip, and execute verification decisions
            </p>
          </div>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('paymentDetailsModal')" title="Close details modal" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <input type="hidden" id="pdPaymentId" value="">
      <input type="hidden" id="reviewPaymentId" value="">

      <!-- ===================================================================
           SECTION A: BILLING INFORMATION
           =================================================================== -->
      <div style="background: var(--clay-input-bg); border-radius: var(--radius-md); padding: 16px; box-shadow: var(--clay-sunken-shadow); margin-bottom: 16px;">
        <div style="font-size: 13.5px; font-weight: 800; color: #0f172a; margin-bottom: 14px; display: flex; align-items: center; justify-content: space-between;">
          <span style="display: flex; align-items: center; gap: 6px;">
            <i data-lucide="clipboard-list" class="w-4 h-4" aria-hidden="true"></i>
            <span>Section A: Billing Information</span>
          </span>
          <span id="pdStatusBadge" class="clay-badge badge-pending">PENDING</span>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 13px;">
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Payment Category:</span>
            <div id="pdPaymentType" style="font-weight: 800; color: #8C5319; margin-top: 2px; font-size: 14px;">Rent</div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Tenant Name:</span>
            <div style="display: flex; align-items: center; gap: 8px; margin-top: 3px;">
              <div id="pdTenantAvatarSlot" style="flex-shrink: 0;"></div>
              <div id="pdTenantName" style="font-weight: 800; color: #0f172a; font-size: 14px;">-</div>
            </div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Apartment Unit:</span>
            <div id="pdUnitNumber" style="font-weight: 800; color: #56380E; margin-top: 2px; font-size: 14px;">-</div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Billing Month:</span>
            <div id="pdBillingMonth" style="font-weight: 800; color: #0f172a; margin-top: 2px;">-</div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Billing Year:</span>
            <div id="pdBillingYear" style="font-weight: 800; color: #0f172a; margin-top: 2px;">-</div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Date of Moving In:</span>
            <div id="pdMoveInDate" style="font-weight: 800; color: #0f172a; margin-top: 2px;">-</div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Payment Due Date:</span>
            <div id="pdDueDate" style="font-weight: 800; color: #dc2626; margin-top: 2px;">-</div>
          </div>
        </div>

        <!-- Financial Figures Row -->
        <div style="margin-top: 14px; padding-top: 14px; border-top: 1px dashed rgba(166, 180, 204, 0.4); display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; text-align: center;">
          <div style="background: #ffffff; padding: 10px 8px; border-radius: var(--radius-sm); border: 1px solid var(--clay-border);">
            <div style="font-size: 10.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">Amount Due</div>
            <div id="pdAmountDue" style="font-size: 15px; font-weight: 800; color: #0f172a; margin-top: 3px;">₱0.00</div>
          </div>
          <div style="background: #ffffff; padding: 10px 8px; border-radius: var(--radius-sm); border: 1px solid var(--clay-border);">
            <div style="font-size: 10.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">Amount Paid</div>
            <div id="pdAmountPaid" style="font-size: 15px; font-weight: 800; color: #047857; margin-top: 3px;">₱0.00</div>
          </div>
          <div style="background: #ffffff; padding: 10px 8px; border-radius: var(--radius-sm); border: 1px solid var(--clay-border);">
            <div style="font-size: 10.5px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">Remaining Balance</div>
            <div id="pdRemainingBalance" style="font-size: 15px; font-weight: 800; color: #dc2626; margin-top: 3px;">₱0.00</div>
          </div>
        </div>
      </div>

      <!-- ===================================================================
           SECTION B: PAYMENT INFORMATION & PROOF
           =================================================================== -->
      <div style="background: var(--clay-input-bg); border-radius: var(--radius-md); padding: 16px; box-shadow: var(--clay-sunken-shadow); margin-bottom: 16px;">
        <div style="font-size: 13.5px; font-weight: 800; color: #0f172a; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
          <i data-lucide="receipt" class="w-4 h-4" aria-hidden="true"></i>
          <span>Section B: Payment Information &amp; Proof</span>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 13px; margin-bottom: 12px;">
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Payment Method:</span>
            <div id="pdPaymentMethod" style="font-weight: 800; color: #0f172a; margin-top: 2px;">GCash / Bank Transfer</div>
          </div>
          <div>
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Payment / Submission Date:</span>
            <div id="pdPaymentDate" style="font-weight: 800; color: #0f172a; margin-top: 2px;">-</div>
            <div id="pdSubmissionTimelinessWrap" style="margin-top: 5px;"></div>
          </div>
          <div style="grid-column: 1 / -1;">
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Payment Reference Number:</span>
            <div id="pdRefNumber" style="font-weight: 800; color: #56380E; margin-top: 2px; font-family: monospace; font-size: 13.5px;">-</div>
          </div>
          <div style="grid-column: 1 / -1;">
            <span style="color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase;">Tenant's Payment Remarks:</span>
            <div id="pdTenantRemarks" style="font-size: 12.5px; color: #334155; margin-top: 3px; font-style: italic; background: #ffffff; padding: 8px 12px; border-radius: var(--radius-sm); border: 1px solid var(--clay-border);">None provided</div>
          </div>
        </div>

        <!-- Uploaded Payment Receipt / Proof Slip with Preview & Inspect button -->
        <div style="margin-top: 10px;">
          <label class="form-label" style="font-size: 11.5px; margin-bottom: 6px;">Uploaded Payment Receipt / Proof</label>
          <div id="pdReceiptWrapper" style="padding: 14px; background: var(--clay-card-bg); border-radius: var(--radius-md); border: 1px solid var(--clay-border); text-align: center;">
            <div id="pdNoReceiptMsg" style="font-size: 13px; color: var(--text-muted); padding: 8px 0;">
              No receipt uploaded yet (Awaiting tenant submission).
            </div>
            <div id="pdReceiptContent" style="display: none;">
              <div style="margin-bottom: 10px;">
                <a id="pdReceiptInspectBtn" href="#" target="_blank" class="btn-inspect-proof" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 18px; font-size: 13px;">
                  <i data-lucide="file-text" class="w-4 h-4" aria-hidden="true"></i> Inspect Proof in New Tab
                </a>
              </div>
              <!-- Image preview box -->
              <div id="pdReceiptPreviewBox" style="display: none; margin-top: 8px; border-radius: 10px; overflow: hidden; background: rgba(15, 23, 42, 0.04); border: 1px solid var(--clay-border); padding: 8px;">
                <img id="pdReceiptImage" src="" alt="Payment Receipt" style="max-height: 250px; max-width: 100%; object-fit: contain; border-radius: 6px; cursor: pointer; box-shadow: 0 4px 12px rgba(0,0,0,0.08);" onclick="window.open(this.src, '_blank')" title="Click to open full view in new tab">
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- ===================================================================
           SECTION C: VERIFICATION ACTIONS & AUDIT
           =================================================================== -->
      <div style="background: var(--clay-input-bg); border-radius: var(--radius-md); padding: 16px; box-shadow: var(--clay-sunken-shadow); margin-bottom: 10px;">
        <div style="font-size: 13.5px; font-weight: 800; color: #0f172a; margin-bottom: 12px; display: flex; align-items: center; justify-content: space-between;">
          <span style="display: flex; align-items: center; gap: 6px;">
            <i data-lucide="scale" class="w-4 h-4" aria-hidden="true"></i>
            <span>Section C: Verification Actions</span>
          </span>
          <span id="pdVerifiedMeta" style="font-size: 11px; color: var(--text-muted);"></span>
        </div>

        <div class="form-group" style="margin-bottom: 14px;">
          <label class="form-label" for="pdVerificationNotes">
            Remarks / Reason for Decision <span id="pdNotesRequiredLabel" style="display: none; color: #ef4444; font-size: 11px;">(Required when rejecting payment)</span>
          </label>
          <textarea id="pdVerificationNotes" class="clay-textarea" placeholder="Enter verification feedback or explanation (e.g. Bank transfer reference confirmed, or Payment proof was blurry/partial amount)..." rows="3"></textarea>
        </div>

        <!-- Verification Action Buttons (Pending state) -->
        <div id="pdActionButtonsRow" style="display: flex; gap: 12px;">
          <button type="button" id="btnPdReject" class="btn-verify-reject" style="flex: 1; padding: 12px; font-size: 13.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; gap: 6px;" onclick="handlePaymentVerificationDecision('rejected')">
            <i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i> Reject Payment
          </button>
          <button type="button" id="btnPdApprove" class="btn-verify-approve" style="flex: 1; padding: 12px; font-size: 13.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; gap: 6px;" onclick="handlePaymentVerificationDecision('approved')">
            <i data-lucide="check" class="w-4 h-4" aria-hidden="true"></i> Approve Payment
          </button>
        </div>

        <!-- Read-Only Processed State Action (Approved / Rejected / Verified history) -->
        <div id="pdProcessedActionsRow" style="display: none; justify-content: flex-end; margin-top: 6px;">
          <button type="button" id="btnPdCloseOnly" class="clay-btn clay-btn-secondary" style="padding: 10px 24px; font-size: 13.5px; font-weight: 700; min-width: 100px;" onclick="closePaymentDetailsModal()">Close</button>
        </div>

        <!-- Special Action for Placeholder Rent Setup -->
        <div id="pdSetupActionRow" style="display: none; margin-top: 10px;">
          <button type="button" class="clay-btn clay-btn-primary" style="width: 100%; padding: 12px; font-size: 13.5px; background: linear-gradient(135deg, #B58F53 0%, #56380E 100%); color: #fffdf8; display: inline-flex; align-items: center; justify-content: center; gap: 6px;" onclick="triggerSetupFromModal()">
            <i data-lucide="settings" class="w-4 h-4" aria-hidden="true"></i> Configure Monthly Rent &amp; Billing Cycle
          </button>
        </div>

        <!-- Processing Indicator with Spinner (Double-Click & Concurrency Protection) -->
        <div id="pdProcessingIndicator" style="display: none; align-items: center; justify-content: center; gap: 10px; color: #56380E; font-weight: 700; font-size: 13px; padding: 12px 0;">
          <span class="clay-spinner" style="width: 20px; height: 20px; border-width: 2.5px;"></span>
          <span id="pdProcessingText">Processing decision and dispatching notification email...</span>
        </div>
      </div>

    </div>
  </div>

  <!-- =====================================================================
       MODAL: CONFIGURE PLACEHOLDER RENT RECORD
       Allows Landlord to enter: Monthly Rent Amount, Billing Period / Month, Due Date.
       Once configured, activates record to 'pending' awaiting tenant payment.
       ===================================================================== -->
  <div class="modal-backdrop" id="configureRentModal">
    <div class="clay-modal" style="max-width: 520px;">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
          <h2 style="font-size: 20px; font-weight: 800; color: #0f172a;" id="configRentTitle">Configure Rent Record</h2>
          <p style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Set monthly rent amount, billing cycle, and payment due date</p>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('configureRentModal')" title="Close" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <input type="hidden" id="configPaymentId" value="">

      <!-- Target Tenant & Unit Details -->
      <div style="background: var(--clay-input-bg); border-radius: var(--radius-md); padding: 14px 18px; box-shadow: var(--clay-sunken-shadow); margin-bottom: 20px;">
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 13px;">
          <div><span style="color: var(--text-muted);">Resident:</span> <strong id="configTenantName" style="color: #0f172a;">-</strong></div>
          <div><span style="color: var(--text-muted);">Apartment Unit:</span> <strong id="configUnitNumber" style="color: #56380E;">-</strong></div>
        </div>
      </div>

      <form id="configureRentForm" onsubmit="event.preventDefault(); submitConfigureRent();">
        <div class="form-group" style="margin-bottom: 16px;">
          <label class="form-label" for="configMonthlyRent">Monthly Rent Amount (₱) *</label>
          <div style="position: relative;">
            <span style="position: absolute; left: 14px; top: 50%; transform: translateY(-50%); font-weight: 700; color: var(--text-muted);">₱</span>
            <input type="number" id="configMonthlyRent" class="clay-input" style="padding-left: 32px;" step="0.01" min="1" placeholder="e.g. 8000.00" required>
          </div>
          <span style="font-size: 11px; color: var(--text-muted); margin-top: 4px; display: block;">Standard suggestions: Unit 1: ₱6,000 | Unit 2: ₱8,000 | Unit 3: ₱8,000</span>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px;">
          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label" for="configBillingCycle">Billing Month *</label>
            <input type="month" id="configBillingCycle" class="clay-input" required>
          </div>
          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label" for="configDueDate">Payment Due Date *</label>
            <input type="date" id="configDueDate" class="clay-input" required>
          </div>
        </div>

        <div style="background: rgba(245, 217, 158, 0.28); border: 1px solid rgba(181, 143, 83, 0.35); border-radius: var(--radius-md); padding: 12px 14px; margin-bottom: 22px; font-size: 12px; color: #56380E; line-height: 1.45; display: flex; align-items: flex-start; gap: 8px;">
          <i data-lucide="info" class="w-4 h-4" style="margin-top: 2px;" aria-hidden="true"></i>
          <span><strong>Note:</strong> Configuring this rent converts it to an active pending invoice. It will <strong>NOT</strong> be treated as paid and no receipt is generated until the resident submits payment proof.</span>
        </div>

        <div style="display: flex; gap: 12px; justify-content: flex-end;">
          <button type="button" class="clay-btn clay-btn-secondary" style="padding: 10px 18px;" onclick="closeConfigureRentModal()">
            Cancel
          </button>
          <button type="submit" class="clay-btn clay-btn-primary" style="padding: 10px 22px; background: linear-gradient(135deg, #B58F53 0%, #56380E 100%); color: #fffdf8; display: inline-flex; align-items: center; gap: 6px;">
            <i data-lucide="check" class="w-4 h-4" aria-hidden="true"></i> Save &amp; Activate Rent
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: ADD NEW TENANT TO A UNIT
       Collects: Full Name, Birthday, Email, Phone, and Emergency Contact
       (Name, Relationship, Contact Number).
       Auto-generates sequential username (TRT001, TRT002, ...) and 6-digit passcode.
       ===================================================================== -->
  <div class="modal-backdrop" id="addTenantModal">
    <div class="clay-modal resident-reg-modal">
      <button type="button" class="modal-close-btn btn-remove-file resident-reg-close" onclick="closeModal('addTenantModal')" title="Close" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>

      <div class="resident-reg-header">
        <h2 class="resident-reg-title">NEW RESIDENT<br>REGISTRATION FORM</h2>
      </div>

      <form id="createTenantForm">
        <!-- Unit Assignment Selector (Kept compact in header band to preserve clean 3-row personal layout) -->
        <div class="resident-reg-unit-bar">
          <label class="resident-reg-unit-label" for="newUnitId">Assigned Unit:</label>
          <select id="newUnitId" name="unit_id" class="resident-reg-unit-select" required>
            <?php foreach ($units as $u): ?>
              <?php $isOcc = !empty($unitsWithTenants[$u['id']]['tenants']); ?>
              <option value="<?= $u['id'] ?>" data-monthly-rent="<?= (float)$u['monthly_rent'] ?>" <?= $isOcc ? 'disabled style="color: #94a3b8;"' : '' ?>>
                <?= htmlspecialchars($u['unit_number']) ?> <?= $isOcc ? '(Occupied)' : '(Available • ₱' . number_format((float)$u['monthly_rent'], 2) . '/mo)' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <hr class="resident-reg-divider">

        <!-- Top Section: Personal & Contact Details (Pill-shaped light beige inputs) -->
        <div class="resident-reg-row-3">
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newLastName">Last Name:</label>
            <input type="text" id="newLastName" name="last_name" class="resident-reg-pill-input" required>
          </div>
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newFirstName">First Name:</label>
            <input type="text" id="newFirstName" name="first_name" class="resident-reg-pill-input" required>
          </div>
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newMiddleName">Middle Name:</label>
            <input type="text" id="newMiddleName" name="middle_name" class="resident-reg-pill-input">
          </div>
        </div>

        <div class="resident-reg-row-2">
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newBirthday">Birthday</label>
            <input type="date"
                   id="newBirthday"
                   name="birthday"
                   class="resident-reg-pill-input resident-reg-date-input"
                   required
                   max="<?= (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d') ?>">
          </div>
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newMoveInDate">Date of Moving In</label>
            <input type="date"
                   id="newMoveInDate"
                   name="move_in_date"
                   class="resident-reg-pill-input resident-reg-date-input"
                   required
                   min="<?= (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d') ?>"
                   value="<?= (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d') ?>">
          </div>
        </div>

        <div class="resident-reg-row-2" style="margin-bottom: 0;">
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newEmail">Email Address</label>
            <input type="email" id="newEmail" name="email" class="resident-reg-pill-input" required>
          </div>
          <div class="resident-reg-field">
            <label class="resident-reg-label" for="newPhone">Phone Number</label>
            <input type="tel" id="newPhone" name="phone" class="resident-reg-pill-input" inputmode="numeric" maxlength="11" pattern="[0-9]{11}" placeholder="09XXXXXXXXX" title="Contact number must be exactly 11 digits (numbers only)." oninput="this.setCustomValidity(''); this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11);" required>
          </div>
        </div>

        <hr class="resident-reg-divider-mid">

        <!-- Grouped Box 1: Occupant Breakdown -->
        <div class="resident-reg-box">
          <h3 class="resident-reg-box-title">Occupant Breakdown</h3>
          <div class="resident-reg-occupant-grid">
            <div>
              <label class="resident-reg-sub-label" for="newAdultsCount">Number of Adults</label>
              <input type="number" id="newAdultsCount" name="adults_count" class="resident-reg-rect-input resident-reg-num-input" min="1" value="1" required>
            </div>
            <div>
              <label class="resident-reg-sub-label" for="newKidsCount">Number of Kids</label>
              <input type="number" id="newKidsCount" name="kids_count" class="resident-reg-rect-input resident-reg-num-input" min="0" value="0" required>
            </div>
            <div class="resident-reg-total-wrap">
              <label class="resident-reg-sub-label" for="newTotalOccupants" style="font-size: 13px; text-align: center;">Total Number:</label>
              <input type="text" id="newTotalOccupants" name="total_occupants" class="resident-reg-total-input" value="1" readonly aria-readonly="true">
            </div>
          </div>
        </div>

        <!-- Grouped Box 2: Additional Space Allocation -->
        <div class="resident-reg-box" id="additionalSpaceAllocationBox">
          <h3 class="resident-reg-box-title">Additional Space Allocation</h3>
          <p class="resident-reg-box-desc">Versatile open spaces available for tenant customization (e.g., recreation area, billiards, or personal use).</p>
          <div class="resident-reg-space-list">
            <?php foreach ($registrationSpaces as $sp): ?>
              <?php
                $spNum = (int)$sp['space_number'];
                $spId = (int)$sp['id'];
                $spFee = (float)$sp['monthly_fee'];
                $spOcc = !empty($sp['is_occupied']);
              ?>
              <label class="resident-reg-space-item<?= $spOcc ? ' is-occupied' : '' ?>" for="newSpace<?= $spNum ?>" data-space-id="<?= $spId ?>" data-space-number="<?= $spNum ?>">
                <input type="checkbox"
                       id="newSpace<?= $spNum ?>"
                       name="space_<?= $spNum ?>"
                       value="<?= $spId ?>"
                       class="resident-reg-space-checkbox"
                       data-space-id="<?= $spId ?>"
                       data-space-number="<?= $spNum ?>"
                       data-fee="<?= htmlspecialchars(number_format($spFee, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                       <?= $spOcc ? 'disabled aria-disabled="true"' : '' ?>>
                <span class="resident-reg-space-text"><?= htmlspecialchars($sp['space_name']) ?> (₱<?= number_format($spFee, 0) ?>/month)</span>
                <?php if ($spOcc): ?>
                  <span class="resident-reg-occupied-tag">Occupied</span>
                <?php endif; ?>
              </label>
            <?php endforeach; ?>
          </div>
          <div class="resident-reg-space-summary">
            <div class="resident-reg-total-rent-preview">
              Total Monthly Rent: <strong id="newTotalMonthlyRentDisplay">₱0.00</strong>
            </div>
            <div class="resident-reg-additional-rent">
              Additional Rent: <span id="newAdditionalRentDisplay">₱0.00</span>
            </div>
          </div>
        </div>

        <!-- Grouped Box 3: Emergency Contact Information -->
        <div class="resident-reg-box" style="margin-bottom: 18px;">
          <h3 class="resident-reg-box-title">Emergency Contact Information</h3>
          <div style="margin-bottom: 12px;">
            <label class="resident-reg-sub-label" for="newEmergencyName">Contact Person's Full Name</label>
            <input type="text" id="newEmergencyName" name="emergency_contact_name" class="resident-reg-rect-input" required>
          </div>
          <div class="resident-reg-emergency-row">
            <div>
              <label class="resident-reg-sub-label" for="newEmergencyRel">Relationship</label>
              <select id="newEmergencyRel" name="emergency_contact_relationship" class="resident-reg-rect-input" onchange="toggleNewEmergencyRelOther(this.value)" required>
                <option value="">Select relationship...</option>
                <option value="Mother">Mother</option>
                <option value="Father">Father</option>
                <option value="Spouse">Spouse</option>
                <option value="Sibling">Sibling</option>
                <option value="Child">Child</option>
                <option value="Guardian">Guardian</option>
                <option value="Relative">Relative</option>
                <option value="Friend">Friend</option>
                <option value="Others">Others</option>
              </select>
            </div>
            <div>
              <label class="resident-reg-sub-label" for="newEmergencyPhone">Contact Information</label>
              <input type="tel" id="newEmergencyPhone" name="emergency_contact_phone" class="resident-reg-rect-input" inputmode="numeric" maxlength="11" pattern="[0-9]{11}" placeholder="09XXXXXXXXX" title="Contact number must be exactly 11 digits (numbers only)." oninput="this.setCustomValidity(''); this.value = this.value.replace(/[^0-9]/g, '').slice(0, 11);" required>
            </div>
          </div>
          <div id="newEmergencyRelOtherRow" style="display: none; margin-top: 10px;">
            <label class="resident-reg-sub-label" for="newEmergencyRelOther">Specify Relationship</label>
            <input type="text" id="newEmergencyRelOther" name="emergency_contact_relationship_other" class="resident-reg-rect-input" placeholder="Please specify relationship...">
          </div>
        </div>

        <!-- Loading & Status State Container -->
        <div id="tenantCreationStatus" style="display: none; margin-bottom: 14px; padding: 12px 14px; border-radius: 10px; text-align: center; transition: all 0.25s ease;">
          <div id="tenantCreationLoading" style="display: flex; align-items: center; justify-content: center; gap: 10px; color: #56380E; font-weight: 700; font-size: 13px;">
            <span class="clay-spinner" style="width: 18px; height: 18px; border-width: 2.5px;"></span>
            <span>Creating tenant account, please wait...</span>
          </div>
          <div id="tenantCreationSuccess" style="display: none; align-items: center; justify-content: center; gap: 8px; color: #047857; font-weight: 700; font-size: 13px;">
            <i data-lucide="check-circle-2" class="w-4 h-4" style="color: #10b981;" aria-hidden="true"></i>
            <span id="tenantCreationSuccessText">Tenant account created successfully! Account details have been sent to the tenant's email address.</span>
          </div>
          <div id="tenantCreationError" style="display: none; align-items: center; justify-content: center; gap: 8px; color: #b91c1c; font-weight: 700; font-size: 13px;">
            <i data-lucide="alert-circle" class="w-4 h-4" style="color: #ef4444;" aria-hidden="true"></i>
            <span id="tenantCreationErrorText"></span>
          </div>
        </div>

        <div class="resident-reg-submit-row">
          <button type="submit" id="btnSubmitCreateTenant" class="resident-reg-submit-btn">REGISTER</button>
        </div>
      </form>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: AUTO-GENERATED CREDENTIALS DISPLAY (WITH COPY BUTTONS)
       Prominently displays generated username (TRT00X) & 6-digit numeric password
       ===================================================================== -->
  <div class="modal-backdrop" id="tenantCredentialsModal">
    <div class="clay-modal" style="max-width: 480px; position: relative;">
      <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('tenantCredentialsModal')" title="Close" aria-label="Close" style="position: absolute; top: 18px; right: 18px;"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      <div style="text-align: center; margin-bottom: 18px;">
        <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #059669;"><i data-lucide="badge-check" class="w-10 h-10" style="width:40px;height:40px;" aria-hidden="true"></i></div>
        <h2 style="font-size: 22px; font-weight: 800; color: #0f172a;">Tenant Account Provisioned!</h2>
        <p style="font-size: 13px; color: var(--text-muted); margin-top: 4px;">
          Credentials have been auto-generated. Please securely copy and share these with the resident.
        </p>
      </div>

      <div class="credentials-box">
        <div style="font-size: 12.5px; color: var(--text-muted); margin-bottom: 12px; font-weight: 700; text-align: center;">
          Resident: <strong id="credTenantName" style="color: #0f172a;">-</strong> • Unit: <strong id="credUnitNumber" style="color: #56380E;">-</strong>
        </div>
        
        <div class="credential-row">
          <div>
            <div class="credential-label">Username</div>
            <div class="credential-value" id="credUsername">TRT001</div>
          </div>
          <button type="button" class="btn-copy-credential" onclick="copyCredField('credUsername', this)" style="display:inline-flex;align-items:center;gap:4px;"><i data-lucide="copy" class="w-3.5 h-3.5" aria-hidden="true"></i> Copy</button>
        </div>

        <div class="credential-row">
          <div>
            <div class="credential-label">6-Digit Passcode</div>
            <div class="credential-value" id="credPassword">123456</div>
          </div>
          <button type="button" class="btn-copy-credential" onclick="copyCredField('credPassword', this)" style="display:inline-flex;align-items:center;gap:4px;"><i data-lucide="copy" class="w-3.5 h-3.5" aria-hidden="true"></i> Copy</button>
        </div>
      </div>

      <div style="display: flex; gap: 12px; margin-top: 20px;">
        <button type="button" class="clay-btn clay-btn-secondary" style="flex: 1; padding: 12px; display: inline-flex; align-items: center; justify-content: center; gap: 6px;" onclick="copyAllCredentials(this)">
          <i data-lucide="copy" class="w-4 h-4" aria-hidden="true"></i> Copy All Details
        </button>
        <button type="button" class="clay-btn clay-btn-primary" style="flex: 1;" onclick="closeCredentialsModalAndReload()">
          Done &amp; View Resident
        </button>
      </div>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: ANIMATED MAINTENANCE TICKET DETAILS & STATUS MANAGEMENT
       ===================================================================== -->
  <div class="modal-backdrop" id="ticketDetailsModal" onclick="handleTicketModalBackdropClick(event)">
    <div class="ticket-details-modal-box" onclick="event.stopPropagation()">
      
      <!-- Modal Header -->
      <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 18px; border-bottom: 1px solid rgba(166, 180, 204, 0.25); padding-bottom: 14px;">
        <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
          <span class="clay-badge" id="mdlTicketNumberBadge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 13.5px; padding: 4px 11px;">#MT-0000</span>
          <div>
            <h2 id="mdlTicketTitle" style="font-size: 18px; font-weight: 800; color: #0f172a; margin: 0; line-height: 1.3;">Maintenance Request</h2>
            <p style="font-size: 12px; color: var(--text-muted); margin: 3px 0 0 0;">
              Submitted on <span id="mdlDateSubmitted" style="font-weight: 600; color: #334155;">-</span>
            </p>
          </div>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('ticketDetailsModal')" title="Close details (Esc)" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <!-- Badges row: Category, Priority, Current Status -->
      <div style="display: flex; gap: 8px; margin-bottom: 18px; flex-wrap: wrap; align-items: center;">
        <span class="clay-badge" id="mdlCategoryBadge" style="font-size: 11.5px; font-weight: 700; padding: 4px 10px;">Category: General</span>
        <span class="clay-badge" id="mdlPriorityBadge" style="font-size: 11.5px; font-weight: 700; padding: 4px 10px;">Priority: Medium</span>
        <span class="clay-badge" id="mdlStatusBadge" style="font-size: 11.5px; font-weight: 700; padding: 4px 10px;">Status: Pending</span>
      </div>

      <!-- Scrollable content area -->
      <div style="display: flex; flex-direction: column; gap: 16px;">
        
        <!-- 1. Tenant & Unit Info Grid -->
        <div style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); padding: 14px 16px; box-shadow: var(--clay-sunken-shadow);">
          <div style="font-size: 12.5px; font-weight: 800; color: #0f172a; margin-bottom: 10px; display: flex; align-items: center; gap: 6px;">
            <i data-lucide="user" class="w-4 h-4" aria-hidden="true"></i> Tenant &amp; Unit Information
          </div>
          <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 13px; align-items: center;">
            <div style="display: flex; align-items: center; gap: 8px;"><strong style="color: var(--text-muted);">Tenant Name:</strong> <span id="mdlTicketTenantAvatarSlot" style="display: inline-flex; flex-shrink: 0;"></span> <span id="mdlTenantName" style="font-weight: 700; color: #0f172a;">-</span></div>
            <div><strong style="color: var(--text-muted);">Assigned Unit:</strong> <span class="clay-badge" id="mdlUnitBadge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11.5px; padding: 2px 8px;">-</span></div>
            <div style="grid-column: 1 / -1;"><strong style="color: var(--text-muted);">Email Address:</strong> <span id="mdlTenantEmail" style="font-weight: 600; color: #334155;">-</span></div>
          </div>
        </div>

        <!-- 2. Complete Issue Description -->
        <div>
          <div style="font-size: 12.5px; font-weight: 800; color: #0f172a; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">
            <i data-lucide="file-text" class="w-4 h-4" aria-hidden="true"></i> Complete Issue Description
          </div>
          <div style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); padding: 14px 16px; box-shadow: var(--clay-sunken-shadow); min-height: 80px;">
            <p id="mdlDescription" style="font-size: 13.5px; color: #1e293b; line-height: 1.6; white-space: pre-wrap; margin: 0;"></p>
          </div>
        </div>

        <!-- 3. Attached Images or Supporting Photos -->
        <div>
          <div style="font-size: 12.5px; font-weight: 800; color: #0f172a; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">
            <i data-lucide="image" class="w-4 h-4" aria-hidden="true"></i> Attached Images &amp; Supporting Photos
          </div>
          <div id="mdlPhotosContainer" style="display: flex; gap: 12px; flex-wrap: wrap;"></div>
          <div id="mdlNoPhotosNotice" style="display: none; background: #f8fafc; border: 1.5px dashed #cbd5e1; border-radius: var(--radius-md, 12px); padding: 18px; text-align: center; color: var(--text-muted); font-size: 12.5px;">
            No photos attached to this maintenance request.
          </div>
        </div>

        <!-- 4. Dedicated Status Update Section Inside the Modal -->
        <div style="background: #ffffff; border: 1.5px solid rgba(181, 143, 83, 0.45); border-radius: var(--radius-md, 12px); padding: 16px; box-shadow: 0 4px 14px rgba(86, 56, 14, 0.08);">
          <div style="font-size: 13px; font-weight: 800; color: #0f172a; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
            <i id="mdlStatusHeadingIcon" data-lucide="settings" class="w-4 h-4" aria-hidden="true"></i>
            <span id="mdlStatusHeadingText">Update Maintenance Status</span>
          </div>
          <form id="formModalStatusUpdate" onsubmit="event.preventDefault(); submitModalStatusUpdate();">
            <input type="hidden" id="mdlTicketId" value="">

            <div class="form-group" style="margin-bottom: 12px;">
              <label class="form-label" for="mdlSelectStatus" style="font-weight: 700; color: #0f172a; font-size: 12.5px;">Status *</label>
              <select id="mdlSelectStatus" class="clay-select" style="width: 100%; font-weight: 700; font-size: 13.5px; padding: 9px 12px;">
                <option value="Pending">Pending</option>
                <option value="On-Going">On-Going</option>
                <option value="Done">Done</option>
              </select>
              <p id="mdlStatusHelpText" style="font-size: 11.5px; color: var(--text-muted); margin: 4px 0 0 2px;">
                Setting status to <strong>Done</strong> automatically moves this ticket to Completed Maintenance.
              </p>
              <div id="mdlStatusLockedNotice" style="display: none; align-items: center; gap: 6px; margin-top: 6px; font-size: 12px; color: #166534; background: #DCFCE7; border: 1px solid #BBF7D0; padding: 7px 10px; border-radius: 8px; font-weight: 700;">
                <i data-lucide="lock" class="w-4 h-4" aria-hidden="true"></i> Status is permanently locked as Done.
              </div>
            </div>

            <div class="form-group" style="margin-bottom: 14px;">
              <label class="form-label" for="mdlResolutionNotes" style="font-weight: 700; color: #0f172a; font-size: 12.5px;">Owner Remarks / Instructions (Optional)</label>
              <textarea id="mdlResolutionNotes" class="clay-textarea" rows="3" placeholder="Add instructions, contractor notes, or an update for the tenant..." style="font-size: 13px;"></textarea>
            </div>

            <!-- Active / Editable Buttons: Cancel + Save Changes -->
            <div id="mdlActiveActions" style="display: flex; gap: 10px; justify-content: flex-end;">
              <button type="button" id="btnModalCancel" class="clay-btn clay-btn-secondary" onclick="closeTicketDetailsModal()" style="padding: 9px 16px; font-size: 13px;">Cancel</button>
              <button type="submit" id="btnModalSubmitStatus" class="clay-btn clay-btn-primary" style="padding: 9px 20px; font-size: 13px; font-weight: 800;">
                <span style="display:inline-flex;align-items:center;gap:6px;"><i data-lucide="save" class="w-4 h-4" aria-hidden="true"></i> Save Changes</span>
              </button>
            </div>

            <!-- Read-Only Completed Button: Single Neutral Close Button -->
            <div id="mdlCompletedActions" style="display: none; justify-content: flex-end;">
              <button type="button" id="btnModalCloseOnly" class="clay-btn clay-btn-secondary" onclick="closeTicketDetailsModal()" style="padding: 9px 24px; font-size: 13px; font-weight: 700; min-width: 90px;">Close</button>
            </div>
          </form>
        </div>

      </div>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: GENERAL TENANT REPORT DETAILS & OWNER DECISION
       ===================================================================== -->
  <div class="modal-backdrop" id="reportDetailsModal" onclick="handleReportModalBackdropClick(event)">
    <div class="clay-modal" style="max-width: 600px; max-height: 90vh; overflow-y: auto;">
      <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px; border-bottom: 1px solid var(--clay-border); padding-bottom: 14px;">
        <div style="padding-right: 12px;">
          <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 6px;">
            <span id="mdlReportIdBadge" style="font-size: 12px; font-weight: 800; color: #56380E; background: #F3E4C6; padding: 3px 9px; border-radius: 6px;">#GR-0001</span>
            <span id="mdlReportCategory" class="report-category-pill">General Inquiry</span>
            <span id="mdlReportStatusPill" class="report-status-pill report-status-pill--pending">PENDING</span>
          </div>
          <h2 id="mdlReportSubject" style="font-size: 19px; font-weight: 800; color: #0f172a; margin: 0;">Request Subject</h2>
          <p id="mdlReportDate" style="font-size: 12px; color: var(--text-muted); margin: 4px 0 0 0;">Submitted on -</p>
        </div>
        <button type="button" class="modal-close-btn btn-icon-close" onclick="closeModal('reportDetailsModal')" title="Close" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <!-- Tenant & Unit Info -->
      <div style="display: flex; align-items: center; gap: 14px; background: rgba(248, 250, 252, 0.9); border: 1px solid rgba(166, 180, 204, 0.35); border-radius: 12px; padding: 12px 16px; margin-bottom: 16px;">
        <div style="width: 44px; height: 44px; border-radius: 50%; overflow: hidden; background: linear-gradient(135deg, #B58F53, #56380E); color: #fff; font-weight: 800; font-size: 16px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; border: 1.5px solid #B89B72;" id="mdlReportTenantAvatar">
          T
        </div>
        <div style="flex: 1; min-width: 0;">
          <div style="font-size: 14.5px; font-weight: 700; color: #0f172a;" id="mdlReportTenantName">Tenant Name</div>
          <div style="font-size: 12px; color: var(--text-muted);" id="mdlReportTenantMeta">Unit - • -</div>
        </div>
        <div style="text-align: right; flex-shrink: 0;">
          <span class="clay-badge" style="background: #F3E4C6; color: #56380E; font-weight: 800; font-size: 12px;" id="mdlReportUnitBadge">Unit</span>
        </div>
      </div>

      <!-- Request Details -->
      <div style="margin-bottom: 16px;">
        <label style="display: block; font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px;">Request Details</label>
        <div style="background: #FFF9EE; border: 1px solid rgba(181, 143, 83, 0.35); border-radius: 12px; padding: 14px; font-size: 13.5px; color: #1e293b; line-height: 1.55; white-space: pre-wrap;" id="mdlReportDetails"></div>
      </div>

      <!-- Attachments -->
      <div id="mdlReportAttachmentsSection" style="margin-bottom: 16px;">
        <label style="display: block; font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px;">Supporting Documents / Photos</label>
        <div id="mdlReportAttachmentsContainer" style="display: flex; gap: 10px; flex-wrap: wrap;"></div>
        <div id="mdlReportNoAttachmentsNotice" style="display: none; background: #FAF5EC; border: 1.5px dashed #D9C3A5; border-radius: 10px; padding: 14px; text-align: center; color: #7A6245; font-size: 12.5px; font-weight: 600;">
          No supporting documents/photos attached.
        </div>
      </div>

      <!-- Owner Remarks & Decision Form -->
      <div style="border-top: 1px solid rgba(166, 180, 204, 0.25); padding-top: 16px;">
        <input type="hidden" id="mdlReportId" value="">
        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 6px;">
          <label for="mdlReportRemarks" style="font-size: 12px; font-weight: 800; color: #302313;">Owner Remarks / Decision Notes</label>
          <span id="mdlReportReviewedMeta" style="font-size: 11.5px; color: var(--text-muted); font-weight: 600;">Not yet reviewed</span>
        </div>
        <textarea id="mdlReportRemarks" class="clay-input" rows="3" placeholder="Write approval conditions, lease addendum notes, or reason for rejection..." style="width: 100%; resize: vertical; font-size: 13.5px; padding: 10px 12px;"></textarea>

        <!-- Action Buttons Row (Active / Pending Review State) -->
        <div id="mdlReportActionButtons" class="report-decision-actions">
          <button type="button" id="btnReportApprove" class="report-action-btn report-action-btn--approve" onclick="handleReportDecision('Approved')" style="display:inline-flex;align-items:center;justify-content:center;gap:6px;width:100%;"><i data-lucide="check" class="w-4 h-4" aria-hidden="true"></i> Approve</button>
          <button type="button" id="btnReportReject" class="report-action-btn report-action-btn--reject" onclick="handleReportDecision('Rejected')" style="display:inline-flex;align-items:center;justify-content:center;gap:6px;width:100%;"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i> Reject</button>
        </div>

        <!-- Read-Only Reviewed Actions: Single Neutral Close Button -->
        <div id="mdlReportReviewedActions" style="display: none; justify-content: flex-end; margin-top: 14px;">
          <button type="button" id="btnReportCloseOnly" class="clay-btn clay-btn-secondary" onclick="closeReportDetailsModal()" style="padding: 9px 24px; font-size: 13px; font-weight: 700; min-width: 90px;">Close</button>
        </div>
      </div>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: EXPANDED TENANT DETAILS & PRIVACY (LANDLORD UI)
       Displays: Complete Info (Emergency contacts, 1 family occupant breakdown).
       ID Display: Tenant's uploaded Valid ID image is immediately visible.
       STRICT PRIVACY: Live Face Scan photo is strictly excluded from UI.
       ===================================================================== -->
  <!-- =====================================================================
       MODAL: TARARENT REBUILT TENANT INFORMATION VIEW (MATCHING IMAGE_56DA2C)
       ===================================================================== -->
  <div class="modal-backdrop" id="tenantDetailsModal" onclick="if(event.target === this) closeModal('tenantDetailsModal')">
    <div class="td-modal-dialog" onclick="event.stopPropagation()">
      
      <!-- Close "X" Button -->
      <button type="button" 
              class="td-modal-close-btn"
              onclick="closeModal('tenantDetailsModal')" 
              title="Close" 
              aria-label="Close">
        <i data-lucide="x" class="w-5 h-5" style="pointer-events: none;" aria-hidden="true"></i>
      </button>

      <!-- 1. HEADER & OCCUPANCY STATUS LAYOUT -->
      <div class="td-modal-header">
        <div>
          <!-- Large, bold Unit Number -->
          <h1 id="tdModalUnitNumber" class="td-modal-unit-title">
            UNIT 1
          </h1>
          <!-- Subunit details directly below it -->
          <p id="tdModalUnitDetails" class="td-modal-unit-subtitle">
            1 BR | 1 CR
          </p>
        </div>
        <!-- Occupancy Badge -->
        <div>
          <span id="tdModalOccupancyBadge" class="td-badge-pill td-badge-success">
            OCCUPIED
          </span>
        </div>
      </div>

      <!-- 2. TOP CARD: TENANT INFORMATION (FULL WIDTH) -->
      <div style="margin-bottom: 24px;">
        <!-- Section Title above Card -->
        <div class="td-section-label">
          TENANT INFORMATION
        </div>

        <!-- Full-Width Warm Clay Container -->
        <div class="td-clay-card" style="padding: 24px 26px;">
          <!-- Top Row: Avatar, Identity & Move-in Date -->
          <div class="td-personal-top">
            <div class="td-personal-identity">
              <!-- Circular Avatar -->
              <div id="tdModalAvatarBox" class="td-avatar-box">
                <img id="tdModalAvatarImg" src="" alt="Tenant photo" style="width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: none;" />
                <span id="tdModalAvatarInitial" class="td-avatar-initial">T</span>
              </div>
              <div>
                <h2 id="tdModalTenantName" class="td-tenant-name">
                  JANE DOE
                </h2>
                <div class="td-tenant-role" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                  <span>TENANT</span>
                  <span id="tdModalUsername" style="font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 11px; font-weight: 800; padding: 2px 8px; border-radius: 999px; background: rgba(74, 55, 40, 0.12); color: #4A3728; display: none;"></span>
                </div>
              </div>
            </div>

            <!-- Top Right Move-in Date Badge -->
            <div class="td-move-in-badge">
              <div id="tdModalMoveInDate" class="td-move-in-date">
                08/11/2026
              </div>
              <div class="td-move-in-label">
                date of move in
              </div>
            </div>
          </div>

          <!-- Personal & Emergency Columns -->
          <div class="td-personal-columns">
            <!-- Left Column: Personal Contact Info -->
            <div class="td-info-list">
              <div class="td-info-item">
                <span class="td-info-label">Birthday:</span>
                <span id="tdModalBirthday" class="td-info-val">-</span>
              </div>
              <div class="td-info-item">
                <span class="td-info-label">Phone No.:</span>
                <span id="tdModalPhone" class="td-info-val">-</span>
              </div>
              <div class="td-info-item">
                <span class="td-info-label">Email Address:</span>
                <span id="tdModalEmail" class="td-info-val">-</span>
              </div>
            </div>

            <!-- Center Divider -->
            <div class="td-vertical-divider"></div>

            <!-- Right Column: Emergency Contact -->
            <div>
              <div class="td-subcard-title">
                <i data-lucide="phone-call" style="width: 14px; height: 14px; color: #5C462D;" aria-hidden="true"></i>
                <span>Emergency Contact</span>
              </div>
              <div class="td-info-list">
                <div class="td-info-item">
                  <span class="td-info-label">NAME:</span>
                  <span id="tdModalEmergencyName" class="td-info-val">-</span>
                </div>
                <div class="td-info-item">
                  <span class="td-info-label">RELATIONSHIP:</span>
                  <span id="tdModalEmergencyRel" class="td-info-val">-</span>
                </div>
                <div class="td-info-item">
                  <span class="td-info-label">CONTACT NO.:</span>
                  <span id="tdModalEmergencyPhone" class="td-info-val">-</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- 3. BOTTOM CARDS: SPLIT GRID LAYOUT (IDENTIFICATION & BILLING) -->
      <div class="td-bottom-grid">
        
        <!-- LEFT CARD: TENANT IDENTIFICATION INFORMATION -->
        <div>
          <div class="td-section-label">
            TENANT IDENTIFICATION INFORMATION
          </div>
          <div class="td-clay-card td-id-card-content">
            <!-- Status Row -->
            <div class="td-id-status-row">
              <span style="font-size: 13.5px; font-weight: 800; color: #3A2C1D; text-transform: uppercase;">STATUS:</span>
              <span id="tdModalIdStatusBadge" class="td-badge-pill td-badge-success">
                VERIFIED
              </span>
            </div>

            <!-- Dynamic ID Details Container (Conditional Rendering with Unverified Privacy Masking) -->
            <div id="tdModalIdDetailsContainer">
              <?php if (!empty($tenant) && (int)($tenant['is_verified'] ?? 0) === 1): ?>
                <!-- ID Icon, Type, and [view id] Button -->
                <div id="tdModalVerifiedIdSection" class="td-verified-id-box">
                  <!-- Illustrated ID Card Icon -->
                  <svg class="w-16 h-12 flex-shrink-0 drop-shadow-sm" viewBox="0 0 72 52" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" style="width: 60px; height: 44px; flex-shrink: 0;">
                    <rect x="2" y="2" width="68" height="48" rx="8" fill="#F8E5E5" stroke="#1A120B" stroke-width="2.5"/>
                    <rect x="2" y="2" width="68" height="14" rx="8" fill="#F47272" stroke="#1A120B" stroke-width="2.5"/>
                    <rect x="8" y="20" width="20" height="24" rx="4" fill="#FFFFFF" stroke="#1A120B" stroke-width="2"/>
                    <circle cx="18" cy="27" r="3.5" fill="#1A120B"/>
                    <path d="M11 40c0-3.5 3-5 7-5s7 1.5 7 5" stroke="#1A120B" stroke-width="2" stroke-linecap="round" fill="#1A120B"/>
                    <text x="33" y="28" font-family="sans-serif" font-weight="900" font-size="9" fill="#1A120B">ID</text>
                    <line x1="45" y1="26" x2="62" y2="26" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                    <line x1="33" y1="34" x2="62" y2="34" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                    <line x1="33" y1="40" x2="54" y2="40" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                  </svg>

                  <!-- ID Type and [view id] clickable button -->
                  <div>
                    <div id="tdModalIdType" class="td-id-type-title">
                      <?= htmlspecialchars($tenant['id_type'] ?? 'PhilSys ID') ?>
                    </div>
                    <button type="button" 
                            id="tdModalBtnViewId" 
                            onclick="viewTenantIdImage()" 
                            class="td-btn-view-id">
                      <i data-lucide="eye" style="width: 13px; height: 13px;" aria-hidden="true"></i>
                      <span>[view id]</span>
                    </button>
                  </div>
                </div>
              <?php else: ?>
                <!-- Unverified Fallback Placeholder (No <a> tags, no modal triggers) -->
                <div id="tdModalUnverifiedIdSection" class="td-id-locked-box">
                  <div style="display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 800; color: #3A2C1D;">
                    <span id="tdModalHiddenIdPlaceholder">ID Hidden (Pending Verification)</span>
                  </div>
                  <p style="font-size: 11.5px; color: #5C462D; margin: 4px 0 0 0; font-weight: 600;">
                    Identification documents are locked until account verification is complete.
                  </p>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- RIGHT CARD: BILLING INFORMATION -->
        <div>
          <div class="td-section-label">
            BILLING INFORMATION
          </div>
          <div class="td-clay-card td-billing-content">
            <!-- Top Row: Payment Status, Standing & Deposit Status -->
            <div class="td-billing-status-group">
              <div class="td-billing-status-row">
                <span style="font-size: 12.5px; font-weight: 800; color: #3A2C1D; text-transform: uppercase;">PAYMENT STATUS:</span>
                <span id="tdModalPaymentStatusBadge" class="td-badge-pill td-badge-success">
                  PAID
                </span>
              </div>
              <div class="td-billing-status-row">
                <span style="font-size: 12.5px; font-weight: 800; color: #3A2C1D; text-transform: uppercase;">STANDING:</span>
                <span id="tdModalLateStatusBadge" class="td-badge-pill td-badge-success">
                  UP TO DATE
                </span>
              </div>
              <div class="td-billing-status-row">
                <span id="tdModalDepositLabel" style="font-size: 12.5px; font-weight: 800; color: #3A2C1D; text-transform: uppercase;">
                  DEPOSIT: PHP 3000
                </span>
                <span id="tdModalDepositStatusBadge" class="td-badge-pill td-badge-success">
                  DONE
                </span>
              </div>
              <div class="td-billing-status-row" id="tdModalAdvanceCreditRow" style="display: none;">
                <span style="font-size: 12.5px; font-weight: 800; color: #166534; text-transform: uppercase;">ADVANCE CREDIT:</span>
                <span id="tdModalAdvanceCreditBadge" class="td-badge-pill td-badge-success" style="text-transform: none;">
                  +₱0.00
                </span>
              </div>
            </div>

            <!-- Divider -->
            <div class="td-billing-divider"></div>

            <!-- Bottom Rows Grid -->
            <div class="td-billing-metrics-grid">
              <!-- MONTHLY RATE -->
              <div>
                <div class="td-metric-label">
                  MONTHLY RATE:
                </div>
                <div id="tdModalMonthlyRate" class="td-metric-val">
                  ₱3,000.00
                </div>
              </div>

              <!-- CURRENT BALANCE -->
              <div>
                <div class="td-metric-label">
                  CURRENT BALANCE:
                </div>
                <div id="tdModalTotalAmount" class="td-metric-val td-metric-val-total">
                  ₱0.00
                </div>
              </div>

              <!-- TOTAL PAID (VERIFIED) -->
              <div>
                <div class="td-metric-label">
                  TOTAL PAID:
                </div>
                <div id="tdModalTotalPaid" class="td-metric-val">
                  ₱0.00
                </div>
              </div>

              <!-- NEXT DUE DATE -->
              <div>
                <div class="td-metric-label td-label-due">
                  NEXT DUE DATE:
                </div>
                <div id="tdModalDueDate" class="td-metric-val">
                  --/--/--
                </div>
              </div>

              <!-- PAID ON -->
              <div>
                <div class="td-metric-label">
                  LAST PAID ON:
                </div>
                <div id="tdModalPaidOnDate" class="td-metric-val">
                  --/--/--
                </div>
              </div>

              <!-- PROOF OF PAYMENT THUMBNAIL BOX -->
              <div>
                <div class="td-metric-label">
                  PROOF OF PAYMENT:
                </div>
                <div id="tdModalReceiptThumbnail" 
                     onclick="viewTenantReceiptPhoto()" 
                     class="td-btn-view-receipt"
                     title="View Proof of Payment Photo">
                  <i data-lucide="eye" style="width: 14px; height: 14px; color: #1E160E;" aria-hidden="true"></i>
                  <span id="tdModalReceiptBtnLabel">VIEW PHOTO</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Footer Actions: Retain Move-Out / Settlement and Close Buttons -->
      <div class="td-modal-footer">
        <button type="button" class="td-btn-close" onclick="closeModal('tenantDetailsModal')">
          Close
        </button>
        <button type="button" id="tdBtnDelete" class="td-btn-moveout">
          <i data-lucide="log-out" class="w-4 h-4" aria-hidden="true"></i>
          <span>Mark as Moved Out</span>
        </button>
      </div>
    </div>
  </div>

  <!-- LIGHTBOX MODAL: FULL VALID ID IMAGE PREVIEW -->
  <div class="modal-backdrop" id="viewIdImageModal" onclick="if(event.target === this) closeModal('viewIdImageModal')" style="display: none; align-items: center; justify-content: center; z-index: 99999;">
    <div class="relative max-w-2xl w-[95%] bg-white rounded-2xl p-5 sm:p-6 shadow-2xl" onclick="event.stopPropagation()" style="background: #ffffff; border-radius: 20px; max-width: 620px; width: 95%; padding: 24px; box-shadow: 0 25px 60px rgba(0,0,0,0.3);">
      <div class="flex justify-between items-center mb-4 pb-3 border-b border-gray-200" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0;">
        <h3 id="viewIdModalTitle" class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2" style="font-size: 16px; font-weight: 800; color: #0f172a; margin: 0; display: flex; align-items: center; gap: 8px;">
          <i data-lucide="id-card" class="w-5 h-5 text-gray-700"></i>
          <span>Uploaded Valid ID Image</span>
        </h3>
        <button type="button" class="modal-close-btn text-gray-400 hover:text-gray-700 w-9 h-9 rounded-full flex items-center justify-center cursor-pointer border-0" onclick="closeModal('viewIdImageModal')" title="Close" aria-label="Close">
          <i data-lucide="x" class="w-5 h-5" aria-hidden="true"></i>
        </button>
      </div>
      <div id="viewIdModalBody" class="text-center p-2">
        <img id="viewIdModalImg" src="" alt="Valid ID" class="max-w-full max-h-[75vh] rounded-lg mx-auto object-contain shadow-sm" style="max-width: 100%; max-height: 75vh; object-fit: contain; border-radius: 8px; margin: 0 auto; display: block;">
        <div id="viewIdModalEmpty" class="hidden py-10 text-gray-500 text-sm font-semibold" style="display: none; padding: 40px 16px; color: #5C462D; font-size: 14px; font-weight: 600;">
          No valid ID photo available.
        </div>
      </div>
    </div>
  </div>

  <!-- LIGHTBOX MODAL: FULL PROOF OF PAYMENT RECEIPT PREVIEW -->
  <div class="modal-backdrop" id="viewReceiptImageModal" onclick="if(event.target === this) closeModal('viewReceiptImageModal')" style="display: none; align-items: center; justify-content: center; z-index: 99999;">
    <div class="relative max-w-2xl w-[95%] bg-white rounded-2xl p-5 sm:p-6 shadow-2xl" onclick="event.stopPropagation()" style="background: #ffffff; border-radius: 20px; max-width: 680px; width: 95%; padding: 24px; box-shadow: 0 25px 60px rgba(0,0,0,0.3);">
      <div class="flex justify-between items-center mb-4 pb-3 border-b border-gray-200" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0;">
        <h3 id="viewReceiptModalTitle" class="text-base sm:text-lg font-bold text-gray-900 flex items-center gap-2" style="font-size: 16px; font-weight: 800; color: #0f172a; margin: 0; display: flex; align-items: center; gap: 8px;">
          <i data-lucide="receipt" class="w-5 h-5 text-gray-700"></i>
          <span>Proof of Payment Receipt</span>
        </h3>
        <button type="button" class="modal-close-btn text-gray-400 hover:text-gray-700 w-9 h-9 rounded-full flex items-center justify-center cursor-pointer border-0" onclick="closeModal('viewReceiptImageModal')" title="Close" aria-label="Close">
          <i data-lucide="x" class="w-5 h-5" aria-hidden="true"></i>
        </button>
      </div>
      <div id="viewReceiptModalBody" class="text-center p-2" style="min-height: 160px; display: flex; align-items: center; justify-content: center; flex-direction: column;">
        <img id="viewReceiptModalImg" src="" alt="Proof of Payment" class="max-w-full max-h-[75vh] rounded-lg mx-auto object-contain shadow-sm" style="max-width: 100%; max-height: 75vh; width: auto; height: auto; object-fit: contain; display: block; margin: 0 auto; border-radius: 8px;">
        <div id="viewReceiptModalEmpty" class="hidden py-10 text-gray-500 text-sm font-semibold" style="display: none; padding: 40px 16px; color: #5C462D; font-size: 14px; font-weight: 600;">
          No proof of payment photo available.
        </div>
      </div>
    </div>
  </div>

  <!-- LIGHTBOX MODAL: FULL MAINTENANCE TICKET PHOTO PREVIEW -->
  <div class="modal-backdrop hidden" id="ticketPhotoLightboxModal" onclick="if(event.target === this) { event.stopPropagation(); closeTicketPhotoLightbox(); }" style="display: none; align-items: center; justify-content: center; background: rgba(15, 23, 42, 0.85); backdrop-filter: blur(4px); z-index: 100050; position: fixed; inset: 0; padding: 20px;" role="dialog" aria-modal="true" aria-labelledby="ticketPhotoLightboxTitle">
    <div onclick="event.stopPropagation()" style="position: relative; max-width: 94vw; max-height: 92vh; background: #ffffff; border-radius: 16px; padding: 14px 16px 16px; box-shadow: 0 25px 60px rgba(0,0,0,0.45); display: flex; flex-direction: column; align-items: center;">
      <div style="width: 100%; display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 12px; padding-bottom: 10px; border-bottom: 1px solid #e2e8f0;">
        <h3 id="ticketPhotoLightboxTitle" style="font-size: 15px; font-weight: 800; color: #3E2723; margin: 0; display: flex; align-items: center; gap: 8px;">
          <i data-lucide="image" class="w-4 h-4" style="color: #9A7B4F;" aria-hidden="true"></i>
          <span>Ticket Attachment Preview</span>
        </h3>
        <button type="button" id="btnCloseTicketPhotoLightbox" onclick="event.stopPropagation(); closeTicketPhotoLightbox();" title="Close photo preview (Esc)" aria-label="Close photo preview" style="width: 34px; height: 34px; border-radius: 999px; border: 1px solid #e2e8f0; background: #FAF5EC; color: #3E2723; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; font-weight: 800;">
          <i data-lucide="x" class="w-4 h-4" style="pointer-events: none;" aria-hidden="true"></i>
        </button>
      </div>
      <div style="display: flex; align-items: center; justify-content: center; min-width: 240px; min-height: 160px;">
        <img id="ticketPhotoLightboxImg" src="" alt="Ticket Attachment Full Preview" style="max-width: 90vw; max-height: 85vh; width: auto; height: auto; object-fit: contain; border-radius: 10px; display: block;">
        <div id="ticketPhotoLightboxEmpty" style="display: none; padding: 36px 24px; text-align: center; color: #7A6245; font-size: 14px; font-weight: 700;">
          Photo unavailable
        </div>
      </div>
    </div>
  </div>

  <!-- LIGHTBOX MODAL: FULL REPORT ATTACHMENT PHOTO PREVIEW -->
  <div class="modal-backdrop hidden" id="reportPhotoLightboxModal" onclick="if(event.target === this) { event.stopPropagation(); closeReportPhotoLightbox(); }" style="display: none; align-items: center; justify-content: center; background: rgba(15, 23, 42, 0.85); backdrop-filter: blur(4px); z-index: 100060; position: fixed; inset: 0; padding: 20px;" role="dialog" aria-modal="true" aria-labelledby="reportPhotoLightboxTitle">
    <div onclick="event.stopPropagation()" style="position: relative; max-width: 94vw; max-height: 92vh; background: #ffffff; border-radius: 16px; padding: 14px 16px 16px; box-shadow: 0 25px 60px rgba(0,0,0,0.45); display: flex; flex-direction: column; align-items: center; border: 2px solid #B89B72;">
      <div style="width: 100%; display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 12px; padding-bottom: 10px; border-bottom: 1px solid #E8D8B0;">
        <h3 id="reportPhotoLightboxTitle" style="font-size: 15px; font-weight: 800; color: #3E2723; margin: 0; display: flex; align-items: center; gap: 8px;">
          <i data-lucide="image" class="w-4 h-4" style="color: #9A7B4F;" aria-hidden="true"></i>
          <span>Supporting Photo Preview</span>
        </h3>
        <button type="button" id="btnCloseReportPhotoLightbox" onclick="event.stopPropagation(); closeReportPhotoLightbox();" title="Close photo preview (Esc)" aria-label="Close photo preview" style="width: 34px; height: 34px; border-radius: 999px; border: 1px solid #E8D8B0; background: #FAF5EC; color: #3E2723; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; font-weight: 800;">
          <i data-lucide="x" class="w-4 h-4" style="pointer-events: none;" aria-hidden="true"></i>
        </button>
      </div>
      <div style="display: flex; align-items: center; justify-content: center; min-width: 240px; min-height: 160px;">
        <img id="reportPhotoLightboxImg" src="" alt="Report Attachment Full Preview" style="max-width: 90vw; max-height: 85vh; width: auto; height: auto; object-fit: contain; border-radius: 10px; display: block;">
        <div id="reportPhotoLightboxEmpty" style="display: none; padding: 36px 24px; text-align: center; color: #7A6245; font-size: 14px; font-weight: 700;">
          Photo unavailable
        </div>
      </div>
    </div>
  </div>

  <!-- =====================================================================
       ARCHIVED TENANT POPUP MODAL (EXPANDED 60-30-10 WITH FULL HISTORY)
       ===================================================================== -->
  <div id="archivedTenantModal"
       class="modal-backdrop fixed inset-0 z-[99999] hidden flex items-center justify-center bg-black/60 backdrop-blur-sm p-4 sm:p-6"
       style="z-index: 99999 !important; position: fixed !important; inset: 0 !important;"
       onclick="if (event.target === this) closeModal('archivedTenantModal')"
       role="dialog"
       aria-modal="true"
       aria-labelledby="archivedModalTitle">
    
    <div class="relative w-full max-w-4xl rounded-2xl shadow-2xl overflow-hidden border-2 border-[#B89B72] bg-[#F5F0E6] transition-all transform my-auto"
         onclick="event.stopPropagation()">
      
      <!-- 30% Secondary Color: Medium Brown Header Area -->
      <div class="bg-[#B89B72] px-6 py-4 flex items-center justify-between border-b-2 border-[#9A7B4F]">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-[#4A3728]/15 border border-[#4A3728]/30 flex items-center justify-center text-[#4A3728]">
            <i data-lucide="archive" class="w-5 h-5 pointer-events-none"></i>
          </div>
          <div>
            <h3 id="archivedModalTitle" class="text-lg font-extrabold text-[#4A3728] leading-tight">Archived Tenant Details</h3>
            <p class="text-xs font-semibold text-[#4A3728]/80">Full resident profile, payment ledger &amp; maintenance history</p>
          </div>
        </div>
        
        <!-- 10% Dark Brown Close 'X' Button -->
        <button type="button"
                onclick="closeModal('archivedTenantModal')"
                class="modal-close-btn w-9 h-9 rounded-full bg-[#4A3728] hover:bg-[#382618] text-[#F5F0E6] flex items-center justify-center transition shadow-md focus:outline-none focus:ring-2 focus:ring-[#4A3728]/50 cursor-pointer"
                title="Close modal (Esc)"
                aria-label="Close modal">
          <i data-lucide="x" class="w-5 h-5 pointer-events-none"></i>
        </button>
      </div>

      <!-- Scrollable Body Container (max-h-[80vh] overflow-y-auto) -->
      <div class="p-6 bg-[#F5F0E6] overflow-y-auto max-h-[80vh] space-y-6">

        <!-- Loading Spinner State -->
        <div id="archivedModalLoading" class="py-16 text-center">
          <div class="w-12 h-12 border-4 border-[#B89B72]/30 border-t-[#4A3728] rounded-full animate-spin mx-auto mb-4"></div>
          <p class="text-sm font-extrabold text-[#4A3728]">Loading tenant archive &amp; historical records...</p>
          <p class="text-xs text-[#4A3728]/70 mt-1">Retrieving profile, payment ledger, and maintenance tickets</p>
        </div>

        <!-- Error State -->
        <div id="archivedModalError" class="hidden py-12 px-6 text-center bg-[#FAF5EC] rounded-xl border border-red-300">
          <div class="w-12 h-12 rounded-full bg-red-100 text-red-700 flex items-center justify-center mx-auto mb-3">
            <i data-lucide="alert-circle" class="w-6 h-6"></i>
          </div>
          <p id="archivedModalErrorMessage" class="text-sm font-bold text-red-700">Failed to load tenant record.</p>
          <button type="button" onclick="retryFetchArchivedTenant()" class="mt-4 px-4 py-2 text-xs font-bold rounded-lg bg-[#B89B72] text-[#4A3728] hover:bg-[#a88b62] transition shadow-xs">
            Retry
          </button>
        </div>

        <!-- Dynamic Content Body (Hidden while loading) -->
        <div id="archivedModalBodyContent" class="space-y-6" style="display: none;">

          <!-- SECTION 1: FULL PROFILE INFORMATION -->
          <div class="rounded-xl border border-[#B89B72]/40 bg-[#FAF5EC] p-5 shadow-sm">
            <div class="flex items-center gap-2.5 pb-3 mb-4 border-b border-[#B89B72]/30">
              <div class="w-8 h-8 rounded-lg bg-[#B89B72]/20 text-[#4A3728] flex items-center justify-center">
                <i data-lucide="user" class="w-4 h-4"></i>
              </div>
              <div>
                <h4 class="text-sm font-extrabold text-[#4A3728] uppercase tracking-wider">Full Profile Information</h4>
                <p class="text-[11px] text-[#4A3728]/70">Personal identity and lease arrangement details</p>
              </div>
            </div>

            <!-- Primary Profile Header Card -->
            <div class="flex items-center gap-4 mb-4 pb-4 border-b border-[#B89B72]/20">
              <div id="archivedModalAvatarContainer" class="flex-shrink-0">
                <div class="w-14 h-14 rounded-full bg-[#B89B72] text-[#4A3728] font-black text-xl flex items-center justify-center border-2 border-[#4A3728]/20 shadow-sm">
                  T
                </div>
              </div>
              <div class="min-w-0 flex-1">
                <div class="flex items-center gap-2 flex-wrap mb-1">
                  <h4 id="archivedModalTenantName" class="text-lg font-black text-[#4A3728] truncate">Tenant Name</h4>
                  <span id="archivedModalUsernameBadge" class="px-2 py-0.5 text-xs font-bold rounded-md bg-[#E8D8B0] text-[#4A3728] border border-[#B89B72]">@RC001</span>
                  <span id="archivedModalStatusBadge" class="px-2 py-0.5 text-[11px] font-bold rounded-full bg-[#DE7C5A]/20 text-[#8A3816] border border-[#DE7C5A]/40 uppercase tracking-wide">Archived</span>
                </div>
                <div class="flex items-center gap-2 text-xs text-[#4A3728]/80 flex-wrap">
                  <span>Assigned Unit:</span>
                  <span id="archivedModalUnitBadge" class="font-extrabold text-[#4A3728]">Unit N/A</span>
                  <span class="text-[#B89B72]">•</span>
                  <span id="archivedModalDeletedDate">Archived record</span>
                </div>
              </div>
            </div>

            <!-- Profile Fields Grid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Tenant Name</span>
                <p id="archivedModalName" class="text-xs font-bold text-[#4A3728] truncate">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Unit Number</span>
                <p id="archivedModalUnit" class="text-xs font-bold text-[#4A3728]">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Email Address</span>
                <p id="archivedModalEmail" class="text-xs font-bold text-[#4A3728] truncate">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Contact Number</span>
                <p id="archivedModalContact" class="text-xs font-bold text-[#4A3728]">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Date of Moving In</span>
                <p id="archivedModalMoveIn" class="text-xs font-bold text-[#4A3728]">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Move-Out Date</span>
                <p id="archivedModalMoveOut" class="text-xs font-bold text-[#92400E]">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Monthly Rent</span>
                <p id="archivedModalRent" class="text-xs font-bold text-[#4A3728]">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Date of Birth</span>
                <p id="archivedModalBirthday" class="text-xs font-bold text-[#4A3728]">—</p>
              </div>
              <div class="p-3 rounded-lg bg-[#FFFDF9] border border-[#B89B72]/30 shadow-xs">
                <span class="block text-[10.5px] font-bold uppercase tracking-wider text-[#4A3728]/70 mb-0.5">Emergency Contact</span>
                <p id="archivedModalEmergency" class="text-xs font-bold text-[#4A3728] truncate">—</p>
              </div>
            </div>
          </div>

          <!-- SECTION 2: PAYMENT HISTORY -->
          <div class="rounded-xl border border-[#B89B72]/40 bg-[#FAF5EC] p-5 shadow-sm">
            <div class="flex items-center justify-between pb-3 mb-4 border-b border-[#B89B72]/30">
              <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-[#B89B72]/20 text-[#4A3728] flex items-center justify-center">
                  <i data-lucide="receipt" class="w-4 h-4"></i>
                </div>
                <div>
                  <h4 class="text-sm font-extrabold text-[#4A3728] uppercase tracking-wider">Payment History</h4>
                  <p class="text-[11px] text-[#4A3728]/70">Complete financial ledger &amp; payment receipts</p>
                </div>
              </div>
              <span id="archivedModalPaymentCount" class="px-2.5 py-1 text-xs font-bold rounded-full bg-[#E8D8B0] text-[#4A3728] border border-[#B89B72]">
                0 Records
              </span>
            </div>

            <div class="overflow-x-auto rounded-lg border border-[#B89B72]/30 bg-[#FFFDF9]">
              <table class="w-full text-left text-xs" style="border-collapse: collapse;">
                <thead>
                  <tr class="bg-[#F5EEDD] text-[#4A3728] font-bold border-b border-[#B89B72]/30">
                    <th class="py-2.5 px-3">Billing Cycle / Pay For</th>
                    <th class="py-2.5 px-3">Amount Due</th>
                    <th class="py-2.5 px-3">Amount Paid</th>
                    <th class="py-2.5 px-3">Due Date</th>
                    <th class="py-2.5 px-3">Payment Date</th>
                    <th class="py-2.5 px-3">Method</th>
                    <th class="py-2.5 px-3">Status</th>
                  </tr>
                </thead>
                <tbody id="archivedModalPaymentsList" class="divide-y divide-[#B89B72]/20 text-[#4A3728]">
                  <!-- Dynamically generated via JavaScript -->
                </tbody>
              </table>
            </div>
          </div>

          <!-- SECTION 3: MAINTENANCE HISTORY -->
          <div class="rounded-xl border border-[#B89B72]/40 bg-[#FAF5EC] p-5 shadow-sm">
            <div class="flex items-center justify-between pb-3 mb-4 border-b border-[#B89B72]/30">
              <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-[#B89B72]/20 text-[#4A3728] flex items-center justify-center">
                  <i data-lucide="wrench" class="w-4 h-4"></i>
                </div>
                <div>
                  <h4 class="text-sm font-extrabold text-[#4A3728] uppercase tracking-wider">Maintenance History</h4>
                  <p class="text-[11px] text-[#4A3728]/70">Service tickets, repair issues, and resolution notes</p>
                </div>
              </div>
              <span id="archivedModalTicketCount" class="px-2.5 py-1 text-xs font-bold rounded-full bg-[#E8D8B0] text-[#4A3728] border border-[#B89B72]">
                0 Requests
              </span>
            </div>

            <div class="overflow-x-auto rounded-lg border border-[#B89B72]/30 bg-[#FFFDF9]">
              <table class="w-full text-left text-xs" style="border-collapse: collapse;">
                <thead>
                  <tr class="bg-[#F5EEDD] text-[#4A3728] font-bold border-b border-[#B89B72]/30">
                    <th class="py-2.5 px-3">Ticket / Issue</th>
                    <th class="py-2.5 px-3">Category</th>
                    <th class="py-2.5 px-3">Priority</th>
                    <th class="py-2.5 px-3">Date Reported</th>
                    <th class="py-2.5 px-3">Status</th>
                    <th class="py-2.5 px-3">Cost</th>
                  </tr>
                </thead>
                <tbody id="archivedModalMaintenanceList" class="divide-y divide-[#B89B72]/20 text-[#4A3728]">
                  <!-- Dynamically generated via JavaScript -->
                </tbody>
              </table>
            </div>
          </div>

        </div> <!-- /#archivedModalBodyContent -->

        <!-- Modal Footer -->
        <div class="pt-4 flex items-center justify-end gap-3 border-t border-[#B89B72]/30">
          <button type="button"
                  onclick="closeModal('archivedTenantModal')"
                  class="px-6 py-2 text-xs font-extrabold rounded-xl bg-[#4A3728] hover:bg-[#382618] text-[#F5F0E6] shadow-sm transition cursor-pointer">
            Close
          </button>
        </div>

      </div> <!-- /.overflow-y-auto -->
    </div>
  </div>

  <!-- =====================================================================
       MODAL: ANIMATED ARCHIVED TENANT DETAILS & RESTORATION
       ===================================================================== -->
  <div class="modal-backdrop" id="archivedTenantDetailsModal" onclick="handleArchivedModalBackdropClick(event)">
    <div class="archived-modal-box" onclick="event.stopPropagation()">
      <input type="hidden" id="archivedModalTenantId" value="">

      <!-- Header: Avatar, Name, Username, Archived Badge, Close Button -->
      <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; border-bottom: 1px solid rgba(166, 180, 204, 0.25); padding-bottom: 16px;">
        <div style="display: flex; align-items: center; gap: 14px;">
          <div id="archivedModalAvatar" style="width: 50px; height: 50px; border-radius: 14px; background: linear-gradient(135deg, #64748b, #475569); color: #fff; font-weight: 800; font-size: 20px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-shadow: 0 4px 10px rgba(0,0,0,0.1);">
            T
          </div>
          <div>
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
              <h2 id="archivedDetailsModalName" style="font-size: 20px; font-weight: 800; color: #0f172a; margin: 0; line-height: 1.2;">Archived Tenant Name</h2>
              <span id="archivedModalUsernameBadge" style="font-size: 12px; font-weight: 700; color: #56380E; background: #F3E4C6; border: 1px solid rgba(181, 143, 83, 0.35); padding: 2px 8px; border-radius: 6px;">@RC001</span>
              <span class="clay-badge" style="background: #fee2e2; color: #991b1b; font-size: 11px; font-weight: 800; padding: 3px 10px;">ARCHIVED</span>
            </div>
            <p id="archivedModalDeletedDate" style="font-size: 12.5px; color: var(--text-muted); margin: 4px 0 0 0;">Account archived on -</p>
          </div>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('archivedTenantDetailsModal')" title="Close (Esc)" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <!-- Scrollable content sections -->
      <div style="display: flex; flex-direction: column; gap: 18px;">

        <!-- 1. PERSONAL INFORMATION & RENTAL INFORMATION (2 Columns) -->
        <div class="archived-info-grid" style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
          
          <!-- Card A: Personal Information -->
          <div style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); padding: 16px; box-shadow: var(--clay-sunken-shadow);">
            <div style="font-size: 12.5px; font-weight: 800; color: #0f172a; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
              <i data-lucide="user" class="w-4 h-4" aria-hidden="true"></i> Personal &amp; Contact Information
            </div>
            <div style="display: flex; flex-direction: column; gap: 8px; font-size: 13px;">
              <div><span style="color: var(--text-muted);">Full Name:</span> <strong id="archivedPersonalName" style="color: #0f172a;">-</strong></div>
              <div><span style="color: var(--text-muted);">Email Address:</span> <span id="archivedPersonalEmail" style="color: #334155; font-weight: 600;">-</span></div>
              <div><span style="color: var(--text-muted);">Contact Number:</span> <span id="archivedPersonalPhone" style="color: #334155; font-weight: 600;">-</span></div>
              <div><span style="color: var(--text-muted);">Complete Address:</span> <span id="archivedPersonalAddress" style="color: #334155; font-weight: 600;">-</span></div>
              <div><span style="color: var(--text-muted);">Date of Birth:</span> <strong id="archivedPersonalBirthday" style="color: #0f172a;">-</strong></div>
              <div><span style="color: var(--text-muted);">Emergency Contact:</span> <span id="archivedPersonalEmergency" style="color: #334155; font-weight: 600;">-</span></div>
              <div><span style="color: var(--text-muted);">Household Occupants:</span> <span id="archivedPersonalOccupants" style="color: #334155; font-weight: 600;">-</span></div>
            </div>
          </div>

          <!-- Card B: Rental Information -->
          <div style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); padding: 16px; box-shadow: var(--clay-sunken-shadow);">
            <div style="font-size: 12.5px; font-weight: 800; color: #0f172a; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
              <i data-lucide="home" class="w-4 h-4" aria-hidden="true"></i> Rental &amp; Move-Out Information
            </div>
            <div style="display: flex; flex-direction: column; gap: 8px; font-size: 13px;">
              <div><span style="color: var(--text-muted);">Assigned Unit:</span> <span class="clay-badge" id="archivedRentalUnit" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11.5px; padding: 2px 8px;">-</span></div>
              <div><span style="color: var(--text-muted);">Unit Assignment History:</span> <strong id="archivedRentalUnitHistory" style="color: #334155;">-</strong></div>
              <div><span style="color: var(--text-muted);">Rented Spaces:</span> <span id="archivedRentalSpaces" style="color: #334155; font-weight: 600;">None</span></div>
              <div><span style="color: var(--text-muted);">Monthly Rent:</span> <strong id="archivedRentalMonthlyRent" style="color: #0f172a;">₱3,000.00 / mo</strong></div>
              <div><span style="color: var(--text-muted);">Advance Deposit:</span> <strong id="archivedRentalDeposit" style="color: #047857;">₱3,000.00</strong></div>
              <div><span style="color: var(--text-muted);">Account Created:</span> <span id="archivedRentalCreatedAt" style="color: #334155; font-weight: 600;">-</span></div>
              <div><span style="color: var(--text-muted);">Date of Moving In:</span> <strong id="archivedRentalMoveIn" style="color: #0f172a;">-</strong></div>
              <div><span style="color: var(--text-muted);">Move-Out Date:</span> <strong id="archivedRentalMoveOut" style="color: #92400e;">-</strong></div>
              <div><span style="color: var(--text-muted);">Date Archived:</span> <span id="archivedRentalDeletedAt" style="color: #be123c; font-weight: 700;">-</span></div>
            </div>
          </div>

        </div>

        <!-- 2. ACCOUNT INFORMATION -->
        <div style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); padding: 14px 16px; box-shadow: var(--clay-sunken-shadow); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
          <div>
            <div style="font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">Username</div>
            <strong id="archivedAccountUsername" style="font-size: 14px; color: #0f172a;">@RC001</strong>
          </div>
          <div>
            <div style="font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">Account Status</div>
            <span class="clay-badge" id="archivedAccountRentalStatus" style="background: #fee2e2; color: #991b1b; font-weight: 800; font-size: 11.5px; padding: 3px 10px;">Archived (Moved Out)</span>
          </div>
          <div>
            <div style="font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">ID Verification</div>
            <span id="archivedAccountIdStatus" style="font-size: 12.5px; font-weight: 600; color: #059669;">Verified Government ID</span>
          </div>
        </div>

        <!-- 3. PAYMENT RECORDS (Historical Payments & Advance Deposit) -->
        <div>
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
            <div style="font-size: 13px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 6px;">
              <i data-lucide="credit-card" class="w-4 h-4" aria-hidden="true"></i> Previous Payment History &amp; Billing Records
            </div>
            <span id="archivedPaymentCountBadge" class="clay-badge" style="font-size: 11px; background: #f1f5f9; color: #475569; font-weight: 700;">
              0 Records
            </span>
          </div>

          <div style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); overflow: hidden; box-shadow: var(--clay-sunken-shadow); border: 1px solid rgba(166, 180, 204, 0.2);">
            <div style="overflow-x: auto; max-height: 240px; overflow-y: auto;">
              <table style="width: 100%; border-collapse: collapse; font-size: 12.5px; text-align: left;">
                <thead style="position: sticky; top: 0; z-index: 10;">
                  <tr style="border-bottom: 1.5px solid rgba(166, 180, 204, 0.3); background: #f1f5f9; color: var(--text-muted); font-weight: 700;">
                    <th style="padding: 9px 10px;">Billing Month</th>
                    <th style="padding: 9px 10px;">Type / Unit</th>
                    <th style="padding: 9px 10px;">Amount Due</th>
                    <th style="padding: 9px 10px;">Amount Paid</th>
                    <th style="padding: 9px 10px;">Payment Date</th>
                    <th style="padding: 9px 10px;">Payment Method</th>
                    <th style="padding: 9px 10px;">Status</th>
                    <th style="padding: 9px 10px; text-align: center; white-space: nowrap;">Receipt / Proof</th>
                  </tr>
                </thead>
                <tbody id="archivedPaymentsList">
                  <tr>
                    <td colspan="8" style="text-align: center; padding: 24px 14px; color: var(--text-muted);">
                      Loading payment records...
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- 4. MAINTENANCE TICKETS HISTORY -->
        <div>
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
            <div style="font-size: 13px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 6px;">
              <i data-lucide="wrench" class="w-4 h-4" aria-hidden="true"></i> Previous Maintenance Tickets
            </div>
            <span id="archivedTicketCountBadge" class="clay-badge" style="font-size: 11px; background: #f1f5f9; color: #475569; font-weight: 700;">
              0 Tickets
            </span>
          </div>

          <div id="archivedTicketsList" style="background: var(--clay-input-bg, #f8fafc); border-radius: var(--radius-md, 12px); padding: 12px; box-shadow: var(--clay-sunken-shadow); border: 1px solid rgba(166, 180, 204, 0.2); max-height: 240px; overflow-y: auto; display: flex; flex-direction: column; gap: 10px;">
            <div style="text-align: center; padding: 18px 12px; color: var(--text-muted); font-size: 12.5px;">
              Loading maintenance tickets...
            </div>
          </div>
        </div>

        <!-- 5. MODAL FOOTER & ARCHIVED TENANT FUNCTIONS -->
        <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px solid rgba(166, 180, 204, 0.25); padding-top: 16px; margin-top: 6px; flex-wrap: wrap; gap: 12px;">
          <div>
            <button type="button" id="btnPermanentDeleteArchived" class="btn-moveout-delete" style="padding: 9px 16px; font-size: 12.5px; margin: 0; display: inline-flex; align-items: center; gap: 6px;" onclick="submitPermanentDeleteArchived()">
              <i data-lucide="trash-2" class="w-4 h-4" aria-hidden="true"></i> Permanently Delete Account
            </button>
          </div>
          <div style="display: flex; gap: 10px; align-items: center;">
            <button type="button" class="clay-btn clay-btn-secondary" onclick="closeArchivedTenantModal()" style="padding: 10px 18px; font-size: 13px;">
              Close
            </button>
            <button type="button" id="btnRestoreArchivedAccount" class="clay-btn clay-btn-primary" style="padding: 10px 22px; font-size: 13px; font-weight: 800; background: linear-gradient(135deg, #059669, #047857); border-color: #047857;" onclick="submitRestoreArchivedAccount()">
              <span style="display:inline-flex;align-items:center;gap:6px;"><i data-lucide="rotate-ccw" class="w-4 h-4" aria-hidden="true"></i> Restore Account</span>
            </button>
          </div>
        </div>

      </div>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: OWNER PASSWORD CONFIRMATION FOR TENANT DELETION
       ===================================================================== -->
  <div class="modal-backdrop" id="ownerDeleteConfirmModal" onclick="handleOwnerDeleteBackdropClick(event)">
    <div class="owner-delete-modal-box" onclick="event.stopPropagation()">
      <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 16px;">
        <div style="display: flex; align-items: center; gap: 12px;">
          <div style="width: 44px; height: 44px; border-radius: 14px; background: linear-gradient(135deg, #ffe4e6, #fecdd3); color: #be123c; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-shadow: var(--clay-button-shadow);">
            <i data-lucide="shield-alert" class="w-5 h-5" aria-hidden="true"></i>
          </div>
          <div>
            <h2 id="ownerDeleteModalTitle" style="font-size: 18px; font-weight: 800; color: #0f172a; margin: 0; line-height: 1.25;">Confirm Tenant Account Deletion</h2>
            <p style="font-size: 12.5px; color: var(--text-muted); margin: 2px 0 0 0;">Owner password verification is required before proceeding</p>
          </div>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('ownerDeleteConfirmModal')" title="Close (Esc)" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <!-- Target Tenant Context Box -->
      <div id="ownerDeleteTenantCard" style="background: var(--clay-input-bg); border: 1px solid rgba(166, 180, 204, 0.35); border-radius: 12px; padding: 12px 14px; margin-bottom: 14px;">
        <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.4px; color: var(--text-muted); margin-bottom: 4px;">Target Tenant Account</div>
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap;">
          <span id="ownerDeleteTargetName" style="font-size: 15px; font-weight: 800; color: #0f172a;">Tenant Name</span>
          <span id="ownerDeleteTargetMeta" class="clay-badge" style="background: #e2e8f0; color: #334155; font-size: 11px; font-weight: 700;">ID #0</span>
        </div>
      </div>

      <!-- Permanent Action Warning -->
      <div style="background: #fff1f2; border: 1.5px solid #fecdd3; border-radius: 12px; padding: 12px 14px; margin-bottom: 16px; display: flex; align-items: flex-start; gap: 10px;">
        <span style="line-height: 1.2; flex-shrink: 0; color: #be123c;"><i data-lucide="alert-triangle" class="w-4 h-4" aria-hidden="true"></i></span>
        <p id="ownerDeleteWarningText" style="margin: 0; font-size: 12.5px; color: #881337; line-height: 1.45; font-weight: 600;">
          Deleting this tenant account is a permanent action and cannot be undone.
        </p>
      </div>

      <form id="ownerDeleteConfirmForm" onsubmit="event.preventDefault(); executeVerifiedTenantDeletion();">
        <div class="form-group" style="margin-bottom: 12px;">
          <label class="form-label" for="ownerDeletePasswordInput">Owner Account Password <span class="req">*</span></label>
          <div style="position: relative; width: 100%; display: flex; align-items: center;">
            <input type="password"
                   id="ownerDeletePasswordInput"
                   name="owner_password"
                   class="clay-input"
                   placeholder="Enter your current owner password"
                   autocomplete="current-password"
                   required
                   style="width: 100%; padding-right: 42px; box-sizing: border-box;"
                   oninput="clearOwnerDeletePasswordError()">
            <button type="button"
                    id="btnToggleOwnerDeletePass"
                    onclick="toggleOwnerDeletePasswordVisibility()"
                    aria-label="Show password"
                    title="Show Password"
                    style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: transparent; border: none; color: #5C4028; cursor: pointer; padding: 4px; display: inline-flex; align-items: center; justify-content: center; z-index: 2;">
              <i data-lucide="eye" style="width: 18px; height: 18px; pointer-events: none;" aria-hidden="true"></i>
            </button>
          </div>
        </div>

        <div id="ownerDeleteErrorAlert" style="display: none; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; border-radius: 10px; padding: 10px 12px; font-size: 12.5px; font-weight: 700; margin-bottom: 14px; line-height: 1.4;"></div>

        <div style="display: flex; gap: 10px; margin-top: 16px;">
          <button type="button" id="btnCancelOwnerDelete" class="clay-btn clay-btn-secondary" style="flex: 1; padding: 11px;" onclick="closeOwnerDeleteConfirmModal()">
            Cancel
          </button>
          <button type="submit" id="btnConfirmOwnerDelete" class="clay-btn clay-btn-primary" style="flex: 1.4; padding: 11px; background: linear-gradient(135deg, #e11d48, #be123c); border-color: #be123c; color: #ffffff; font-weight: 800; box-shadow: 0 6px 16px rgba(225, 29, 72, 0.3);">
            <span style="display:inline-flex;align-items:center;gap:6px;"><i data-lucide="trash-2" class="w-4 h-4" aria-hidden="true"></i> Confirm Delete</span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- =====================================================================
       MODAL: CONFIRM TENANT MOVE-OUT & AUTOMATIC ARCHIVING AUDIT
       ===================================================================== -->
  <div class="modal-backdrop" id="moveOutConfirmModal" onclick="handleMoveOutBackdropClick(event)">
    <div class="moveout-modal-box" onclick="event.stopPropagation()">
      <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 16px;">
        <div style="display: flex; align-items: center; gap: 12px;">
          <div style="width: 44px; height: 44px; border-radius: 14px; background: linear-gradient(135deg, #F5D99E, #D8BD94); color: #56380E; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-shadow: var(--clay-button-shadow); border: 1px solid rgba(181, 143, 83, 0.4);">
            <i data-lucide="log-out" class="w-5 h-5" aria-hidden="true"></i>
          </div>
          <div>
            <h2 id="moModalTitle" style="font-size: 18px; font-weight: 800; color: #302313; margin: 0; line-height: 1.25;">Confirm Tenant Move-Out</h2>
            <p style="font-size: 12.5px; color: var(--text-muted); margin: 2px 0 0 0;">Verify payment settlement before automatic transfer to Archived Tenants</p>
          </div>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('moveOutConfirmModal')" title="Close (Esc)" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <!-- Target Tenant & Assigned Unit Context -->
      <div style="background: var(--clay-input-bg, #f8fafc); border: 1px solid rgba(181, 143, 83, 0.3); border-radius: 14px; padding: 14px 16px; margin-bottom: 14px;">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
          <div>
            <div style="font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.4px; color: var(--text-muted); margin-bottom: 3px;">Tenant &amp; Assigned Unit</div>
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
              <span id="moTenantName" style="font-size: 16px; font-weight: 800; color: #0f172a;">Tenant Name</span>
              <span id="moTenantUsername" style="font-size: 11.5px; font-weight: 700; color: #56380E; background: #F3E4C6; border: 1px solid rgba(181, 143, 83, 0.35); padding: 2px 8px; border-radius: 6px;">@RC000</span>
            </div>
          </div>
          <span id="moUnitBadge" class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.4); font-size: 12px; font-weight: 800; padding: 5px 12px;">Unit N/A</span>
        </div>
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 12px; padding-top: 10px; border-top: 1px dashed rgba(181, 143, 83, 0.28); flex-wrap: wrap;">
          <div style="font-size: 12px; color: var(--text-muted);">
            Move-In Date: <strong id="moMoveInDate" style="color: #0f172a;">—</strong>
          </div>
          <div style="display: flex; align-items: center; gap: 8px;">
            <label for="moMoveOutDate" style="font-size: 12px; font-weight: 700; color: #56380E; margin: 0;">Official Move-Out Date:</label>
            <input type="date" id="moMoveOutDate" class="clay-input" style="padding: 5px 10px; font-size: 12.5px; width: auto; height: auto;" required>
          </div>
        </div>
      </div>

      <!-- Loading Audit Indicator -->
      <div id="moLoadingState" style="display: flex; align-items: center; justify-content: center; gap: 10px; padding: 22px 12px; color: var(--text-muted); font-size: 13px;">
        <span class="clay-spinner" style="width: 18px; height: 18px; border-width: 2px;"></span>
        <span>Auditing outstanding bills and pending payment verifications...</span>
      </div>

      <!-- Settlement Audit Content -->
      <div id="moSettlementContainer" style="display: none;">
        <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.4px; color: #56380E; margin-bottom: 8px;">
          Financial &amp; Verification Status
        </div>

        <div class="moveout-audit-grid">
          <div style="background: #FFF9EE; border: 1px solid rgba(181, 143, 83, 0.35); border-radius: 12px; padding: 10px 12px; text-align: center;">
            <div style="font-size: 11px; color: var(--text-muted); font-weight: 700;">Unpaid / Overdue Bills</div>
            <div id="moUnpaidCount" style="font-size: 18px; font-weight: 800; color: #302313; margin-top: 2px;">0</div>
          </div>
          <div style="background: #FFF9EE; border: 1px solid rgba(181, 143, 83, 0.35); border-radius: 12px; padding: 10px 12px; text-align: center;">
            <div style="font-size: 11px; color: var(--text-muted); font-weight: 700;">Pending Verifications</div>
            <div id="moPendingCount" style="font-size: 18px; font-weight: 800; color: #302313; margin-top: 2px;">0</div>
          </div>
          <div style="background: #FFF9EE; border: 1px solid rgba(181, 143, 83, 0.35); border-radius: 12px; padding: 10px 12px; text-align: center;">
            <div style="font-size: 11px; color: var(--text-muted); font-weight: 700;">Outstanding Balance</div>
            <div id="moOutstandingBalance" style="font-size: 17px; font-weight: 800; color: #302313; margin-top: 2px;">₱0.00</div>
          </div>
        </div>

        <!-- Itemized Unsettled Obligations List -->
        <div id="moUnsettledListWrap" style="display: none; background: #fff; border: 1px solid #fecdd3; border-radius: 12px; overflow: hidden; margin-bottom: 12px;">
          <div style="background: #fff1f2; padding: 8px 12px; font-size: 11.5px; font-weight: 800; color: #9f1239; border-bottom: 1px solid #fecdd3;">
            Unsettled Bills &amp; Pending Receipts
          </div>
          <div id="moUnsettledList" style="max-height: 150px; overflow-y: auto; font-size: 12.5px;"></div>
        </div>

        <!-- Settlement Status / Warning Banner -->
        <div id="moWarningBanner" style="border-radius: 12px; padding: 12px 14px; margin-bottom: 14px; display: flex; align-items: flex-start; gap: 10px;">
          <span id="moWarningIcon" style="line-height: 1.2; flex-shrink: 0;"><i data-lucide="check-circle-2" class="w-4 h-4" aria-hidden="true"></i></span>
          <p id="moWarningText" style="margin: 0; font-size: 12.5px; line-height: 1.45; font-weight: 600;">
            Checking settlement...
          </p>
        </div>
      </div>

      <form id="moveOutConfirmForm" onsubmit="event.preventDefault(); submitMoveOutConfirmation();">
        <label style="display: flex; align-items: flex-start; gap: 10px; background: #FFFDF8; border: 1.5px solid rgba(181, 143, 83, 0.4); border-radius: 12px; padding: 12px 14px; cursor: pointer; margin-bottom: 12px;">
          <input type="checkbox" id="moSettlementConfirmCheckbox" style="margin-top: 2px; width: 16px; height: 16px; accent-color: #B58F53; flex-shrink: 0;">
          <span style="font-size: 12.5px; color: #302313; font-weight: 600; line-height: 1.45;">
            I confirm that the tenant is moving out on the selected date
          </span>
        </label>

        <!-- Landlord Password Verification Field -->
        <div class="form-group" style="margin-bottom: 14px;">
          <label class="form-label" for="moOwnerPasswordInput" style="font-size: 12.5px; font-weight: 800; color: #56380E; display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
            <span>Authorize Move-Out (Landlord Password) <span style="color: #b91c1c;">*</span></span>
            <span style="font-size: 11px; font-weight: 600; color: var(--text-muted);">Required for authorization</span>
          </label>
          <div style="position: relative; width: 100%; display: flex; align-items: center;">
            <input type="password" id="moOwnerPasswordInput" name="owner_password" class="clay-input" placeholder="Enter your Landlord account password" autocomplete="current-password" required style="padding-right: 42px; width: 100%; box-sizing: border-box;">
            <button type="button" id="btnToggleMoOwnerPass" onclick="toggleMoPasswordVisibility()" aria-label="Show password" title="Show Password" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: transparent; border: none; color: #5C4028; cursor: pointer; padding: 4px; display: inline-flex; align-items: center; justify-content: center; z-index: 2;">
              <i data-lucide="eye" style="width: 18px; height: 18px; pointer-events: none;" aria-hidden="true"></i>
            </button>
          </div>
        </div>

        <div id="moErrorAlert" style="display: none; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; border-radius: 10px; padding: 10px 12px; font-size: 12.5px; font-weight: 700; margin-bottom: 12px; line-height: 1.45;"></div>

        <div style="display: flex; gap: 10px; margin-top: 14px;">
          <button type="button" id="btnCancelMoveOut" class="clay-btn clay-btn-secondary" style="flex: 1; padding: 11px;" onclick="closeModal('moveOutConfirmModal')">
            Cancel
          </button>
          <button type="submit" id="btnConfirmMoveOut" class="clay-btn clay-btn-primary" style="flex: 1.5; padding: 11px; font-weight: 800;">
            <span style="display:inline-flex;align-items:center;gap:6px;"><i data-lucide="check-circle-2" class="w-4 h-4" aria-hidden="true"></i> Confirm Move-Out</span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" id="announcementModal">
    <div class="clay-modal" style="max-width: 560px;">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
        <div>
          <h2 style="font-size: 20px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;"><i data-lucide="megaphone" class="w-5 h-5" aria-hidden="true"></i> Send Rent Due Announcement</h2>
          <p style="font-size: 12.5px; color: var(--text-muted); margin-top: 2px;">Broadcast rental reminders and instructions to tenants via email</p>
        </div>
        <button type="button" class="modal-close-btn btn-remove-file" onclick="closeModal('announcementModal')" title="Close" aria-label="Close"><i data-lucide="x" class="w-4 h-4" aria-hidden="true"></i></button>
      </div>

      <form id="announcementForm" onsubmit="event.preventDefault(); submitAnnouncement();">
        <div class="form-group" style="margin-bottom: 16px;">
          <label class="form-label" for="announcementTitle">Announcement Title *</label>
          <input type="text" id="announcementTitle" class="clay-input" placeholder="e.g. Monthly Rent Collection Notice - November" required>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px;">
          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label" for="announcementTargetType">Recipients *</label>
            <select id="announcementTargetType" class="clay-select" style="width: 100%;" onchange="toggleAnnouncementUnitSelector(this.value)">
              <option value="all">All Active Tenants</option>
              <option value="selected">Specific Units Only</option>
            </select>
          </div>
          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label" for="announcementDueDate">Due Date</label>
            <input type="date" id="announcementDueDate" class="clay-input">
          </div>
        </div>

        <div class="form-group" id="announcementUnitsContainer" style="display: none; margin-bottom: 16px;">
          <label class="form-label">Select Units</label>
          <div style="display: flex; gap: 14px; background: var(--clay-input-bg); padding: 10px 14px; border-radius: var(--radius-md);">
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; cursor: pointer;">
              <input type="checkbox" name="announcement_units[]" value="1"> Unit 101
            </label>
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; cursor: pointer;">
              <input type="checkbox" name="announcement_units[]" value="2"> Unit 102
            </label>
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; cursor: pointer;">
              <input type="checkbox" name="announcement_units[]" value="3"> Unit 103
            </label>
          </div>
        </div>

        <div class="form-group" style="margin-bottom: 20px;">
          <label class="form-label" for="announcementMessage">Custom Message from Owner *</label>
          <textarea id="announcementMessage" class="clay-textarea" rows="4" placeholder="Enter custom message to residents regarding payment schedules, accepted payment methods (GCash / Bank Transfer), and guidelines..." required></textarea>
        </div>

        <div style="display: flex; gap: 12px;">
          <button type="button" class="clay-btn btn-secondary" style="flex: 1; padding: 12px;" onclick="closeAnnouncementModal()">
            Cancel
          </button>
          <button type="submit" id="btnSubmitAnnouncement" class="clay-btn clay-btn-primary" style="flex: 1; padding: 12px;">
            <span>Send Announcement Emails</span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- Clay Toast Notification -->
  <div class="clay-toast" id="clayToast">
    <span class="toast-icon" id="toastIcon"><i data-lucide="check-circle-2" class="w-4 h-4" aria-hidden="true"></i></span>
    <span class="toast-message" id="toastMessage">Done</span>
  </div>

  <script src="assets/js/charts.js"></script>
  <script>
    function showToast(msg, type = 'success') {
      const t = document.getElementById('clayToast');
      const iconEl = document.getElementById('toastIcon');
      if (iconEl) {
        if (type === 'error') {
          iconEl.innerHTML = window.rcIcon('alert-triangle', 'w-4 h-4');
          iconEl.style.color = '#dc2626';
        } else if (type === 'info') {
          iconEl.innerHTML = window.rcIcon('info', 'w-4 h-4');
          iconEl.style.color = '#0284c7';
        } else {
          iconEl.innerHTML = window.rcIcon('check-circle-2', 'w-4 h-4');
          iconEl.style.color = '#059669';
        }
      }
      document.getElementById('toastMessage').textContent = msg;
      t.classList.add('show');
      setTimeout(() => t.classList.remove('show'), 3500);
    }

    // Global Modal Controller: Open & Close Modal with Hidden State
    function openModal(modalId) {
      const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
      if (!modal) return;
      modal.classList.remove('hidden');
      modal.classList.add('open', 'active');
      modal.style.display = 'flex';
      modal.style.pointerEvents = 'auto';
      document.body.style.overflow = 'hidden';
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }
    window.openModal = openModal;

    function closeModal(modalId) {
      const modal = typeof modalId === 'string' ? document.getElementById(modalId) : modalId;
      if (!modal) return;
      modal.classList.add('hidden');
      modal.classList.remove('open', 'active');
      modal.style.display = 'none';
      modal.style.pointerEvents = 'none';
      document.body.style.overflow = '';

      const id = modal.id;
      if (id === 'paymentDetailsModal' && typeof closePaymentDetailsModal === 'function') closePaymentDetailsModal(true);
      else if (id === 'configureRentModal' && typeof closeConfigureRentModal === 'function') closeConfigureRentModal(true);
      else if (id === 'addTenantModal' && typeof closeAddTenantModal === 'function') closeAddTenantModal(true);
      else if (id === 'tenantCredentialsModal' && typeof closeCredentialsModalAndReload === 'function') closeCredentialsModalAndReload();
      else if (id === 'ticketDetailsModal' && typeof closeTicketDetailsModal === 'function') closeTicketDetailsModal(true);
      else if (id === 'reportDetailsModal' && typeof closeReportDetailsModal === 'function') closeReportDetailsModal(true);
      else if (id === 'tenantDetailsModal' && typeof closeTenantDetailsModal === 'function') closeTenantDetailsModal(true);
      else if (id === 'archivedTenantModal' && typeof closeArchivedModal === 'function') closeArchivedModal();
      else if (id === 'archivedTenantDetailsModal' && typeof closeArchivedTenantModal === 'function') closeArchivedTenantModal(true);
      else if (id === 'ownerDeleteConfirmModal' && typeof closeOwnerDeleteConfirmModal === 'function') closeOwnerDeleteConfirmModal(true);
      else if (id === 'moveOutConfirmModal' && typeof closeMoveOutConfirmModal === 'function') closeMoveOutConfirmModal(true);
      else if (id === 'announcementModal' && typeof closeAnnouncementModal === 'function') closeAnnouncementModal(true);
      else if (id === 'modalAdminProfileId' && typeof closeAdminIdModal === 'function') closeAdminIdModal(true);
      else if (id === 'ticketPhotoLightboxModal' && typeof closeTicketPhotoLightbox === 'function') closeTicketPhotoLightbox(true);
      else if (id === 'reportPhotoLightboxModal' && typeof closeReportPhotoLightbox === 'function') closeReportPhotoLightbox(true);
    }
    window.closeModal = closeModal;

    // Universal Close Button Click Listener (Capturing phase guarantees all "X" buttons work)
    document.addEventListener('click', function(e) {
      const closeBtn = e.target.closest('.modal-close-btn, .btn-remove-file, .btn-icon-close, .resident-reg-close, .tararent-modal-close-btn, [data-modal-close], button[aria-label="Close"], button[title*="Close"]');
      if (closeBtn) {
        if (closeBtn.id === 'btnRemoveFile' || closeBtn.id === 'btnRemoveAttachedPhoto' || closeBtn.id === 'btnRemoveIdFile') return;
        const modal = closeBtn.closest('.modal-backdrop, [role="dialog"], [id$="Modal"]');
        if (modal && modal.id && typeof window.closeModal === 'function') {
          e.preventDefault();
          e.stopPropagation();
          window.closeModal(modal.id);
        }
      }
    }, true);

    // Sidebar Toggle & Active-State Controller provided by assets/js/sidebar.js

    // Sidebar Section Switching:
    // 1. Fully Clickable: Navigates smoothly to the target section and activates the clicked sidebar tab.
    // 2. Persistent Sidebar State: Desktop collapse state strictly changes only when the toggle button is clicked.
    function switchSection(sectionId, btn, updateUrl = true) {
      if (!sectionId) return;

      if (sectionId === 'sectionArchivedTenants') {
        const dirBtn = document.getElementById('navTenantDirectory');
        switchSection('sectionDirectory', dirBtn, updateUrl);
        switchDirectoryTab('archived');
        return;
      }

      if (sectionId === 'sectionProfile') {
        openProfileView('accountInfo', updateUrl);
        return;
      }

      document.querySelectorAll('.app-view-section').forEach(s => s.classList.remove('active-section'));

      const target = document.getElementById(sectionId);
      if (target) {
        target.classList.add('active-section');
      }

      if (typeof window.setActiveSidebarNavItem === 'function') {
        window.setActiveSidebarNavItem(sectionId, btn);
      }

      if (sectionId === 'sectionAnalytics') {
        loadDashboardAnalytics();
      } else if (sectionId === 'sectionDirectory' && typeof fetchActiveDirectoryUnits === 'function') {
        fetchActiveDirectoryUnits();
      } else if (sectionId === 'sectionTickets') {
        if (typeof switchTicketTab === 'function') {
          switchTicketTab('active');
        }
        if (typeof fetchMaintenanceTickets === 'function') {
          fetchMaintenanceTickets(true);
        }
      } else if (sectionId === 'sectionReports' && typeof fetchTenantReports === 'function') {
        fetchTenantReports(true);
      } else if (sectionId === 'sectionPayments') {
        if (typeof switchPaymentTab === 'function') {
          switchPaymentTab('pending');
        }
      }

      if (typeof applyGlobalSearchToActiveSection === 'function' && typeof getActiveUniversalSearchQuery === 'function') {
        applyGlobalSearchToActiveSection(getActiveUniversalSearchQuery());
      }

      // Synchronize profile name elements
      updateProfileSettingsVisibility(false);

      // Universal Contextual Routing: update URL to reflect current sidebar category
      if (updateUrl && window.history && window.history.replaceState) {
        try {
          history.replaceState(null, '', `admin_dashboard.php?section=${sectionId}`);
        } catch (err) {}
      }

      closeSettingsMenu();
      closeGlobalSearchDropdown();

      if (window.innerWidth <= 960) {
        closeSidebarMobile();
      }
    }

    function formatHeaderProperCase(rawName) {
      return String(rawName || '')
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase()
        .replace(/\b\w/g, c => c.toUpperCase());
    }

    // Synchronize user profile information and settings state
    function updateProfileSettingsVisibility(isProfileOpen) {
      const properName = formatHeaderProperCase(<?= json_encode($displayHeaderName) ?>);
      const nameEl = document.getElementById('headerUserName');
      if (nameEl) {
        nameEl.textContent = properName;
      }
      const profNameEl = document.getElementById('profileFullName');
      if (profNameEl) {
        profNameEl.textContent = <?= json_encode($user['name'] ?? 'Leah Dimaculangan') ?>;
      }
      const dropNameEl = document.getElementById('profileDropdownName');
      if (dropNameEl) {
        dropNameEl.textContent = properName;
      }
    }

    // Settings Dropdown Popover Control (Upper-Right Corner)
    function toggleSettingsMenu(e) {
      if (e) {
        e.preventDefault();
        e.stopPropagation();
      }
      if (typeof closeNotificationPanel === 'function') {
        closeNotificationPanel();
      }
      closeGlobalSearchDropdown();
      const d = document.getElementById('settingsDropdown');
      if (d) d.classList.toggle('show');
    }

    function closeSettingsMenu() {
      const d = document.getElementById('settingsDropdown');
      if (d) d.classList.remove('show');
    }

    function closeGlobalSearchDropdown() {
      const dd = document.getElementById('globalSearchDropdown');
      if (dd) dd.classList.remove('open');
    }

    document.addEventListener('click', (e) => {
      if (!e.target.closest('#settingsToggleBtn') && 
          !e.target.closest('#settingsDropdown') && 
          !e.target.closest('#headerProfileTrigger') && 
          !e.target.closest('#headerAvatarBadge') &&
          !e.target.closest('#headerNotificationBtn') &&
          !e.target.closest('#notificationDropdown')) {
        closeSettingsMenu();
      }
      if (!e.target.closest('.top-nav-search-wrap')) {
        closeGlobalSearchDropdown();
      }
    });

    // Profile View & Internal Sub-Sidebar Navigation
    // Profile View & Internal Sub-Sidebar Navigation (Sidebar strictly remains open and persistent)
    function openProfileView(tab = 'accountInfo', updateUrl = true) {
      document.querySelectorAll('.app-view-section').forEach(s => s.classList.remove('active-section'));
      document.querySelectorAll('.sidebar-nav-item').forEach(b => b.classList.remove('active'));

      const profSec = document.getElementById('sectionProfile');
      if (profSec) profSec.classList.add('active-section');

      // Show Settings button along with user profile information
      updateProfileSettingsVisibility(true);

      switchProfileSubTab(tab, null, updateUrl);
      closeSettingsMenu();

      // Sidebar strictly remains open and visible
    }

    function switchProfileSubTab(tabName, clickedBtn = null, updateUrl = true) {
      document.querySelectorAll('.profile-tab-pane').forEach(p => p.classList.remove('active-pane'));
      document.querySelectorAll('.profile-subnav-item').forEach(b => b.classList.remove('active'));

      if (tabName === 'accountInfo') {
        const pane = document.getElementById('paneAccountInfo');
        if (pane) pane.classList.add('active-pane');
        const btn = clickedBtn || document.getElementById('adminSubnavAccount');
        if (btn) btn.classList.add('active');
      } else if (tabName === 'changePassword') {
        const pane = document.getElementById('paneChangePassword');
        if (pane) pane.classList.add('active-pane');
        const btn = clickedBtn || document.getElementById('adminSubnavPassword');
        if (btn) btn.classList.add('active');
      }

      if (updateUrl && window.history && window.history.replaceState) {
        history.replaceState(null, '', `admin_dashboard.php?section=sectionProfile&tab=${tabName}`);
      }
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }

    // =========================================================================
    // PROFILE PICTURE CUSTOMIZATION (LANDLORD)
    // =========================================================================
    let currentSavedAvatarUrl = <?= json_encode(!empty($userAvatarUrl) ? $userAvatarUrl : '') ?>;
    let userDefaultInitial = <?= json_encode($userInitial) ?>;
    let pendingAvatarFile = null;

    function openAdminIdModal() {
      openModal('modalAdminProfileId');
    }

    function closeAdminIdModal(fromCloseModal = false) {
      const m = document.getElementById('modalAdminProfileId');
      if (m) {
        m.classList.add('hidden');
        m.classList.remove('open', 'active');
        m.style.display = 'none';
        m.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('modalAdminProfileId');
      }
    }

    function previewProfilePicture(e) {
      const file = e.target.files && e.target.files[0];
      if (!file) return;

      const validTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/jpg'];
      if (!validTypes.includes(file.type.toLowerCase()) && !file.type.startsWith('image/')) {
        showToast('Invalid format. Please choose a JPG, PNG, or WEBP image.', 'error');
        e.target.value = '';
        return;
      }

      if (file.size > 5 * 1024 * 1024) {
        showToast('Image file exceeds the 5MB size limit.', 'error');
        e.target.value = '';
        return;
      }

      pendingAvatarFile = file;

      const reader = new FileReader();
      reader.onload = function(evt) {
        const previewImg = document.getElementById('avatarPreviewImg');
        const fallbackInit = document.getElementById('avatarFallbackInitial');
        if (previewImg) {
          previewImg.src = evt.target.result;
          previewImg.style.display = 'block';
        }
        if (fallbackInit) {
          fallbackInit.style.display = 'none';
        }
        const pendingActions = document.getElementById('avatarPendingActions');
        if (pendingActions) pendingActions.style.display = 'inline-flex';
        const removeBtn = document.getElementById('btnRemoveAvatar');
        if (removeBtn) removeBtn.style.display = 'none';
        if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
      };
      reader.readAsDataURL(file);
    }

    function triggerProfilePictureInput() {
      const input = document.getElementById('profile_picture') || document.getElementById('profilePictureInput');
      if (input) input.click();
    }

    function cancelProfilePictureSelection() {
      pendingAvatarFile = null;
      const input = document.getElementById('profile_picture') || document.getElementById('profilePictureInput');
      if (input) input.value = '';

      const previewImg = document.getElementById('avatarPreviewImg');
      const fallbackInit = document.getElementById('avatarFallbackInitial');
      const pendingActions = document.getElementById('avatarPendingActions');
      const removeBtn = document.getElementById('btnRemoveAvatar');

      if (pendingActions) pendingActions.style.display = 'none';

      if (currentSavedAvatarUrl) {
        if (previewImg) {
          previewImg.src = currentSavedAvatarUrl;
          previewImg.style.display = 'block';
        }
        if (fallbackInit) fallbackInit.style.display = 'none';
        if (removeBtn) removeBtn.style.display = 'inline-flex';
      } else {
        if (previewImg) {
          previewImg.src = '';
          previewImg.style.display = 'none';
        }
        if (fallbackInit) {
          fallbackInit.textContent = userDefaultInitial;
          fallbackInit.style.display = 'flex';
        }
        if (removeBtn) removeBtn.style.display = 'none';
      }
      if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
    }

    function submitProfilePictureUpload() {
      const input = document.getElementById('profile_picture') || document.getElementById('profilePictureInput');
      const file = pendingAvatarFile || (input && input.files && input.files[0]);
      if (!file) {
        showToast('Please select a photo first.', 'warning');
        return;
      }

      const saveBtn = document.getElementById('btnSaveAvatar');
      if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = 'Saving...';
      }

      const form = document.getElementById('profilePictureForm');
      const formData = new FormData(form || undefined);
      formData.set('action', 'upload_profile_picture');
      formData.set('profile_picture', file);
      formData.set('is_ajax', '1');

      fetch('api/profile_api.php', {
        method: 'POST',
        body: formData
      })
      .then(res => res.json())
      .then(data => {
        if (saveBtn) {
          saveBtn.disabled = false;
          saveBtn.innerHTML = '<i data-lucide="check" style="width: 15px; height: 15px;"></i> Save Changes';
          if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
        }

        if (data.status === 'success') {
          currentSavedAvatarUrl = data.profile_picture;
          pendingAvatarFile = null;
          if (input) input.value = '';

          const pendingActions = document.getElementById('avatarPendingActions');
          if (pendingActions) pendingActions.style.display = 'none';

          const removeBtn = document.getElementById('btnRemoveAvatar');
          if (removeBtn) removeBtn.style.display = 'inline-flex';

          const stamp = Date.now();
          const avatarUrlWithCache = data.profile_picture + '?t=' + stamp;

          // Update header avatar badge
          const headerBadge = document.getElementById('headerAvatarBadge');
          if (headerBadge) {
            headerBadge.innerHTML = `<img src="${avatarUrlWithCache}" alt="Profile" class="header-avatar-img">`;
          }

          // Update profile dropdown avatar
          const dropCircle = document.querySelector('.fb-profile-avatar-circle');
          if (dropCircle) {
            dropCircle.innerHTML = `<img src="${avatarUrlWithCache}" alt="Profile">`;
          }

          // Update settings preview
          const previewImg = document.getElementById('avatarPreviewImg');
          if (previewImg) {
            previewImg.src = avatarUrlWithCache;
            previewImg.style.display = 'block';
          }
          const fallbackInit = document.getElementById('avatarFallbackInitial');
          if (fallbackInit) {
            fallbackInit.style.setProperty('display', 'none', 'important');
            fallbackInit.textContent = '';
          }

          if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
          showToast('Profile picture updated successfully!', 'success');
        } else {
          showToast(data.message || 'Failed to update profile picture.', 'error');
        }
      })
      .catch(err => {
        if (saveBtn) {
          saveBtn.disabled = false;
          saveBtn.innerHTML = '<i data-lucide="check" style="width: 15px; height: 15px;"></i> Save Changes';
          if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
        }
        showToast('Network error uploading profile picture.', 'error');
      });
    }

    function confirmRemoveProfilePicture() {
      if (!confirm('Are you sure you want to remove your profile picture and revert to the default circular initial icon?')) {
        return;
      }

      const removeBtn = document.getElementById('btnRemoveAvatar');
      if (removeBtn) removeBtn.disabled = true;

      fetch('api/profile_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'remove_profile_picture' })
      })
      .then(res => res.json())
      .then(data => {
        if (removeBtn) removeBtn.disabled = false;

        if (data.status === 'success') {
          currentSavedAvatarUrl = '';
          pendingAvatarFile = null;
          userDefaultInitial = data.initial || userDefaultInitial;

          const input = document.getElementById('profile_picture');
          if (input) input.value = '';

          const pendingActions = document.getElementById('avatarPendingActions');
          if (pendingActions) pendingActions.style.display = 'none';

          if (removeBtn) removeBtn.style.display = 'none';

          // Update settings preview
          const previewImg = document.getElementById('avatarPreviewImg');
          if (previewImg) {
            previewImg.src = '';
            previewImg.style.display = 'none';
          }
          const fallbackInit = document.getElementById('avatarFallbackInitial');
          if (fallbackInit) {
            fallbackInit.textContent = userDefaultInitial;
            fallbackInit.style.display = 'flex';
          }

          // Update header avatar badge
          const headerBadge = document.getElementById('headerAvatarBadge');
          if (headerBadge) {
            headerBadge.innerHTML = `<span class="header-avatar-initial">${userDefaultInitial}</span>`;
          }

          // Update profile dropdown avatar
          const dropCircle = document.querySelector('.fb-profile-avatar-circle');
          if (dropCircle) {
            dropCircle.innerHTML = `<div style="width: 44px; height: 44px; border-radius: 50%; background: #7c3aed; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px;">${userDefaultInitial}</div>`;
          }

          if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
          showToast('Profile picture removed.', 'success');
        } else {
          showToast(data.message || 'Failed to remove profile picture.', 'error');
        }
      })
      .catch(err => {
        if (removeBtn) removeBtn.disabled = false;
        showToast('Network error removing profile picture.', 'error');
      });
    }

    // Landlord Approves or Rejects Tenant ID Document
    async function reviewTenantId(tenantId, decision) {
      const confirmMsg = decision === 'verified' 
        ? 'Approve and mark this tenant ID as verified?' 
        : 'Reject this tenant ID submission?';
      if (!confirm(confirmMsg)) return;

      try {
        const res = await fetch('api/tenant_directory_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'verify_tenant_id',
            tenant_id: tenantId,
            decision: decision
          })
        });
        const result = await res.json();
        if (res.ok && result.status === 'success') {
          showToast(result.message);
          setTimeout(() => {
            window.location.href = window.location.href;
          }, 1000);
        } else {
          showToast(result.message || 'Error updating ID verification', 'error');
        }
      } catch (err) {
        showToast('Network error reviewing ID', 'error');
      }
    }

    function toggleAdminPwdVisibility(inputId, btn, evt) {
      if (evt) {
        if (typeof evt.preventDefault === 'function') evt.preventDefault();
        if (typeof evt.stopPropagation === 'function') evt.stopPropagation();
      }
      const input = document.getElementById(inputId);
      if (!input) return;
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      if (btn) {
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        btn.setAttribute('title', show ? 'Hide Password' : 'Show Password');
        btn.innerHTML = `<i data-lucide="${show ? 'eye-off' : 'eye'}" style="width: 18px; height: 18px; pointer-events: none;" aria-hidden="true"></i>`;
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
          window.lucide.createIcons();
        } else if (typeof window.refreshLucideIcons === 'function') {
          window.refreshLucideIcons();
        }
      }
    }
    window.toggleAdminPwdVisibility = toggleAdminPwdVisibility;

    function updateAdminPwdRuleChecklist() {
      const newVal = (document.getElementById('profNewPass')?.value || '');
      const confirmVal = (document.getElementById('profConfirmPass')?.value || '');
      const container = document.getElementById('adminProfPwdRules');
      if (!container) return;
      const checks = {
        length: newVal.length >= 8,
        number: /[0-9]/.test(newVal),
        match: newVal.length > 0 && newVal === confirmVal
      };
      Object.keys(checks).forEach((rule) => {
        const item = container.querySelector(`[data-rule="${rule}"]`);
        if (!item) return;
        const met = checks[rule];
        item.classList.toggle('is-met', met);
        const dot = item.querySelector('.rc-pwd-rule-dot');
        if (dot) dot.textContent = met ? '✓' : '•';
      });
    }

    document.getElementById('profNewPass')?.addEventListener('input', updateAdminPwdRuleChecklist);
    document.getElementById('profConfirmPass')?.addEventListener('input', updateAdminPwdRuleChecklist);

    document.getElementById('changePasswordForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const currentPassword = document.getElementById('profCurrentPass').value;
      const newPassword = document.getElementById('profNewPass').value;
      const confirmPassword = document.getElementById('profConfirmPass').value;

      if (!newPassword || newPassword.length < 8) {
        showToast('Password must be at least 8 characters long.', 'error');
        return;
      }
      if (!/[0-9]/.test(newPassword)) {
        showToast('Password must contain at least 1 number.', 'error');
        return;
      }
      if (newPassword !== confirmPassword) {
        showToast('Passwords do not match.', 'error');
        return;
      }

      const btn = document.getElementById('btnSavePassword');
      btn.disabled = true;
      btn.textContent = 'Updating...';

      try {
        const res = await fetch('api/profile_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'change_password',
            current_password: currentPassword,
            new_password: newPassword,
            confirm_password: confirmPassword
          })
        });

        const data = await res.json();
        if (res.ok && data.status === 'success') {
          showToast(data.message, 'success');
          document.getElementById('changePasswordForm').reset();
          updateAdminPwdRuleChecklist();
          // Universal Contextual Routing: Stay on Profile -> Change Password tab
          setTimeout(() => {
            window.location.href = 'admin_dashboard.php?section=sectionProfile&tab=changePassword';
          }, 1000);
        } else {
          showToast(data.message || 'Error updating password', 'error');
        }
      } catch (err) {
        showToast('Network error updating password', 'error');
      } finally {
        btn.disabled = false;
        btn.textContent = 'save password';
      }
    });

    // =========================================================================
    // TENANT DIRECTORY: UNIT CARDS GRID & REAL-TIME PAYMENT SETTLEMENT STATUS
    // =========================================================================
    window.directoryUnitsData = <?= json_encode(array_values($unitsWithTenants), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let isDirectoryUnitsFetching = false;

    function formatBathCount(val) {
      const n = parseFloat(val);
      if (Number.isNaN(n) || n <= 0) return '1';
      return Number.isInteger(n) ? String(n) : String(n).replace(/\.0+$/, '');
    }

    function resolveTenantAvatarSrc(t) {
      if (!t) return '';
      const candidates = [t.tenant_avatar_url, t.avatar_url, t.tenant_profile_picture, t.profile_picture];
      for (const candidate of candidates) {
        const raw = String(candidate || '').trim().replace(/\\/g, '/');
        if (!raw) continue;
        if (/^(?:https?:\/\/|data:image\/)/i.test(raw) || raw.startsWith('api/media.php')) {
          return raw;
        }
        let clean = raw.replace(/^\.?\//, '').replace(/^RentConnect\//i, '');
        if (clean.startsWith('api/media.php')) {
          return clean;
        }
        if (clean.startsWith('uploads/')) {
          return clean;
        }
        if (clean.startsWith('avatars/')) {
          return 'uploads/' + clean;
        }
        if (!clean.includes('/')) {
          return 'uploads/avatars/' + clean;
        }
      }
      return '';
    }

    function renderJsTenantAvatarHtml(obj, nameStr, sizePx = 28) {
      const displayName = String(nameStr || (obj && (obj.tenant_name || obj.name)) || 'Tenant').trim() || 'Tenant';
      const initial = displayName.charAt(0).toUpperCase() || 'T';
      const src = resolveTenantAvatarSrc(obj);
      const fontSize = Math.max(10, Math.round(sizePx * 0.4));
      const fallbackStyle = `width: ${sizePx}px; height: ${sizePx}px; border-radius: 50%; background: linear-gradient(135deg, #B58F53, #56380E); color: #fffdf8; font-weight: 800; font-size: ${fontSize}px; align-items: center; justify-content: center; flex-shrink: 0;`;
      if (src) {
        return `<img src="${escapeHtml(src)}" alt="${escapeHtml(displayName)}" style="width: ${sizePx}px; height: ${sizePx}px; border-radius: 50%; object-fit: cover; border: 1.5px solid #cbd5e1; flex-shrink: 0; display: block;" onerror="this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='flex';"><span style="display: none; ${fallbackStyle}">${escapeHtml(initial)}</span>`;
      }
      return `<span style="display: flex; ${fallbackStyle}">${escapeHtml(initial)}</span>`;
    }

    const SERVER_MANILA_TODAY = <?= json_encode(TenantService::getManilaNow()->format('Y-m-d')) ?>;

    function computeDaysLateClient(dueDateStr, refDateStr = SERVER_MANILA_TODAY) {
      const parseYmd = (raw) => {
        const s = String(raw || '').trim();
        if (!s) return null;
        const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (m) {
          return Date.UTC(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10));
        }
        const d = new Date(s.includes(' ') && !s.includes('T') ? s.replace(' ', 'T') : s);
        if (Number.isNaN(d.getTime())) return null;
        return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate());
      };
      const dueUtc = parseYmd(dueDateStr);
      const refUtc = parseYmd(refDateStr || SERVER_MANILA_TODAY);
      if (dueUtc === null || refUtc === null) return null;
      return Math.floor((refUtc - dueUtc) / 86400000);
    }

    function resetActiveDirectoryFilters() {
      const sEl = document.getElementById('activeDirectorySearchInput');
      const stEl = document.getElementById('activeDirectoryStatusFilter');
      const soEl = document.getElementById('activeDirectorySortOrder');
      if (sEl) sEl.value = '';
      if (stEl) stEl.value = 'all';
      if (soEl) soEl.value = 'unit_asc';
      applyActiveDirectoryFilters();
    }

    function applyActiveDirectoryFilters() {
      renderDirectoryUnitsGrid(window.directoryUnitsData);
    }

    function renderDirectoryUnitsGrid(units = window.directoryUnitsData) {
      const gridEl = document.getElementById('directoryUnitsGrid');
      const counterEl = document.getElementById('directoryActiveUnitsCounter');
      const tabBadgeEl = document.getElementById('directoryActiveCountBadge');
      const allUnitsList = Array.isArray(units) ? units : [];

      const activeUnitsCount = allUnitsList.filter(u => Array.isArray(u.tenants) && u.tenants.length > 0).length;
      if (counterEl) {
        counterEl.textContent = `${activeUnitsCount} active unit${activeUnitsCount === 1 ? '' : 's'}`;
      }
      if (tabBadgeEl) {
        tabBadgeEl.textContent = String(activeUnitsCount);
      }

      if (!gridEl) return;

      const localQ = (document.getElementById('activeDirectorySearchInput')?.value || '').trim().toLowerCase();
      const globalQ = (typeof getActiveUniversalSearchQuery === 'function') ? getActiveUniversalSearchQuery() : '';
      const statusFilter = (document.getElementById('activeDirectoryStatusFilter')?.value || 'all').toLowerCase().trim();
      const sortOrder = (document.getElementById('activeDirectorySortOrder')?.value || 'unit_asc').toLowerCase().trim();

      let list = allUnitsList.filter(u => {
        const tenants = Array.isArray(u.tenants) ? u.tenants : [];
        const isOccupied = tenants.length > 0;
        const primary = isOccupied ? tenants[0] : null;
        const isPaidUp = isOccupied ? !!(typeof u.is_paid_up === 'boolean' ? u.is_paid_up : (primary && primary.is_paid_up)) : false;
        const unitOverdueDays = isOccupied ? parseInt(u.overdue_days ?? (primary ? primary.overdue_days : 0) ?? 0, 10) || 0 : 0;
        const isMovedOut = !!(primary && (primary.rental_status || 'active') === 'moved_out');

        if (statusFilter === 'occupied' && !isOccupied) return false;
        if (statusFilter === 'available' && isOccupied) return false;
        if (statusFilter === 'paid' && (!isOccupied || !isPaidUp)) return false;
        if (statusFilter === 'overdue' && (!isOccupied || isPaidUp || unitOverdueDays <= 0)) return false;
        if (statusFilter === 'moved_out' && !isMovedOut) return false;

        const hay = [
          u.unit_number || '',
          isOccupied ? 'occupied' : 'available',
          primary ? (primary.name || '') : '',
          primary ? (primary.username || '') : '',
          primary ? (primary.email || '') : '',
          primary ? (primary.covered_until_display || '') : '',
          isPaidUp ? 'paid on time advance' : (unitOverdueDays > 0 ? 'overdue late' : 'up to date')
        ].join(' ').toLowerCase();

        if (localQ && typeof matchesSearchTokens === 'function' && !matchesSearchTokens(hay, localQ)) return false;
        if (globalQ && typeof matchesSearchTokens === 'function' && !matchesSearchTokens(hay, globalQ)) return false;
        return true;
      });

      list = [...list].sort((a, b) => {
        const uNameA = String(a.unit_number || '');
        const uNameB = String(b.unit_number || '');
        const numA = parseInt(uNameA.replace(/\D/g, ''), 10) || 0;
        const numB = parseInt(uNameB.replace(/\D/g, ''), 10) || 0;
        const pA = Array.isArray(a.tenants) && a.tenants[0] ? a.tenants[0] : null;
        const pB = Array.isArray(b.tenants) && b.tenants[0] ? b.tenants[0] : null;

        if (sortOrder === 'unit_desc') {
          return (numB - numA) || uNameB.localeCompare(uNameA);
        }
        if (sortOrder === 'tenant_asc') {
          const nA = pA ? String(pA.name || '').toLowerCase() : 'zzzzzz';
          const nB = pB ? String(pB.name || '').toLowerCase() : 'zzzzzz';
          return nA.localeCompare(nB) || (numA - numB);
        }
        if (sortOrder === 'status_overdue') {
          const ovA = (pA && !a.is_paid_up) ? (parseInt(a.overdue_days || pA.overdue_days || 0, 10) || 0) : -1;
          const ovB = (pB && !b.is_paid_up) ? (parseInt(b.overdue_days || pB.overdue_days || 0, 10) || 0) : -1;
          if (ovB !== ovA) return ovB - ovA;
        }
        return (numA - numB) || uNameA.localeCompare(uNameB);
      });

      if (list.length === 0) {
        gridEl.innerHTML = `
          <div class="rc-inline-search-empty" style="grid-column: 1 / -1; text-align: center; padding: 36px 16px;">
            <strong>No matching records found.</strong>
            <div style="margin-top: 6px; font-size: 13px;">
              <a href="javascript:void(0)" onclick="resetActiveDirectoryFilters()" style="color: #8C6D43; font-weight: 700; text-decoration: underline;">Reset search &amp; filters</a>
            </div>
          </div>
        `;
        return;
      }

      gridEl.innerHTML = list.map(u => {
        const uId = parseInt(u.unit_id || u.id, 10);
        const tenants = Array.isArray(u.tenants) ? u.tenants : [];
        const isOccupied = tenants.length > 0;
        const primary = isOccupied ? tenants[0] : null;
        const isPaidUp = isOccupied ? !!(typeof u.is_paid_up === 'boolean' ? u.is_paid_up : (primary && primary.is_paid_up)) : false;
        const unitOverdueDays = isOccupied ? parseInt(u.overdue_days ?? (primary ? primary.overdue_days : 0) ?? 0, 10) || 0 : 0;
        const primaryAdvMonths = isOccupied && primary ? (parseInt(primary.months_covered_by_credit || 0, 10) || 0) : 0;
        const primaryCovUntil = isOccupied && primary && primary.covered_until_display ? String(primary.covered_until_display) : '';
        let standingLabel = isOccupied && primary && primary.standing_label ? String(primary.standing_label) : '';
        let standingTone = isOccupied && primary && primary.standing_tone ? String(primary.standing_tone) : '';
        if (isOccupied && !standingLabel) {
          if (!isPaidUp && unitOverdueDays > 0) {
            standingLabel = `Overdue (${unitOverdueDays} ${unitOverdueDays === 1 ? 'day' : 'days'} late)`;
            standingTone = 'danger';
          } else if (!isPaidUp) {
            standingLabel = 'Unpaid Balance';
            standingTone = 'warning';
          } else if (primaryAdvMonths > 0) {
            standingLabel = primaryCovUntil ? `Paid until ${primaryCovUntil}` : 'Paid in Advance';
            standingTone = 'success';
          } else {
            standingLabel = 'Up to Date';
            standingTone = 'success';
          }
        }
        const standingToneClass = standingTone === 'danger'
          ? 'unit-dir-standing-pill--danger'
          : (standingTone === 'warning' ? 'unit-dir-standing-pill--warning' : 'unit-dir-standing-pill--success');
        const standingPillHtml = !isOccupied
          ? ''
          : `<span class="unit-dir-standing-pill ${standingToneClass}" title="${escapeHtml(standingLabel)}">${escapeHtml(standingLabel)}</span>`;
        const cardClass = isOccupied ? 'unit-dir-card--occupied' : 'unit-dir-card--available';
        const pillClass = !isOccupied
          ? 'unit-dir-status-pill--available'
          : (isPaidUp ? 'unit-dir-status-pill--paid' : 'unit-dir-status-pill--unpaid');
        const pillText = isOccupied ? 'OCCUPIED' : 'AVAILABLE';
        const cardState = !isOccupied ? 'available' : (isPaidUp ? 'occupied_paid' : 'occupied_unpaid');
        const brCount = parseInt(u.bedrooms, 10) || 1;
        const crCount = formatBathCount(u.bathrooms);
        const unitLabel = String(u.unit_number || ('Unit ' + uId)).toUpperCase();
        const isMovedOutPending = !!(primary && (primary.rental_status || 'active') === 'moved_out');
        const primaryAvatar = primary ? resolveTenantAvatarSrc(primary) : '';
        const primaryInitial = primary ? ((String(primary.name || 'T').trim().charAt(0) || 'T').toUpperCase()) : 'T';
        const primaryUsername = primary && primary.username ? String(primary.username).trim().toUpperCase() : '';

        const avatarInnerHtml = primaryAvatar
          ? `<img src="${escapeHtml(primaryAvatar)}" alt="${escapeHtml(String(primary.name || 'Tenant'))}" style="width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: block;" onerror="this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='flex';"><span style="display: none; width: 100%; height: 100%; align-items: center; justify-content: center; font-weight: 900; font-size: 13px; color: #1E160E;">${escapeHtml(primaryInitial)}</span>`
          : `<span style="font-weight: 900; font-size: 13px; color: #1E160E;">${escapeHtml(primaryInitial)}</span>`;

        return `
          <article class="unit-dir-card ${cardClass}"
                   id="unit-directory-card-${uId}"
                   data-unit-id="${uId}"
                   data-card-state="${cardState}"
                   tabindex="0"
                   role="button"
                   aria-label="${escapeHtml(String(u.unit_number || 'Unit'))} - ${pillText}"
                   onclick="handleUnitCardClick(${uId})"
                   onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();handleUnitCardClick(${uId});}">
            <div class="unit-dir-header">
              <h2 class="unit-dir-title">${escapeHtml(unitLabel)}</h2>
              <div class="unit-dir-specs">${brCount} BR | ${escapeHtml(crCount)} CR</div>
              ${isOccupied && primary ? `
                <div style="display: flex; align-items: center; gap: 10px; margin-top: 2px;">
                  <div style="width: 34px; height: 34px; border-radius: 50%; overflow: hidden; flex-shrink: 0; background: #FAF4EC; border: 2px solid rgba(255, 255, 255, 0.78); display: flex; align-items: center; justify-content: center; box-shadow: 0 2px 6px rgba(34, 23, 9, 0.22);">
                    ${avatarInnerHtml}
                  </div>
                  <div style="min-width: 0;">
                    <div class="unit-dir-occupant" style="padding-left: 0;">OCCUPANT: ${escapeHtml(String(primary.name || 'Tenant').toUpperCase())}</div>
                    ${primaryUsername ? `<div style="font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 11px; font-weight: 700; color: rgba(246, 241, 229, 0.82); letter-spacing: 0.04em;">${escapeHtml(primaryUsername)}</div>` : ''}
                  </div>
                </div>
                ${isMovedOutPending ? '<span class="unit-dir-movedout-tag">Moved Out (Pending Settlement)</span>' : ''}
              ` : ''}
            </div>
            ${isOccupied ? '<div class="unit-dir-divider"></div>' : ''}
            <div class="unit-dir-footer">
              ${standingPillHtml}
              <span class="unit-dir-status-pill ${pillClass}" id="unit-folder-badge-${uId}">${pillText}</span>
            </div>
          </article>
        `;
      }).join('');
    }

    async function fetchActiveDirectoryUnits() {
      if (isDirectoryUnitsFetching) return;
      isDirectoryUnitsFetching = true;
      try {
        const res = await fetch('api/tenant_directory_api.php?action=list_active', { cache: 'no-store' });
        if (!res.ok) return;
        const data = await res.json();
        if (data && data.status === 'success' && Array.isArray(data.units)) {
          window.directoryUnitsData = data.units;
          if (Array.isArray(data.occupied_unit_ids)) {
            occupiedUnitIds = data.occupied_unit_ids.map(id => parseInt(id, 10));
          }
          const flatTenants = [];
          data.units.forEach(u => {
            (u.tenants || []).forEach(t => {
              flatTenants.push({ ...t, unit_id: u.unit_id || u.id, unit_number: u.unit_number });
            });
          });
          if (typeof OWNER_SEARCH_TENANTS !== 'undefined' && Array.isArray(OWNER_SEARCH_TENANTS)) {
            OWNER_SEARCH_TENANTS.splice(0, OWNER_SEARCH_TENANTS.length, ...flatTenants);
          }
          renderDirectoryUnitsGrid(window.directoryUnitsData);
        }
      } catch (err) {
      } finally {
        isDirectoryUnitsFetching = false;
      }
    }

    function handleUnitCardClick(unitId) {
      const uId = parseInt(unitId, 10);
      const unitObj = (window.directoryUnitsData || []).find(u => parseInt(u.unit_id || u.id, 10) === uId);
      if (unitObj && Array.isArray(unitObj.tenants) && unitObj.tenants.length > 0) {
        const primaryTenant = unitObj.tenants[0];
        openTenantDetailsModal(primaryTenant, unitObj.unit_number || UNIT_LABELS[String(uId)] || '', uId);
      } else {
        openAddTenantModal(uId);
      }
    }

    function openUnitFolder(unitId) {
      const uId = parseInt(unitId, 10);
      if (typeof switchDirectoryTab === 'function') {
        switchDirectoryTab('active');
      }
      document.querySelectorAll('.unit-dir-card--highlighted').forEach(el => el.classList.remove('unit-dir-card--highlighted'));
      const cardEl = document.getElementById(`unit-directory-card-${uId}`);
      if (cardEl) {
        cardEl.classList.add('unit-dir-card--highlighted');
        cardEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
      try {
        history.replaceState(null, '', `admin_dashboard.php?section=sectionDirectory&unit_id=${uId}`);
      } catch (err) {}
    }

    function closeUnitFolder() {
      document.querySelectorAll('.unit-dir-card--highlighted').forEach(el => el.classList.remove('unit-dir-card--highlighted'));
      try {
        history.replaceState(null, '', `admin_dashboard.php?section=sectionDirectory`);
      } catch (err) {}
    }

    // List of occupied unit IDs for strict 1 account per unit limit
    let occupiedUnitIds = <?= json_encode(array_values(array_map(fn($u) => (int)$u['id'], array_filter($unitsWithTenants, fn($u) => !empty($u['tenants']))))) ?>;
    const UNIT_LABELS = <?= json_encode(array_column($units, 'unit_number', 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let isSubmittingTenant = false;

    function resetAddTenantModalState() {
      isSubmittingTenant = false;
      const submitBtn = document.getElementById('btnSubmitCreateTenant');
      const cancelBtn = document.getElementById('btnCancelCreateTenant');
      const statusContainer = document.getElementById('tenantCreationStatus');
      const loadingEl = document.getElementById('tenantCreationLoading');
      const successEl = document.getElementById('tenantCreationSuccess');
      const errorEl = document.getElementById('tenantCreationError');

      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.classList.remove('btn-loading-state');
        submitBtn.innerHTML = 'REGISTER';
      }
      if (cancelBtn) {
        cancelBtn.disabled = false;
      }
      if (statusContainer) statusContainer.style.display = 'none';
      if (loadingEl) loadingEl.style.display = 'flex';
      if (successEl) successEl.style.display = 'none';
      if (errorEl) errorEl.style.display = 'none';

      const moveInInput = document.getElementById('newMoveInDate');
      if (moveInInput) {
        const todayStr = getManilaTodayStr();
        moveInInput.min = todayStr;
        moveInInput.value = todayStr;
      }

      document.querySelectorAll('#addTenantModal .resident-reg-space-checkbox').forEach((cb) => {
        if (!cb.disabled) {
          cb.checked = false;
        }
      });
      const relSelectEl = document.getElementById('newEmergencyRel');
      toggleNewEmergencyRelOther(relSelectEl ? relSelectEl.value : '');
      updateRegistrationRentPreview();
    }

    function toggleNewEmergencyRelOther(val, shouldFocus = false) {
      const otherRow = document.getElementById('newEmergencyRelOtherRow');
      const otherInput = document.getElementById('newEmergencyRelOther');
      if (!otherRow || !otherInput) return;
      if (val === 'Others') {
        otherRow.style.display = 'block';
        otherInput.required = true;
        if (shouldFocus) otherInput.focus();
      } else {
        otherRow.style.display = 'none';
        otherInput.required = false;
        otherInput.value = '';
      }
    }

    function showTenantCreateInlineError(message, focusEl = null) {
      const statusContainer = document.getElementById('tenantCreationStatus');
      const loadingEl = document.getElementById('tenantCreationLoading');
      const successEl = document.getElementById('tenantCreationSuccess');
      const errorEl = document.getElementById('tenantCreationError');
      const errorTextEl = document.getElementById('tenantCreationErrorText');

      if (loadingEl) loadingEl.style.display = 'none';
      if (successEl) successEl.style.display = 'none';
      if (errorTextEl) errorTextEl.textContent = message;
      if (errorEl) errorEl.style.display = 'flex';
      if (statusContainer) {
        statusContainer.style.display = 'block';
        statusContainer.style.background = '#fef2f2';
        statusContainer.style.border = '1px solid #fecaca';
      }
      showToast(message, 'error');
      if (focusEl && typeof focusEl.focus === 'function') {
        focusEl.focus();
      }
    }

    ['newPhone', 'newEmergencyPhone'].forEach((fieldId) => {
      const inputEl = document.getElementById(fieldId);
      if (!inputEl) return;
      inputEl.addEventListener('invalid', () => {
        const cleaned = (inputEl.value || '').trim();
        if (cleaned.length > 0 && !/^\d{11}$/.test(cleaned)) {
          inputEl.setCustomValidity('Contact number must be exactly 11 digits (numbers only).');
          showTenantCreateInlineError('Contact number must be exactly 11 digits (numbers only).', null);
        } else {
          inputEl.setCustomValidity('');
        }
      });
    });

    const createTenantFormResetHook = document.getElementById('createTenantForm');
    if (createTenantFormResetHook) {
      createTenantFormResetHook.addEventListener('reset', () => {
        toggleNewEmergencyRelOther('');
      });
    }

    // =========================================================================
    // CUSTOM CLAYMORPHIC CALENDAR (ASIA/MANILA TIMEZONE & RESTRICTIONS)
    // =========================================================================
    function getManilaDateDetails() {
      const formatter = new Intl.DateTimeFormat('en-US', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: 'numeric',
        day: 'numeric'
      });
      const parts = formatter.formatToParts(new Date());
      const _fallbackNow = new Date();
      let year = _fallbackNow.getFullYear(), month = _fallbackNow.getMonth() + 1, day = _fallbackNow.getDate();
      for (const p of parts) {
        if (p.type === 'year') year = parseInt(p.value, 10);
        if (p.type === 'month') month = parseInt(p.value, 10);
        if (p.type === 'day') day = parseInt(p.value, 10);
      }
      const yyyy = year;
      const mm = String(month).padStart(2, '0');
      const dd = String(day).padStart(2, '0');
      return {
        year,
        month, // 1..12
        day,
        isoString: `${yyyy}-${mm}-${dd}`
      };
    }

    function getManilaTodayStr() {
      return getManilaDateDetails().isoString;
    }

    function initMoveInDatePicker() {
      const moveInInput = document.getElementById('newMoveInDate');
      if (moveInInput) {
        const todayStr = getManilaTodayStr();
        moveInInput.min = todayStr;
        if (!moveInInput.value || moveInInput.value < todayStr) {
          moveInInput.value = todayStr;
        }
      }
    }

    // Modal Control
    function openAddTenantModal(preselectedUnitId = null) {
      const sel = document.getElementById('newUnitId');
      if (preselectedUnitId) {
        const uId = parseInt(preselectedUnitId, 10);
        if (occupiedUnitIds.includes(uId)) {
          showToast("This unit is already occupied and has an existing tenant account. Only one tenant account is allowed per unit.", "error");
          return;
        }
        if (sel) sel.value = preselectedUnitId;
      } else if (sel && sel.options.length > 0) {
        const currentOpt = sel.options[sel.selectedIndex];
        if (!currentOpt || currentOpt.disabled) {
          const firstAvail = Array.from(sel.options).find(opt => !opt.disabled);
          if (firstAvail) sel.value = firstAvail.value;
        }
      }
      resetAddTenantModalState();
      initMoveInDatePicker();
      calculateTotalOccupants();
      updateRegistrationRentPreview();
      openModal('addTenantModal');
    }

    function closeAddTenantModal(fromCloseModal = false) {
      if (isSubmittingTenant && !fromCloseModal) return; // Prevent closing during active processing
      const modal = document.getElementById('addTenantModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      resetAddTenantModalState();
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('addTenantModal');
      }
    }

    // Auto-Calculate Occupants (Vanilla JS)
    function calculateTotalOccupants() {
      const adultsInput = document.getElementById('newAdultsCount');
      const kidsInput = document.getElementById('newKidsCount');
      const totalInput = document.getElementById('newTotalOccupants');
      if (!totalInput) return;

      const adultsVal = adultsInput ? parseInt(adultsInput.value, 10) : 0;
      const kidsVal = kidsInput ? parseInt(kidsInput.value, 10) : 0;
      const adults = isNaN(adultsVal) || adultsVal < 0 ? 0 : adultsVal;
      const kids = isNaN(kidsVal) || kidsVal < 0 ? 0 : kidsVal;
      const total = adults + kids;
      totalInput.value = total > 0 ? total : 1;
    }

    // Real-time Calculation for Additional Space Allocation & Total Monthly Rent Preview
    function formatPesoAmount(amount) {
      const safeNum = Number.isFinite(amount) ? amount : 0;
      return safeNum.toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    }

    function updateRegistrationRentPreview() {
      const unitSelect = document.getElementById('newUnitId');
      const extraDisplay = document.getElementById('newAdditionalRentDisplay');
      const totalDisplay = document.getElementById('newTotalMonthlyRentDisplay');

      let baseRent = 0;
      if (unitSelect && unitSelect.selectedIndex >= 0) {
        const selectedOpt = unitSelect.options[unitSelect.selectedIndex];
        if (selectedOpt) {
          const parsedBase = parseFloat(selectedOpt.dataset.monthlyRent || '0');
          if (!isNaN(parsedBase) && parsedBase > 0) {
            baseRent = parsedBase;
          }
        }
      }

      let additionalRent = 0;
      document.querySelectorAll('#addTenantModal .resident-reg-space-checkbox').forEach((cb) => {
        if (cb.checked && !cb.disabled) {
          const spaceFee = parseFloat(cb.dataset.fee || '1500');
          additionalRent += (!isNaN(spaceFee) && spaceFee > 0) ? spaceFee : 1500;
        }
      });

      const totalMonthlyRent = baseRent + additionalRent;
      if (extraDisplay) {
        extraDisplay.textContent = '₱' + formatPesoAmount(additionalRent);
      }
      if (totalDisplay) {
        totalDisplay.textContent = '₱' + formatPesoAmount(totalMonthlyRent);
      }
    }

    function markRegisteredSpacesOccupied(spaceNumbers = [], spaceIds = []) {
      const numSet = new Set((spaceNumbers || []).map(n => parseInt(n, 10)));
      const idSet = new Set((spaceIds || []).map(id => parseInt(id, 10)));
      document.querySelectorAll('#addTenantModal .resident-reg-space-checkbox').forEach((cb) => {
        const cbNum = parseInt(cb.dataset.spaceNumber || '0', 10);
        const cbId = parseInt(cb.dataset.spaceId || cb.value || '0', 10);
        if (numSet.has(cbNum) || idSet.has(cbId)) {
          cb.checked = false;
          cb.disabled = true;
          cb.setAttribute('aria-disabled', 'true');
          const label = cb.closest('.resident-reg-space-item');
          if (label) {
            label.classList.add('is-occupied');
            if (!label.querySelector('.resident-reg-occupied-tag')) {
              const badge = document.createElement('span');
              badge.className = 'resident-reg-occupied-tag';
              badge.textContent = 'Occupied';
              label.appendChild(badge);
            }
          }
        }
      });
      updateRegistrationRentPreview();
    }

    // Attach Vanilla JS event listeners for real-time recalculation
    const adultsEl = document.getElementById('newAdultsCount');
    const kidsEl = document.getElementById('newKidsCount');
    if (adultsEl) {
      adultsEl.addEventListener('input', calculateTotalOccupants);
      adultsEl.addEventListener('change', calculateTotalOccupants);
      adultsEl.addEventListener('keyup', calculateTotalOccupants);
    }
    if (kidsEl) {
      kidsEl.addEventListener('input', calculateTotalOccupants);
      kidsEl.addEventListener('change', calculateTotalOccupants);
      kidsEl.addEventListener('keyup', calculateTotalOccupants);
    }

    const regUnitSelectEl = document.getElementById('newUnitId');
    if (regUnitSelectEl) {
      regUnitSelectEl.addEventListener('change', updateRegistrationRentPreview);
    }
    document.querySelectorAll('#addTenantModal .resident-reg-space-checkbox').forEach((cb) => {
      cb.addEventListener('change', updateRegistrationRentPreview);
    });

    // Handle Tenant Creation with Auto-Generated Credentials & Animated Loading State
    let currentGeneratedCreds = null;
    document.getElementById('createTenantForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      if (isSubmittingTenant) return;

      const unitId = parseInt(document.getElementById('newUnitId').value, 10);
      if (occupiedUnitIds.includes(unitId)) {
        showToast("This unit is already occupied and has an existing tenant account. Only one tenant account is allowed per unit.", "error");
        return;
      }

      const moveInVal = document.getElementById('newMoveInDate') ? document.getElementById('newMoveInDate').value.trim() : '';
      if (!moveInVal) {
        showToast("Date of Moving In is required.", "error");
        return;
      }

      const manilaToday = getManilaTodayStr();
      if (moveInVal < manilaToday) {
        showToast("Invalid moving-in date. Please select today or a future date.", "error");
        resetAddTenantModalState();
        return;
      }

      const phoneInput = document.getElementById('newPhone');
      const emergencyPhoneInput = document.getElementById('newEmergencyPhone');
      const phoneVal = phoneInput ? phoneInput.value.replace(/[^0-9]/g, '').slice(0, 11) : '';
      const emergencyPhoneVal = emergencyPhoneInput ? emergencyPhoneInput.value.replace(/[^0-9]/g, '').slice(0, 11) : '';
      if (phoneInput && phoneInput.value !== phoneVal) phoneInput.value = phoneVal;
      if (emergencyPhoneInput && emergencyPhoneInput.value !== emergencyPhoneVal) emergencyPhoneInput.value = emergencyPhoneVal;

      if (!/^\d{11}$/.test(phoneVal)) {
        showTenantCreateInlineError("Contact number must be exactly 11 digits (numbers only).", phoneInput);
        return;
      }
      if (!/^\d{11}$/.test(emergencyPhoneVal)) {
        showTenantCreateInlineError("Contact number must be exactly 11 digits (numbers only).", emergencyPhoneInput);
        return;
      }

      const relSelectEl = document.getElementById('newEmergencyRel');
      const relOtherEl = document.getElementById('newEmergencyRelOther');
      const relSelectVal = relSelectEl ? relSelectEl.value.trim() : '';
      const relOtherVal = relOtherEl ? relOtherEl.value.trim() : '';
      const emergencyRelVal = relSelectVal === 'Others' ? relOtherVal : relSelectVal;
      if (!emergencyRelVal) {
        showTenantCreateInlineError(
          relSelectVal === 'Others'
            ? "Please specify the emergency contact relationship."
            : "Please select an emergency contact relationship.",
          relSelectVal === 'Others' ? relOtherEl : relSelectEl
        );
        return;
      }

      // 1. Immediately disable buttons and display loading animation
      isSubmittingTenant = true;
      const submitBtn = document.getElementById('btnSubmitCreateTenant');
      const cancelBtn = document.getElementById('btnCancelCreateTenant');
      const statusContainer = document.getElementById('tenantCreationStatus');
      const loadingEl = document.getElementById('tenantCreationLoading');
      const successEl = document.getElementById('tenantCreationSuccess');
      const errorEl = document.getElementById('tenantCreationError');

      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.classList.add('btn-loading-state');
        submitBtn.innerHTML = '<span class="clay-spinner" style="width: 15px; height: 15px; border-width: 2px; margin-right: 8px; vertical-align: middle;"></span>Creating Account...';
      }
      if (cancelBtn) {
        cancelBtn.disabled = true;
      }

      if (statusContainer) {
        statusContainer.style.display = 'block';
        statusContainer.style.background = '#eef2ff';
        statusContainer.style.border = '1px solid #c7d2fe';
      }
      if (loadingEl) loadingEl.style.display = 'flex';
      if (successEl) successEl.style.display = 'none';
      if (errorEl) errorEl.style.display = 'none';

      const firstNameVal = document.getElementById('newFirstName') ? document.getElementById('newFirstName').value.trim() : '';
      const middleNameVal = document.getElementById('newMiddleName') ? document.getElementById('newMiddleName').value.trim() : '';
      const lastNameVal = document.getElementById('newLastName') ? document.getElementById('newLastName').value.trim() : '';
      const fullNameVal = [firstNameVal, middleNameVal, lastNameVal].filter(Boolean).join(' ');

      if (!firstNameVal || !lastNameVal) {
        isSubmittingTenant = false;
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.classList.remove('btn-loading-state');
          submitBtn.innerHTML = 'REGISTER';
        }
        if (cancelBtn) cancelBtn.disabled = false;
        if (statusContainer) statusContainer.style.display = 'none';
        showToast("First Name and Last Name are required.", "error");
        return;
      }

      const space1Cb = document.getElementById('newSpace1');
      const space2Cb = document.getElementById('newSpace2');
      const selectedSpaceIds = [];
      document.querySelectorAll('#addTenantModal .resident-reg-space-checkbox').forEach((cb) => {
        if (cb.checked && !cb.disabled) {
          const parsedId = parseInt(cb.dataset.spaceId || cb.value || '0', 10);
          if (!isNaN(parsedId) && parsedId > 0) {
            selectedSpaceIds.push(parsedId);
          }
        }
      });

      const payload = {
        action: 'create',
        unit_id: unitId,
        name: fullNameVal,
        first_name: firstNameVal,
        middle_name: middleNameVal,
        last_name: lastNameVal,
        move_in_date: moveInVal,
        birthday: document.getElementById('newBirthday').value,
        email: document.getElementById('newEmail').value.trim(),
        phone: phoneVal,
        emergency_contact_name: document.getElementById('newEmergencyName').value.trim(),
        emergency_contact_relationship: emergencyRelVal,
        emergency_contact_phone: emergencyPhoneVal,
        total_occupants: parseInt(document.getElementById('newTotalOccupants').value, 10) || 1,
        adults_count: parseInt(document.getElementById('newAdultsCount').value, 10) || 1,
        kids_count: parseInt(document.getElementById('newKidsCount').value, 10) || 0,
        space_1: Boolean(space1Cb && space1Cb.checked && !space1Cb.disabled),
        space_2: Boolean(space2Cb && space2Cb.checked && !space2Cb.disabled),
        additional_space_ids: selectedSpaceIds
      };

      try {
        const res = await fetch('api/tenant_directory_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });

        if (res.status === 403) {
          throw new Error('Your session has expired. Please refresh the page and sign in as Admin again.');
        }
        if (res.status === 504 || res.status === 408) {
          throw new Error('The request timed out. Please check your network and Gmail SMTP connection.');
        }

        let result = null;
        const resText = await res.text();
        try {
          result = JSON.parse(resText);
        } catch (jsonErr) {
          const cleanErr = resText.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
          throw new Error(cleanErr.substring(0, 150) || 'Server returned invalid response format.');
        }

        if (res.ok && result.status === 'success') {
          markRegisteredSpacesOccupied(
            result.assigned_space_numbers || [],
            result.assigned_space_ids || selectedSpaceIds
          );

          // Smooth transition: hide spinner, display success message
          if (loadingEl) loadingEl.style.display = 'none';
          if (successEl) {
            successEl.style.display = 'flex';
            const sText = document.getElementById('tenantCreationSuccessText');
            if (sText) {
              sText.textContent = result.message || "Tenant account created successfully! Account details have been sent to the tenant's email address.";
            }
          }
          if (statusContainer) {
            statusContainer.style.background = '#ecfdf5';
            statusContainer.style.border = '1px solid #a7f3d0';
          }
          showToast(result.message || "Tenant account created successfully! Account details have been sent to the tenant's email address.", "success");
          if (typeof loadDashboardAnalytics === 'function') loadDashboardAnalytics();

          // Transition delay so user experiences the success feedback
          setTimeout(() => {
            isSubmittingTenant = false;
            closeAddTenantModal();
            document.getElementById('createTenantForm').reset();
            calculateTotalOccupants();
            updateRegistrationRentPreview();

            if (result.credentials) {
              result.credentials.unit_id = unitId;
              showCredentialsModal(result.credentials);
            } else {
              window.location.href = `admin_dashboard.php?section=sectionDirectory&unit_id=${unitId}`;
            }
          }, 900);

        } else {
          // Re-enable and show error feedback
          isSubmittingTenant = false;
          if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.classList.remove('btn-loading-state');
            submitBtn.innerHTML = 'REGISTER';
          }
          if (cancelBtn) {
            cancelBtn.disabled = false;
          }
          if (loadingEl) loadingEl.style.display = 'none';
          if (errorEl) {
            errorEl.style.display = 'flex';
            const eText = document.getElementById('tenantCreationErrorText');
            if (eText) {
              eText.textContent = result.message || 'Error creating tenant account.';
            }
          }
          if (statusContainer) {
            statusContainer.style.background = '#fef2f2';
            statusContainer.style.border = '1px solid #fecaca';
          }
          showToast(result.message || 'Error creating tenant', 'error');
        }
      } catch (err) {
        console.error('[Tenant Creation Network/Server Error]:', err);
        isSubmittingTenant = false;
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.classList.remove('btn-loading-state');
          submitBtn.innerHTML = 'REGISTER';
        }
        if (cancelBtn) {
          cancelBtn.disabled = false;
        }
        if (loadingEl) loadingEl.style.display = 'none';
        if (errorEl) {
          errorEl.style.display = 'flex';
          const eText = document.getElementById('tenantCreationErrorText');
          if (eText) {
            let userMsg = err.message || 'Network or server error creating tenant account.';
            if (typeof navigator !== 'undefined' && navigator.onLine === false) {
              userMsg = 'Network disconnected. Please check your internet connection and try again.';
            } else if (userMsg.toLowerCase().includes('failed to fetch') || userMsg.toLowerCase().includes('networkerror') || userMsg.toLowerCase().includes('load failed')) {
              userMsg = 'Cannot reach server. Please ensure XAMPP (Apache and MySQL) is active and your network connection is stable.';
            }
            eText.textContent = userMsg;
          }
        }
        if (statusContainer) {
          statusContainer.style.background = '#fef2f2';
          statusContainer.style.border = '1px solid #fecaca';
        }
        showToast(err.message || 'Network error creating tenant', 'error');
      }
    });

    function showCredentialsModal(creds) {
      currentGeneratedCreds = creds;
      document.getElementById('credTenantName').textContent = creds.name;
      document.getElementById('credUnitNumber').textContent = creds.unit_number;
      document.getElementById('credUsername').textContent = creds.username;
      document.getElementById('credPassword').textContent = creds.password;
      openModal('tenantCredentialsModal');
    }

    function closeCredentialsModalAndReload() {
      const modal = document.getElementById('tenantCredentialsModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      const uId = currentGeneratedCreds && currentGeneratedCreds.unit_id ? currentGeneratedCreds.unit_id : null;
      if (uId) {
        window.location.href = `admin_dashboard.php?section=sectionDirectory&unit_id=${uId}`;
      } else {
        window.location.href = `admin_dashboard.php?section=sectionDirectory`;
      }
    }

    function copyCredField(elemId, btn) {
      const val = document.getElementById(elemId).textContent;
      navigator.clipboard.writeText(val).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = `<span style="display:inline-flex;align-items:center;gap:4px;">${window.rcIcon('check', 'w-3.5 h-3.5')} Copied!</span>`;
        setTimeout(() => btn.innerHTML = orig, 1800);
        showToast('Copied: ' + val, 'success');
      });
    }

    function copyAllCredentials(btn) {
      if (!currentGeneratedCreds) return;
      const text = `TaraRent Resident Account\nResident: ${currentGeneratedCreds.name}\nUnit: ${currentGeneratedCreds.unit_number}\nUsername: ${currentGeneratedCreds.username}\nPassword: ${currentGeneratedCreds.password}`;
      navigator.clipboard.writeText(text).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('check', 'w-4 h-4')} All Copied!</span>`;
        setTimeout(() => btn.innerHTML = orig, 1800);
        showToast('All login details copied to clipboard!', 'success');
      });
    }

    // =========================================================================
    // EXPANDED TENANT DETAILS & DIRECT ID PREVIEW (LANDLORD UI)
    // - Immediately displays uploaded Valid ID image without extra clicks.
    // =========================================================================
    // MODAL CONTROLLERS & DATA BINDING: TENANT DETAILS & DIRECTORY
    // Rebuilt to strictly match image_56da2c.png layout and styling.
    // - Header: UNIT 1 with 1 BR | 1 CR and OCCUPIED badge.
    // - Top Card: Tenant Information (Full width, brown bg, divider, emergency contact, move-in date).
    // - Bottom Cards: Tenant Identification Information & Billing Information.
    // =========================================================================
    window.currentActiveTenantIdPhoto = null;
    window.currentActiveTenantIdPhotoUrl = null;
    window.currentActiveTenantReceiptPhoto = null;

    function resolveTenantIdImageUrl(rawFilename, resolvedUrl) {
      if (typeof resolvedUrl === 'string' && resolvedUrl.trim() !== '') {
        return resolvedUrl.trim();
      }
      if (resolvedUrl === '') {
        return '';
      }
      const raw = String(rawFilename || '').trim();
      if (!raw) return '';
      if (raw.startsWith('http://') || raw.startsWith('https://') || raw.startsWith('/')) {
        return raw;
      }
      if (raw.startsWith('uploads/')) {
        return raw;
      }
      return 'uploads/id_verifications/' + encodeURIComponent(raw);
    }

    function viewTenantIdImage() {
      if (!window.currentActiveTenantIdPhoto || window.currentActiveTenantIdPhoto.trim() === '') {
        showToast('Identification document is locked until account verification is complete.', 'warning');
        return;
      }
      const m = document.getElementById('viewIdImageModal');
      const img = document.getElementById('viewIdModalImg');
      const empty = document.getElementById('viewIdModalEmpty');
      if (!m || !img) return;

      const showMissingFallback = () => {
        img.onerror = null;
        img.onload = null;
        img.removeAttribute('src');
        img.style.display = 'none';
        if (empty) {
          empty.classList.remove('hidden');
          empty.style.display = 'block';
        }
      };

      const resolvedSrc = resolveTenantIdImageUrl(window.currentActiveTenantIdPhoto, window.currentActiveTenantIdPhotoUrl);
      if (!resolvedSrc) {
        showMissingFallback();
        openModal('viewIdImageModal');
        if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
        return;
      }

      img.onerror = showMissingFallback;
      img.onload = () => {
        img.style.display = 'block';
        if (empty) {
          empty.classList.add('hidden');
          empty.style.display = 'none';
        }
      };
      img.src = resolvedSrc;
      img.style.display = 'block';
      if (empty) {
        empty.classList.add('hidden');
        empty.style.display = 'none';
      }
      openModal('viewIdImageModal');
      if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
    }

    function formatManilaDateTimeClient(raw, includeTime = true) {
      const val = String(raw || '').trim();
      if (!val || val === '0000-00-00' || val === '0000-00-00 00:00:00') return '';

      // Preserve date-only fields without fabricating 12:00 AM
      const dateOnlyMatch = val.match(/^(\d{4})-(\d{2})-(\d{2})$/);
      const manilaOptsDate = { timeZone: 'Asia/Manila', month: 'short', day: '2-digit', year: 'numeric' };
      const manilaOptsDateTime = { timeZone: 'Asia/Manila', month: 'short', day: '2-digit', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true };

      let dt = null;
      if (dateOnlyMatch) {
        dt = new Date(`${dateOnlyMatch[1]}-${dateOnlyMatch[2]}-${dateOnlyMatch[3]}T00:00:00+08:00`);
        return Number.isNaN(dt.getTime()) ? val : dt.toLocaleDateString('en-US', manilaOptsDate);
      }

      const hasExplicitTz = /(?:Z|[+-]\d{2}(?::?\d{2})?|UTC|GMT)$/i.test(val);
      let normalized = val.replace(' ', 'T');
      if (!hasExplicitTz) {
        normalized = normalized.replace(/\.\d+$/, '') + '+08:00';
      } else {
        normalized = normalized.replace(/\.(\d{3})\d+(?=(?:Z|[+-]\d{2}))/i, '.$1');
      }

      dt = new Date(normalized);
      if (Number.isNaN(dt.getTime())) {
        dt = new Date(val);
      }
      if (Number.isNaN(dt.getTime())) {
        return val;
      }

      if (!includeTime) {
        return dt.toLocaleDateString('en-US', manilaOptsDate);
      }
      const dPart = dt.toLocaleDateString('en-US', manilaOptsDate);
      const tPart = dt.toLocaleTimeString('en-US', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit', hour12: true });
      return `${dPart} • ${tPart}`;
    }

    function pickPaymentSubmissionRaw(p) {
      if (!p) return '';
      const st = String(p.status || '').toLowerCase().trim();
      if (p.created_at && st !== 'pending_setup' && st !== 'unpaid') {
        return String(p.created_at);
      }
      return String(p.payment_date || p.created_at || '');
    }

    function extractMediaExtension(rawItem, resolvedUrl = '') {
      const checkCandidate = (cand) => {
        const s = String(cand || '').trim();
        if (!s) return '';
        const qIdx = s.indexOf('?');
        if (qIdx >= 0) {
          try {
            const params = new URLSearchParams(s.slice(qIdx + 1));
            const qp = params.get('path') || params.get('file') || '';
            if (qp) {
              const qpExt = qp.split('/').pop().split('.').pop().toLowerCase();
              if (qpExt && qpExt !== qp.toLowerCase()) return qpExt;
            }
          } catch (e) {}
        }
        const cleanPath = s.split('?')[0].split('#')[0];
        const base = cleanPath.split('/').pop() || '';
        const dotIdx = base.lastIndexOf('.');
        return dotIdx >= 0 ? base.slice(dotIdx + 1).toLowerCase() : '';
      };
      return checkCandidate(rawItem) || checkCandidate(resolvedUrl) || '';
    }

    function resolveUploadMediaCandidate(rawItem, defaultBucket = 'general') {
      const cleanedRaw = String(rawItem || '').trim().replace(/\\/g, '/');
      if (!cleanedRaw) return { primary: '', fallback: '' };

      if (/^(data:image\/|blob:)/i.test(cleanedRaw)) {
        return { primary: cleanedRaw, fallback: '' };
      }

      // Already a media endpoint URL
      if (/^\/?api\/media\.php\?/i.test(cleanedRaw)) {
        const normApi = cleanedRaw.replace(/^\/+/, '');
        return { primary: normApi, fallback: '' };
      }

      if (/^https?:\/\//i.test(cleanedRaw)) {
        const baseName = cleanedRaw.split('?')[0].split('/').pop() || '';
        const fallbackMedia = baseName
          ? ('api/media.php?path=' + encodeURIComponent(defaultBucket + '/' + decodeSafeSegment(baseName)))
          : '';
        return { primary: cleanedRaw, fallback: fallbackMedia };
      }

      // Normalize leading slashes and singular /upload/ typos -> uploads/
      let normalized = cleanedRaw.replace(/^\.\//, '').replace(/^\/+/, '').replace(/\/{2,}/g, '/');
      if (/^upload\//i.test(normalized)) {
        normalized = 'uploads/' + normalized.slice('upload/'.length);
      }

      let relBucketPath = normalized;
      if (/^uploads\//i.test(normalized)) {
        relBucketPath = normalized.slice('uploads/'.length);
      } else if (!normalized.includes('/')) {
        relBucketPath = defaultBucket + '/' + normalized;
      }

      const safeRelPath = encodeRelativeSegments(relBucketPath);
      const localUploadsUrl = 'uploads/' + safeRelPath;
      const dbMediaUrl = 'api/media.php?path=' + encodeURIComponent(relBucketPath);

      return {
        primary: dbMediaUrl,
        fallback: localUploadsUrl
      };
    }

    function resolveTenantReceiptImageUrl(rawFilename) {
      return resolveUploadMediaCandidate(rawFilename, 'receipts').primary;
    }

    function viewTenantReceiptPhoto() {
      const m = document.getElementById('viewReceiptImageModal');
      const img = document.getElementById('viewReceiptModalImg');
      const empty = document.getElementById('viewReceiptModalEmpty');
      if (!m || !img) return;

      const showMissingReceiptFallback = (customMsg = 'No proof of payment photo available.') => {
        img.onerror = null;
        img.onload = null;
        img.removeAttribute('src');
        img.style.display = 'none';
        if (empty) {
          empty.textContent = customMsg;
          empty.classList.remove('hidden');
          empty.style.display = 'block';
        }
      };

      const resolved = resolveUploadMediaCandidate(window.currentActiveTenantReceiptPhoto, 'receipts');
      if (!resolved.primary) {
        showMissingReceiptFallback();
        openModal('viewReceiptImageModal');
        if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
        return;
      }

      let triedFallback = false;
      img.onerror = () => {
        if (!triedFallback && resolved.fallback && resolved.fallback !== img.getAttribute('src')) {
          triedFallback = true;
          img.src = resolved.fallback;
          return;
        }
        showMissingReceiptFallback();
      };
      img.onload = () => {
        img.style.display = 'block';
        if (empty) {
          empty.classList.add('hidden');
          empty.style.display = 'none';
        }
      };
      img.src = resolved.primary;
      img.style.display = 'block';
      if (empty) {
        empty.classList.add('hidden');
        empty.style.display = 'none';
      }
      openModal('viewReceiptImageModal');
      if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
    }

    function openTenantDetailsModal(t, unitNumber, unitId) {
      if (!t) return;

      // Cache files for lightbox viewers
      window.currentActiveTenantIdPhoto = t.id_photo_filename || null;
      window.currentActiveTenantIdPhotoUrl = Object.prototype.hasOwnProperty.call(t, 'id_photo_url') ? (t.id_photo_url || '') : undefined;
      window.currentActiveTenantReceiptPhoto = null;

      // 1. Resolve Unit information (Unit Number, Subunit 1 BR | 1 CR, Occupancy)
      const uId = parseInt(unitId || (t ? t.unit_id : 0), 10);
      const unitObj = (window.directoryUnitsData || []).find(u => parseInt(u.unit_id || u.id, 10) === uId);

      const uNumRaw = (unitObj && unitObj.unit_number) ? unitObj.unit_number : (unitNumber || 'UNIT ' + (uId || '1'));
      const unitHeading = uNumRaw.toLowerCase().startsWith('unit') ? uNumRaw.toUpperCase() : ('UNIT ' + uNumRaw.toUpperCase());
      const uNumEl = document.getElementById('tdModalUnitNumber');
      if (uNumEl) uNumEl.textContent = unitHeading;

      const br = (unitObj && unitObj.bedrooms) ? unitObj.bedrooms : 1;
      const cr = (unitObj && unitObj.bathrooms) ? Math.round(unitObj.bathrooms) : 1;
      const uDetEl = document.getElementById('tdModalUnitDetails');
      if (uDetEl) uDetEl.textContent = `${br} BR | ${cr} CR`;

      // Occupancy Badge
      const isMovedOut = (t.rental_status === 'moved_out');
      const occBadge = document.getElementById('tdModalOccupancyBadge');
      if (occBadge) {
        occBadge.style.backgroundColor = '';
        occBadge.style.color = '';
        if (!isMovedOut) {
          occBadge.textContent = 'OCCUPIED';
          occBadge.className = 'td-badge-pill td-badge-success';
        } else {
          occBadge.textContent = 'MOVED OUT';
          occBadge.className = 'td-badge-pill td-badge-warning';
        }
      }

      // 2. Tenant Information (Profile, Contact, Emergency, Move-in Date)
      // Format Date Helper (MM/DD/YYYY)
      const fmtDate = (dStr) => {
        if (!dStr) return '-';
        const d = new Date(dStr.includes('T') ? dStr : dStr + 'T00:00:00');
        if (isNaN(d.getTime())) return dStr;
        const mm = String(d.getMonth() + 1).padStart(2, '0');
        const dd = String(d.getDate()).padStart(2, '0');
        const yyyy = d.getFullYear();
        return `${mm}/${dd}/${yyyy}`;
      };

      // Format Short Date (MM/DD/YY)
      const fmtShortDate = (dStr) => {
        if (!dStr) return '--/--/--';
        const d = new Date(dStr.includes('T') ? dStr : dStr + 'T00:00:00');
        if (isNaN(d.getTime())) return dStr;
        const mm = String(d.getMonth() + 1).padStart(2, '0');
        const dd = String(d.getDate()).padStart(2, '0');
        const yy = String(d.getFullYear()).slice(-2);
        return `${mm}/${dd}/${yy}`;
      };

      const syncModalTenantProfile = (profile) => {
        if (!profile) return;

        // Assigned unit & occupancy binding
        const pUnitId = parseInt(profile.unit_id || uId || 0, 10);
        const pUnitNum = profile.unit_number || (unitObj && unitObj.unit_number) || unitNumber || ('UNIT ' + (pUnitId || '1'));
        const pUnitHeading = pUnitNum.toLowerCase().startsWith('unit') ? pUnitNum.toUpperCase() : ('UNIT ' + pUnitNum.toUpperCase());
        if (uNumEl) uNumEl.textContent = pUnitHeading;
        const pBr = parseInt(profile.bedrooms || (unitObj && unitObj.bedrooms) || 1, 10) || 1;
        const pCr = formatBathCount(profile.bathrooms ?? (unitObj && unitObj.bathrooms) ?? 1);
        if (uDetEl) uDetEl.textContent = `${pBr} BR | ${pCr} CR`;

        const pMovedOut = (profile.rental_status === 'moved_out');
        if (occBadge) {
          occBadge.style.backgroundColor = '';
          occBadge.style.color = '';
          if (!pMovedOut) {
            occBadge.textContent = 'OCCUPIED';
            occBadge.className = 'td-badge-pill td-badge-success';
          } else {
            occBadge.textContent = 'MOVED OUT';
            occBadge.className = 'td-badge-pill td-badge-warning';
          }
        }

        // Name & Username/Code
        const tNameEl = document.getElementById('tdModalTenantName');
        if (tNameEl) tNameEl.textContent = (profile.name || 'Resident').toUpperCase();

        const usernameEl = document.getElementById('tdModalUsername');
        const uname = String(profile.username || '').trim();
        if (usernameEl) {
          if (uname) {
            usernameEl.textContent = uname.toUpperCase();
            usernameEl.style.display = 'inline-block';
          } else {
            usernameEl.textContent = '';
            usernameEl.style.display = 'none';
          }
        }

        // Circular Avatar Photo or Fallback Initial
        const avatarImg = document.getElementById('tdModalAvatarImg');
        const avatarInit = document.getElementById('tdModalAvatarInitial');
        const initialChar = (String(profile.name || 'T').trim().charAt(0) || 'T').toUpperCase();
        if (avatarInit) avatarInit.textContent = initialChar;

        const avatarSrc = resolveTenantAvatarSrc(profile);
        if (avatarImg && avatarInit) {
          if (avatarSrc) {
            avatarImg.onerror = () => {
              avatarImg.style.display = 'none';
              avatarInit.style.display = '';
            };
            avatarImg.alt = profile.name ? `${profile.name} profile photo` : 'Tenant profile photo';
            avatarImg.src = avatarSrc;
            avatarImg.style.display = 'block';
            avatarInit.style.display = 'none';
          } else {
            avatarImg.onerror = null;
            avatarImg.removeAttribute('src');
            avatarImg.style.display = 'none';
            avatarInit.style.display = '';
          }
        } else if (avatarInit) {
          avatarInit.textContent = initialChar;
        }

        // Contact, Birthday, Move-in & Emergency Info
        const moveInDateEl = document.getElementById('tdModalMoveInDate');
        if (moveInDateEl) moveInDateEl.textContent = fmtDate(profile.move_in_date || profile.created_at);

        const bdayEl = document.getElementById('tdModalBirthday');
        if (bdayEl) bdayEl.textContent = profile.birthday ? fmtDate(profile.birthday) : 'N/A';

        const phoneEl = document.getElementById('tdModalPhone');
        if (phoneEl) phoneEl.textContent = profile.phone || 'N/A';

        const emailEl = document.getElementById('tdModalEmail');
        if (emailEl) emailEl.textContent = profile.email || 'N/A';

        const emNameEl = document.getElementById('tdModalEmergencyName');
        if (emNameEl) emNameEl.textContent = profile.emergency_contact_name || profile.emergency_contact || 'None listed';

        const emRelEl = document.getElementById('tdModalEmergencyRel');
        if (emRelEl) emRelEl.textContent = profile.emergency_contact_relationship || 'N/A';

        const emPhoneEl = document.getElementById('tdModalEmergencyPhone');
        if (emPhoneEl) emPhoneEl.textContent = profile.emergency_contact_phone || 'N/A';
      };

      syncModalTenantProfile(t);

      // 3. Tenant Identification Information & Privacy Masking
      const isVerified = (parseInt(t.is_verified, 10) === 1) && ((t.verification_status || '').toLowerCase() === 'verified');
      const vStatus = (t.verification_status || 'unverified').toLowerCase();
      
      const idStatusBadge = document.getElementById('tdModalIdStatusBadge');
      const idDetailsContainer = document.getElementById('tdModalIdDetailsContainer');

      if (idStatusBadge) {
        idStatusBadge.style.backgroundColor = '';
        idStatusBadge.style.color = '';
        if (isVerified) {
          idStatusBadge.textContent = 'VERIFIED';
          idStatusBadge.className = 'td-badge-pill td-badge-success';
        } else if (vStatus === 'pending' || vStatus === 'pending_liveness') {
          idStatusBadge.textContent = 'PENDING';
          idStatusBadge.className = 'td-badge-pill td-badge-warning';
        } else {
          idStatusBadge.textContent = 'UNVERIFIED';
          idStatusBadge.className = 'td-badge-pill td-badge-danger';
        }
      }

      if (idDetailsContainer) {
        if (isVerified && t.id_type && t.id_photo_filename) {
          // Verified: Display ID Icon, ID Type text, and clickable [view id] link
          idDetailsContainer.innerHTML = `
            <div id="tdModalVerifiedIdSection" class="td-verified-id-box">
              <svg class="w-16 h-12 flex-shrink-0 drop-shadow-sm" viewBox="0 0 72 52" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" style="width: 60px; height: 44px; flex-shrink: 0;">
                <rect x="2" y="2" width="68" height="48" rx="8" fill="#F8E5E5" stroke="#1A120B" stroke-width="2.5"/>
                <rect x="2" y="2" width="68" height="14" rx="8" fill="#F47272" stroke="#1A120B" stroke-width="2.5"/>
                <rect x="8" y="20" width="20" height="24" rx="4" fill="#FFFFFF" stroke="#1A120B" stroke-width="2"/>
                <circle cx="18" cy="27" r="3.5" fill="#1A120B"/>
                <path d="M11 40c0-3.5 3-5 7-5s7 1.5 7 5" stroke="#1A120B" stroke-width="2" stroke-linecap="round" fill="#1A120B"/>
                <text x="33" y="28" font-family="sans-serif" font-weight="900" font-size="9" fill="#1A120B">ID</text>
                <line x1="45" y1="26" x2="62" y2="26" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                <line x1="33" y1="34" x2="62" y2="34" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                <line x1="33" y1="40" x2="54" y2="40" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
              </svg>
              <div>
                <div id="tdModalIdType" class="td-id-type-title">
                  ${t.id_type.toUpperCase()}
                </div>
                <button type="button" 
                        id="tdModalBtnViewId" 
                        onclick="viewTenantIdImage()" 
                        class="td-btn-view-id">
                  <i data-lucide="eye" style="width: 13px; height: 13px;" aria-hidden="true"></i>
                  <span>[view id]</span>
                </button>
              </div>
            </div>
          `;
          window.currentActiveTenantIdPhoto = t.id_photo_filename;
          window.currentActiveTenantIdPhotoUrl = Object.prototype.hasOwnProperty.call(t, 'id_photo_url') ? (t.id_photo_url || '') : undefined;
          if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
        } else {
          // Unverified / Pending Fallback: Grayed-out placeholder, NO <a> tags, NO triggers
          const placeholderText = (vStatus === 'pending' || vStatus === 'pending_liveness')
            ? 'ID Hidden (Pending Verification)'
            : 'ID Hidden (Unverified Account)';
          idDetailsContainer.innerHTML = `
            <div id="tdModalUnverifiedIdSection" class="td-id-locked-box">
              <div style="display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 800; color: #3A2C1D;">
                <span id="tdModalHiddenIdPlaceholder">${placeholderText}</span>
              </div>
              <p style="font-size: 11.5px; color: #5C462D; margin: 4px 0 0 0; font-weight: 600;">
                Identification documents are locked until account verification is complete.
              </p>
            </div>
          `;
          window.currentActiveTenantIdPhoto = null;
          window.currentActiveTenantIdPhotoUrl = null;
        }
      }

      // 4. Billing Information (Unified with Tenant Portal Payment Summary)
      const baseRent = parseFloat(t.monthly_rent || (unitObj ? unitObj.monthly_rent : 3000)) || 3000;
      const depLabel = document.getElementById('tdModalDepositLabel');
      const depBadge = document.getElementById('tdModalDepositStatusBadge');
      const payBadge = document.getElementById('tdModalPaymentStatusBadge');
      const advRow = document.getElementById('tdModalAdvanceCreditRow');
      const advBadge = document.getElementById('tdModalAdvanceCreditBadge');
      const lateStandingBadge = document.getElementById('tdModalLateStatusBadge');
      const monthlyRateEl = document.getElementById('tdModalMonthlyRate');
      const dueEl = document.getElementById('tdModalDueDate');
      const paidEl = document.getElementById('tdModalPaidOnDate');
      const totPaidEl = document.getElementById('tdModalTotalPaid');
      const totEl = document.getElementById('tdModalTotalAmount');
      const receiptThumb = document.getElementById('tdModalReceiptThumbnail');
      const receiptBtnLabel = document.getElementById('tdModalReceiptBtnLabel');

      const fmtPeso = (val) => `₱${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

      const syncModalBillingSummary = (info, latestRentObj = null, latestDepositObj = null) => {
        if (!info) return;
        const settle = info.settlement || {};
        const monthlyRate = parseFloat(info.monthly_rate ?? info.total_monthly_rent ?? baseRent) || baseRent;
        const actualOwed = parseFloat(info.actual_owed ?? settle.actual_owed ?? (info.is_paid_up ? 0 : monthlyRate)) || 0;
        const totalPaid = parseFloat(info.total_paid ?? settle.total_amount_paid ?? 0) || 0;
        const advCredit = parseFloat(info.advance_credit ?? settle.advance_credit ?? 0) || 0;
        const isCredit = !!info.is_credit_balance || advCredit > 0.01;
        const isPaidUp = (typeof info.is_paid_up === 'boolean') ? info.is_paid_up : (actualOwed <= 0.01);
        const overdueDaysVal = isPaidUp ? 0 : (parseInt(info.overdue_days ?? settle.overdue_days ?? 0, 10) || 0);
        const covMonths = isPaidUp ? (parseInt(info.months_covered_by_credit || 0, 10) || 0) : 0;
        const covUntil = info.covered_until_display ? String(info.covered_until_display) : '';

        // Payment Status badge
        const payStatusText = String(
          info.payment_status ||
          (isPaidUp ? 'PAID' : (overdueDaysVal > 0 ? 'OVERDUE' : ((settle.pending_count > 0 && settle.unpaid_count === 0) ? 'PENDING' : 'UNPAID')))
        ).toUpperCase();
        if (payBadge) {
          payBadge.style.backgroundColor = '';
          payBadge.style.color = '';
          payBadge.textContent = payStatusText;
          payBadge.className = payStatusText === 'PAID'
            ? 'td-badge-pill td-badge-success'
            : (payStatusText === 'PENDING' ? 'td-badge-pill td-badge-warning' : 'td-badge-pill td-badge-danger');
        }

        // Standing badge
        if (lateStandingBadge) {
          lateStandingBadge.style.backgroundColor = '';
          lateStandingBadge.style.color = '';
          if (!isPaidUp && overdueDaysVal > 0) {
            lateStandingBadge.textContent = `OVERDUE (${overdueDaysVal} ${overdueDaysVal === 1 ? 'DAY' : 'DAYS'} LATE)`;
            lateStandingBadge.className = 'td-badge-pill td-badge-danger';
          } else if (!isPaidUp) {
            const fallbackLabel = String(info.standing_label || 'UNPAID BALANCE').toUpperCase();
            lateStandingBadge.textContent = fallbackLabel;
            lateStandingBadge.className = 'td-badge-pill td-badge-warning';
          } else if (covMonths > 0) {
            lateStandingBadge.textContent = covUntil ? `PAID IN ADVANCE (${covUntil.toUpperCase()})` : 'PAID IN ADVANCE';
            lateStandingBadge.className = 'td-badge-pill td-badge-success';
          } else {
            lateStandingBadge.textContent = 'UP TO DATE';
            lateStandingBadge.className = 'td-badge-pill td-badge-success';
          }
        }

        // Advance Deposit status
        let depAmt = parseFloat(info.deposit_amount ?? (latestDepositObj ? (latestDepositObj.amount_due || latestDepositObj.amount_paid) : 0) ?? baseRent) || baseRent;
        let depLabelStatus = String(info.deposit_status_label || '').toUpperCase();
        if (!depLabelStatus && latestDepositObj) {
          const ldAmt = parseFloat(latestDepositObj.amount_paid) || 0;
          const ldSt = String(latestDepositObj.status || '').toLowerCase();
          depLabelStatus = (['approved', 'verified', 'paid'].includes(ldSt) || (depAmt > 0 && ldAmt >= depAmt))
            ? 'PAID'
            : (ldSt === 'pending' ? 'PENDING' : 'UNPAID');
        }
        if (!depLabelStatus) depLabelStatus = 'UNPAID';
        if (depLabel) depLabel.textContent = `ADVANCE DEPOSIT: ${fmtPeso(depAmt)}`;
        if (depBadge) {
          depBadge.textContent = depLabelStatus;
          depBadge.className = depLabelStatus === 'PAID'
            ? 'td-badge-pill td-badge-success'
            : (depLabelStatus === 'PENDING' ? 'td-badge-pill td-badge-warning' : 'td-badge-pill td-badge-danger');
          depBadge.style.backgroundColor = '';
          depBadge.style.color = '';
        }

        // Advance Credit banner row
        if (advRow && advBadge) {
          if (advCredit > 0.01) {
            const suffix = covMonths > 0
              ? ` (${covMonths} mo${covMonths === 1 ? '' : 's'}${covUntil ? ' · until ' + covUntil : ''})`
              : '';
            advBadge.textContent = `${info.advance_credit_formatted || ('+' + fmtPeso(advCredit))}${suffix}`;
            advRow.style.display = 'flex';
          } else {
            advRow.style.display = 'none';
          }
        }

        // Metrics grid
        if (monthlyRateEl) {
          monthlyRateEl.textContent = info.monthly_rate_formatted || fmtPeso(monthlyRate);
        }
        if (totEl) {
          totEl.style.color = '';
          if (isCredit) {
            totEl.textContent = info.current_balance_formatted || `+${fmtPeso(advCredit)}`;
            totEl.style.color = '#15803D';
          } else if (actualOwed > 0.01) {
            totEl.textContent = info.current_balance_formatted || fmtPeso(actualOwed);
            totEl.style.color = '#B91C1C';
          } else {
            totEl.textContent = info.current_balance_formatted || '₱0.00';
            totEl.style.color = '#15803D';
          }
        }
        if (totPaidEl) {
          totPaidEl.textContent = info.total_paid_formatted || fmtPeso(totalPaid);
        }
        if (dueEl) {
          const nextDueText = info.next_due_date_formatted || (info.next_due_date ? fmtShortDate(info.next_due_date) : (latestRentObj && latestRentObj.due_date ? fmtShortDate(latestRentObj.due_date) : '--/--/--'));
          dueEl.textContent = nextDueText;
        }
        if (paidEl) {
          const paidDateText = info.last_paid_date_formatted || (info.last_paid_date ? fmtShortDate(info.last_paid_date) : '--/--/--');
          paidEl.textContent = paidDateText;
        }

        const resolvedReceipt = info.latest_receipt_filename
          || (latestRentObj && latestRentObj.receipt_filename)
          || (latestDepositObj && latestDepositObj.receipt_filename)
          || null;
        if (resolvedReceipt) {
          window.currentActiveTenantReceiptPhoto = resolvedReceipt;
        }
        if (receiptThumb && receiptBtnLabel) {
          if (window.currentActiveTenantReceiptPhoto) {
            receiptBtnLabel.textContent = 'VIEW PHOTO';
            receiptThumb.style.opacity = '1';
            receiptThumb.style.cursor = 'pointer';
          } else {
            receiptBtnLabel.textContent = 'NO RECEIPT';
            receiptThumb.style.opacity = '0.58';
            receiptThumb.style.cursor = 'not-allowed';
          }
        }
      };

      syncModalBillingSummary(t);

      // 5. Asynchronously Fetch Real-Time Billing & Receipt Data
      if (t.id) {
        fetch(`api/tenant_directory_api.php?action=get_tenant_billing&tenant_id=${encodeURIComponent(t.id)}`)
          .then(res => res.json())
          .then(data => {
            if (data && data.status === 'success') {
              if (data.tenant) {
                // Re-bind live tenant account profile (avatar, name, username, contact, birthday, unit)
                syncModalTenantProfile(data.tenant);
                if (Array.isArray(window.directoryUnitsData)) {
                  let directoryNeedsRedraw = false;
                  window.directoryUnitsData.forEach(u => {
                    if (Array.isArray(u.tenants)) {
                      let touched = false;
                      u.tenants = u.tenants.map(cached => {
                        if (parseInt(cached.id, 10) === parseInt(data.tenant.id, 10)) {
                          touched = true;
                          if (
                            cached.name !== data.tenant.name ||
                            cached.avatar_url !== data.tenant.avatar_url ||
                            cached.username !== data.tenant.username ||
                            cached.is_paid_up !== data.tenant.is_paid_up ||
                            cached.standing_label !== data.tenant.standing_label
                          ) {
                            directoryNeedsRedraw = true;
                          }
                          return { ...cached, ...data.tenant };
                        }
                        return cached;
                      });
                      if (touched) {
                        const allSettled = u.tenants.every(occ => !!occ.is_paid_up);
                        const maxOv = Math.max(0, ...u.tenants.map(occ => parseInt(occ.overdue_days || 0, 10) || 0));
                        u.is_paid_up = allSettled;
                        u.overdue_days = allSettled ? 0 : maxOv;
                        u.card_state = allSettled ? 'occupied_paid' : 'occupied_unpaid';
                      }
                    }
                  });
                  if (directoryNeedsRedraw) {
                    renderDirectoryUnitsGrid(window.directoryUnitsData);
                  }
                }
                const liveVerified = (parseInt(data.tenant.is_verified, 10) === 1) && ((data.tenant.verification_status || '').toLowerCase() === 'verified');
                if (liveVerified && data.tenant.id_photo_filename && data.tenant.id_type) {
                  window.currentActiveTenantIdPhoto = data.tenant.id_photo_filename;
                  window.currentActiveTenantIdPhotoUrl = Object.prototype.hasOwnProperty.call(data.tenant, 'id_photo_url') ? (data.tenant.id_photo_url || '') : undefined;
                  if (idDetailsContainer) {
                    idDetailsContainer.innerHTML = `
                      <div id="tdModalVerifiedIdSection" class="td-verified-id-box">
                        <svg class="w-16 h-12 flex-shrink-0 drop-shadow-sm" viewBox="0 0 72 52" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" style="width: 60px; height: 44px; flex-shrink: 0;">
                          <rect x="2" y="2" width="68" height="48" rx="8" fill="#F8E5E5" stroke="#1A120B" stroke-width="2.5"/>
                          <rect x="2" y="2" width="68" height="14" rx="8" fill="#F47272" stroke="#1A120B" stroke-width="2.5"/>
                          <rect x="8" y="20" width="20" height="24" rx="4" fill="#FFFFFF" stroke="#1A120B" stroke-width="2"/>
                          <circle cx="18" cy="27" r="3.5" fill="#1A120B"/>
                          <path d="M11 40c0-3.5 3-5 7-5s7 1.5 7 5" stroke="#1A120B" stroke-width="2" stroke-linecap="round" fill="#1A120B"/>
                          <text x="33" y="28" font-family="sans-serif" font-weight="900" font-size="9" fill="#1A120B">ID</text>
                          <line x1="45" y1="26" x2="62" y2="26" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                          <line x1="33" y1="34" x2="62" y2="34" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                          <line x1="33" y1="40" x2="54" y2="40" stroke="#1A120B" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                        <div>
                          <div id="tdModalIdType" class="td-id-type-title">
                            ${data.tenant.id_type.toUpperCase()}
                          </div>
                          <button type="button" 
                                  id="tdModalBtnViewId" 
                                  onclick="viewTenantIdImage()" 
                                  class="td-btn-view-id">
                            <i data-lucide="eye" style="width: 13px; height: 13px;" aria-hidden="true"></i>
                            <span>[view id]</span>
                          </button>
                        </div>
                      </div>
                    `;
                    if (window.lucide && typeof window.lucide.createIcons === 'function') window.lucide.createIcons();
                  }
                  if (idStatusBadge) {
                    idStatusBadge.textContent = 'VERIFIED';
                    idStatusBadge.className = 'td-badge-pill td-badge-success';
                    idStatusBadge.style.backgroundColor = '';
                    idStatusBadge.style.color = '';
                  }
                } else {
                  window.currentActiveTenantIdPhoto = null;
                  window.currentActiveTenantIdPhotoUrl = null;
                  const liveVStatus = (data.tenant.verification_status || 'unverified').toLowerCase();
                  if (idDetailsContainer) {
                    const placeholderText = (liveVStatus === 'pending' || liveVStatus === 'pending_liveness')
                      ? 'ID Hidden (Pending Verification)'
                      : 'ID Hidden (Unverified Account)';
                    idDetailsContainer.innerHTML = `
                      <div id="tdModalUnverifiedIdSection" class="td-id-locked-box">
                        <div style="display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 800; color: #3A2C1D;">
                          <span id="tdModalHiddenIdPlaceholder">${placeholderText}</span>
                        </div>
                        <p style="font-size: 11.5px; color: #5C462D; margin: 4px 0 0 0; font-weight: 600;">
                          Identification documents are locked until account verification is complete.
                        </p>
                      </div>
                    `;
                  }
                  if (idStatusBadge) {
                    idStatusBadge.style.backgroundColor = '';
                    idStatusBadge.style.color = '';
                    if (liveVStatus === 'pending' || liveVStatus === 'pending_liveness') {
                      idStatusBadge.textContent = 'PENDING';
                      idStatusBadge.className = 'td-badge-pill td-badge-warning';
                    } else {
                      idStatusBadge.textContent = 'UNVERIFIED';
                      idStatusBadge.className = 'td-badge-pill td-badge-danger';
                    }
                  }
                }

                syncModalBillingSummary(data.tenant, data.latest_rent || null, data.latest_deposit || null);
              }
            }
          })
          .catch(err => console.warn('Could not load tenant billing details:', err));
      }

      // Bind Move-Out / Settlement confirmation button
      const delBtn = document.getElementById('tdBtnDelete');
      if (delBtn) {
        delBtn.innerHTML = isMovedOut
          ? `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('shield-check', 'w-4 h-4')} Verify Settlement &amp; Archive</span>`
          : `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('log-out', 'w-4 h-4')} Mark as Moved Out</span>`;
        delBtn.onclick = () => openMoveOutConfirmModal({
          tenantId: parseInt(t.id, 10),
          tenantName: t.name || 'Tenant',
          username: t.username || '',
          unitNumber: uNumRaw,
          unitId: uId,
          moveInDate: t.move_in_date || '',
          alreadyMovedOut: isMovedOut
        });
      }

      openModal('tenantDetailsModal');
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }

    function closeTenantDetailsModal(fromCloseModal = false) {
      const modal = document.getElementById('tenantDetailsModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('tenantDetailsModal');
      }
    }

    // Dynamic UI counter & unit card sync for tenant directory
    function updateUnitTenantCount(unitId) {
      const uIdNum = parseInt(unitId, 10);
      const unitLabel = UNIT_LABELS[String(unitId)] || `Unit ${unitId}`;
      let remaining = 0;

      if (Array.isArray(window.directoryUnitsData)) {
        const unitObj = window.directoryUnitsData.find(u => parseInt(u.id, 10) === uIdNum);
        if (unitObj && Array.isArray(unitObj.tenants)) {
          remaining = unitObj.tenants.filter(t => (t.rental_status || 'active') !== 'archived').length;
          unitObj.is_occupied = remaining > 0;
          if (!unitObj.is_occupied) {
            unitObj.is_paid_up = false;
            unitObj.card_state = 'available';
          }
        }
        renderDirectoryUnitsGrid(window.directoryUnitsData);
      }

      if (remaining === 0) {
        // Release occupancy status for this unit
        occupiedUnitIds = occupiedUnitIds.filter(id => id !== uIdNum);

        // Enable unit in addTenantModal select dropdown
        const selectEl = document.getElementById('newUnitId');
        if (selectEl) {
          const opt = selectEl.querySelector(`option[value="${unitId}"]`);
          if (opt) {
            opt.disabled = false;
            opt.style.color = '';
            opt.textContent = `${unitLabel} (Available)`;
          }
        }
      }
    }

    // =========================================================================
    // CONTEXTUAL ROUTING: TENANT DELETION
    // When the landlord deletes a tenant account, the system refreshes or stays
    // exactly where they are (inside the specific unit folder).
    // It strictly DOES NOT redirect them back to the main Landlord Dashboard.
    // =========================================================================
    let isDeletingTenant = false;
    let isSubmittingOwnerDelete = false;
    let pendingOwnerDeleteContext = null;

    function clearOwnerDeletePasswordError() {
      const errEl = document.getElementById('ownerDeleteErrorAlert');
      if (errEl) {
        errEl.style.display = 'none';
        errEl.textContent = '';
      }
    }

    function toggleOwnerDeletePasswordVisibility() {
      const pwInput = document.getElementById('ownerDeletePasswordInput');
      const toggleBtn = document.getElementById('btnToggleOwnerDeletePass');
      if (!pwInput || !toggleBtn) return;

      if (pwInput.type === 'password') {
        pwInput.type = 'text';
        toggleBtn.innerHTML = window.rcIcon('eye-off', '', 'style="width:18px;height:18px;pointer-events:none;"');
        toggleBtn.setAttribute('aria-label', 'Hide password');
        toggleBtn.setAttribute('title', 'Hide Password');
      } else {
        pwInput.type = 'password';
        toggleBtn.innerHTML = window.rcIcon('eye', '', 'style="width:18px;height:18px;pointer-events:none;"');
        toggleBtn.setAttribute('aria-label', 'Show password');
        toggleBtn.setAttribute('title', 'Show Password');
      }
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }

    function openOwnerDeleteConfirmModal(context) {
      if (isSubmittingOwnerDelete) return;
      pendingOwnerDeleteContext = context;

      const modal = document.getElementById('ownerDeleteConfirmModal');
      const titleEl = document.getElementById('ownerDeleteModalTitle');
      const targetNameEl = document.getElementById('ownerDeleteTargetName');
      const targetMetaEl = document.getElementById('ownerDeleteTargetMeta');
      const warningEl = document.getElementById('ownerDeleteWarningText');
      const pwInput = document.getElementById('ownerDeletePasswordInput');
      const toggleBtn = document.getElementById('btnToggleOwnerDeletePass');
      const confirmBtn = document.getElementById('btnConfirmOwnerDelete');

      if (!modal || !pwInput) return;

      pwInput.value = '';
      pwInput.type = 'password';
      if (toggleBtn) {
        toggleBtn.innerHTML = window.rcIcon('eye', 'w-4 h-4');
        toggleBtn.setAttribute('aria-label', 'Show password');
      }
      clearOwnerDeletePasswordError();

      const safeName = context.tenantName || 'Selected Tenant';
      if (targetNameEl) targetNameEl.textContent = safeName;

      if (context.mode === 'permanent_delete') {
        if (titleEl) titleEl.textContent = 'Permanently Delete Tenant Account';
        if (targetMetaEl) targetMetaEl.textContent = `Archived • Tenant ID #${context.tenantId}`;
        if (warningEl) {
          warningEl.textContent = `WARNING: Permanently deleting "${safeName}" will erase their account, payment records, maintenance tickets, and notifications forever. This action is permanent and cannot be undone.`;
        }
        if (confirmBtn) confirmBtn.innerHTML = `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('trash-2', 'w-4 h-4')} Confirm Delete</span>`;
      } else {
        const rawUnit = context.unitNumber ? String(context.unitNumber).trim() : '';
        const unitLabel = rawUnit
          ? (/^unit\b/i.test(rawUnit) ? rawUnit : `Unit ${rawUnit}`)
          : 'Assigned Unit';
        if (titleEl) titleEl.textContent = context.alreadyMovedOut ? 'Verify Settlement & Archive Tenant' : 'Delete / Move Out Tenant Account';
        if (targetMetaEl) targetMetaEl.textContent = `${unitLabel} • Tenant ID #${context.tenantId}`;
        if (warningEl) {
          warningEl.textContent = context.alreadyMovedOut
            ? `Permanent Action Warning: Confirming will verify bill settlement and archive "${safeName}" out of active tenancy. Please enter your owner password to continue.`
            : `Permanent Action Warning: Removing or marking "${safeName}" as Moved Out permanently closes their active tenancy (and archives settled records). Enter your owner password to continue.`;
        }
        if (confirmBtn) confirmBtn.innerHTML = `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('trash-2', 'w-4 h-4')} Confirm Delete</span>`;
      }

      openModal('ownerDeleteConfirmModal');
      setTimeout(() => {
        if (pwInput) pwInput.focus();
      }, 120);
    }

    function closeOwnerDeleteConfirmModal(force = false) {
      if (isSubmittingOwnerDelete && !force) return;
      const modal = document.getElementById('ownerDeleteConfirmModal');
      const pwInput = document.getElementById('ownerDeletePasswordInput');
      const toggleBtn = document.getElementById('btnToggleOwnerDeletePass');

      if (pwInput) {
        pwInput.value = '';
        pwInput.type = 'password';
      }
      if (toggleBtn) {
        toggleBtn.innerHTML = window.rcIcon('eye', 'w-4 h-4');
        toggleBtn.setAttribute('aria-label', 'Show password');
      }
      clearOwnerDeletePasswordError();
      pendingOwnerDeleteContext = null;

      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!force && typeof closeModal === 'function') {
        closeModal('ownerDeleteConfirmModal');
      }
    }

    function handleOwnerDeleteBackdropClick(event) {
      if (event.target === document.getElementById('ownerDeleteConfirmModal')) {
        closeOwnerDeleteConfirmModal();
      }
    }

    async function executeVerifiedTenantDeletion() {
      if (isSubmittingOwnerDelete || !pendingOwnerDeleteContext) return;

      const pwInput = document.getElementById('ownerDeletePasswordInput');
      const errEl = document.getElementById('ownerDeleteErrorAlert');
      const confirmBtn = document.getElementById('btnConfirmOwnerDelete');
      const cancelBtn = document.getElementById('btnCancelOwnerDelete');

      const ownerPassword = pwInput ? pwInput.value : '';
      if (!ownerPassword) {
        if (errEl) {
          errEl.textContent = 'Please enter your current owner account password to confirm deletion.';
          errEl.style.display = 'block';
        }
        if (pwInput) pwInput.focus();
        return;
      }

      // Immediately clear plaintext input after reading into transient local variable
      if (pwInput) pwInput.value = '';
      clearOwnerDeletePasswordError();

      isSubmittingOwnerDelete = true;
      const origConfirmHtml = confirmBtn ? confirmBtn.innerHTML : `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('trash-2', 'w-4 h-4')} Confirm Delete</span>`;
      if (confirmBtn) {
        confirmBtn.disabled = true;
        confirmBtn.style.opacity = '0.75';
        confirmBtn.style.cursor = 'not-allowed';
        confirmBtn.innerHTML = '<span class="clay-spinner" style="width: 14px; height: 14px; border-width: 2px; vertical-align: middle; margin-right: 6px;"></span><span>Verifying...</span>';
      }
      if (cancelBtn) cancelBtn.disabled = true;

      let resultOutcome = { ok: false, message: 'Unable to complete deletion.' };
      const ctx = pendingOwnerDeleteContext;

      try {
        if (ctx.mode === 'permanent_delete') {
          resultOutcome = await performPermanentDeleteArchived(ctx.tenantId, ctx.tenantName, ownerPassword);
        } else {
          resultOutcome = await performTenantMoveOutDelete(ctx.tenantId, ctx.tenantName, ctx.unitNumber, ctx.unitId, ctx.alreadyMovedOut, ownerPassword);
        }
      } finally {
        isSubmittingOwnerDelete = false;
        if (confirmBtn) {
          confirmBtn.disabled = false;
          confirmBtn.style.opacity = '1';
          confirmBtn.style.cursor = 'pointer';
          confirmBtn.innerHTML = origConfirmHtml;
        }
        if (cancelBtn) cancelBtn.disabled = false;
      }

      if (resultOutcome && resultOutcome.ok) {
        closeOwnerDeleteConfirmModal(true);
      } else {
        if (errEl) {
          errEl.textContent = (resultOutcome && resultOutcome.message) ? resultOutcome.message : 'Incorrect password or deletion failed.';
          errEl.style.display = 'block';
        }
        if (pwInput) pwInput.focus();
      }
    }

    let isSubmittingMoveOut = false;
    let activeMoveOutContext = null;

    function deleteTenantAccount(tenantId, tenantName, unitNumber, unitId = null, alreadyMovedOut = false) {
      openMoveOutConfirmModal({
        tenantId: parseInt(tenantId, 10),
        tenantName: tenantName || 'Tenant',
        username: '',
        unitNumber: unitNumber || UNIT_LABELS[String(unitId)] || 'Assigned Unit',
        unitId: unitId,
        moveInDate: '',
        alreadyMovedOut: !!alreadyMovedOut
      });
    }

    function formatDisplayDate(dateStr) {
      if (!dateStr) return 'Not recorded';
      const parsed = new Date(dateStr + 'T00:00:00');
      if (isNaN(parsed.getTime())) return dateStr;
      return parsed.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function renderMoveOutSettlementAudit(settlement) {
      const unpaidEl = document.getElementById('moUnpaidCount');
      const pendingEl = document.getElementById('moPendingCount');
      const balanceEl = document.getElementById('moOutstandingBalance');
      const listWrap = document.getElementById('moUnsettledListWrap');
      const listEl = document.getElementById('moUnsettledList');
      const bannerEl = document.getElementById('moWarningBanner');
      const iconEl = document.getElementById('moWarningIcon');
      const textEl = document.getElementById('moWarningText');
      const confirmBtn = document.getElementById('btnConfirmMoveOut');

      const pendingCount = parseInt(settlement?.pending_count ?? 0, 10) || 0;
      const unpaidCount = parseInt(settlement?.unpaid_count ?? 0, 10) || 0;
      const balanceFormatted = settlement?.unpaid_balance_formatted || '₱0.00';
      const isSettled = !!(settlement && settlement.is_settled);
      const items = Array.isArray(settlement?.unsettled_items) ? settlement.unsettled_items : [];

      if (unpaidEl) {
        unpaidEl.textContent = String(unpaidCount);
        unpaidEl.style.color = unpaidCount > 0 ? '#be123c' : '#047857';
      }
      if (pendingEl) {
        pendingEl.textContent = String(pendingCount);
        pendingEl.style.color = pendingCount > 0 ? '#b45309' : '#047857';
      }
      if (balanceEl) {
        balanceEl.textContent = balanceFormatted;
        balanceEl.style.color = parseFloat(settlement?.unpaid_balance ?? 0) > 0.01 ? '#be123c' : '#047857';
      }

      if (listWrap && listEl) {
        if (items.length > 0) {
          listWrap.style.display = 'block';
          listEl.innerHTML = items.map(item => {
            const st = String(item.status || 'unpaid');
            const badgeStyle = st === 'pending'
              ? 'background: #fef3c7; color: #92400e;'
              : 'background: #fee2e2; color: #991b1b;';
            const cycleLabel = item.billing_cycle_formatted && item.billing_cycle_formatted !== '—'
              ? `${item.payment_type || 'Rent'} · ${item.billing_cycle_formatted}`
              : (item.payment_type || 'Billing Item');
            return `
              <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 9px 12px; border-bottom: 1px solid #f1f5f9;">
                <div>
                  <div style="font-weight: 700; color: #0f172a;">${escapeHtml(cycleLabel)}</div>
                  <div style="font-size: 11px; color: var(--text-muted);">Due: ${escapeHtml(item.due_date_formatted || '—')}</div>
                </div>
                <div style="text-align: right;">
                  <div style="font-weight: 800; color: #9f1239;">${escapeHtml(item.balance_formatted || item.amount_due_formatted || '₱0.00')}</div>
                  <span class="clay-badge" style="font-size: 10px; padding: 2px 7px; ${badgeStyle}">${escapeHtml(item.status_label || st)}</span>
                </div>
              </div>
            `;
          }).join('');
        } else {
          listWrap.style.display = 'none';
          listEl.innerHTML = '';
        }
      }

      if (bannerEl && iconEl && textEl) {
        if (isSettled) {
          bannerEl.style.background = '#ecfdf5';
          bannerEl.style.border = '1.5px solid #a7f3d0';
          bannerEl.style.color = '#065f46';
          iconEl.innerHTML = window.rcIcon('check-circle-2', 'w-4 h-4');
          textEl.textContent = 'All rental bills and payment receipts are settled and verified. Confirming will record the official move-out date and automatically transfer all tenant records to Archived Tenants.';
        } else {
          bannerEl.style.background = '#fff1f2';
          bannerEl.style.border = '1.5px solid #fecdd3';
          bannerEl.style.color = '#881337';
          iconEl.innerHTML = window.rcIcon('alert-triangle', 'w-4 h-4');
          textEl.textContent = `Cannot archive yet: ${settlement?.reason_text || 'Outstanding or pending payments remain'}. Owner confirmation cannot override unpaid balances or unverified receipts. Confirming will mark Moved Out only while keeping records active until settled.`;
        }
      }

      if (confirmBtn && !isSubmittingMoveOut) {
        confirmBtn.innerHTML = isSettled
          ? `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('check-circle-2', 'w-4 h-4')} Confirm Move-Out &amp; Archive</span>`
          : `<span style="display:inline-flex;align-items:center;gap:6px;">${window.rcIcon('log-out', 'w-4 h-4')} Confirm Move-Out Check</span>`;
      }
    }

    async function openMoveOutConfirmModal(context) {
      if (isDeletingTenant || isSubmittingMoveOut || isSubmittingOwnerDelete) return;

      const modal = document.getElementById('moveOutConfirmModal');
      if (!modal) return;

      const tenantId = parseInt(context.tenantId, 10);
      const rawUnit = context.unitNumber ? String(context.unitNumber).trim() : '';
      const unitLabel = rawUnit || UNIT_LABELS[String(context.unitId)] || 'Assigned Unit';

      activeMoveOutContext = {
        tenantId,
        tenantName: context.tenantName || 'Tenant',
        username: context.username || '',
        unitNumber: unitLabel,
        unitId: context.unitId ? parseInt(context.unitId, 10) : null,
        moveInDate: context.moveInDate || '',
        alreadyMovedOut: !!context.alreadyMovedOut
      };

      const titleEl = document.getElementById('moModalTitle');
      const nameEl = document.getElementById('moTenantName');
      const userEl = document.getElementById('moTenantUsername');
      const unitBadge = document.getElementById('moUnitBadge');
      const moveInEl = document.getElementById('moMoveInDate');
      const moveOutInput = document.getElementById('moMoveOutDate');
      const checkboxEl = document.getElementById('moSettlementConfirmCheckbox');
      const errEl = document.getElementById('moErrorAlert');
      const loadingEl = document.getElementById('moLoadingState');
      const auditContainer = document.getElementById('moSettlementContainer');
      const confirmBtn = document.getElementById('btnConfirmMoveOut');

      if (titleEl) {
        titleEl.textContent = activeMoveOutContext.alreadyMovedOut
          ? 'Verify Settlement & Archive Tenant'
          : 'Confirm Tenant Move-Out';
      }
      if (nameEl) nameEl.textContent = activeMoveOutContext.tenantName;
      if (userEl) {
        userEl.textContent = activeMoveOutContext.username ? `@${activeMoveOutContext.username}` : `ID #${tenantId}`;
      }
      if (unitBadge) unitBadge.textContent = unitLabel;
      if (moveInEl) moveInEl.textContent = formatDisplayDate(activeMoveOutContext.moveInDate);

      const todayStr = typeof getManilaTodayStr === 'function'
        ? getManilaTodayStr()
        : new Date().toISOString().slice(0, 10);
      if (moveOutInput) moveOutInput.value = todayStr;
      if (checkboxEl) checkboxEl.checked = false;
      if (errEl) {
        errEl.style.display = 'none';
        errEl.textContent = '';
      }
      if (loadingEl) loadingEl.style.display = 'flex';
      if (auditContainer) auditContainer.style.display = 'none';
      if (confirmBtn) {
        confirmBtn.disabled = true;
        confirmBtn.style.opacity = '0.7';
      }

      openModal('moveOutConfirmModal');

      try {
        const res = await fetch(`api/tenant_directory_api.php?action=check_settlement&tenant_id=${encodeURIComponent(tenantId)}`);
        const data = await res.json();

        if (!res.ok || data.status !== 'success') {
          throw new Error(data.message || 'Unable to verify payment settlement.');
        }

        if (activeMoveOutContext && activeMoveOutContext.tenantId === tenantId) {
          if (data.unit_id) activeMoveOutContext.unitId = parseInt(data.unit_id, 10);
          if (data.unit_number) {
            activeMoveOutContext.unitNumber = data.unit_number;
            if (unitBadge) unitBadge.textContent = data.unit_number;
          }
          if (data.username && userEl) userEl.textContent = `@${data.username}`;
          if (data.move_in_date_formatted && moveInEl) moveInEl.textContent = data.move_in_date_formatted;
          if (data.move_out_date && moveOutInput) moveOutInput.value = data.move_out_date;

          renderMoveOutSettlementAudit(data.settlement || {});
        }
      } catch (err) {
        if (errEl) {
          errEl.textContent = err.message || 'Network error checking payment settlement.';
          errEl.style.display = 'block';
        }
      } finally {
        if (loadingEl) loadingEl.style.display = 'none';
        if (auditContainer) auditContainer.style.display = 'block';
        if (confirmBtn) {
          confirmBtn.disabled = false;
          confirmBtn.style.opacity = '1';
        }
      }
    }

    function closeMoveOutConfirmModal(force = false) {
      if (isSubmittingMoveOut && !force) return;
      const modal = document.getElementById('moveOutConfirmModal');
      const errEl = document.getElementById('moErrorAlert');
      const checkboxEl = document.getElementById('moSettlementConfirmCheckbox');
      const pwInput = document.getElementById('moOwnerPasswordInput');
      const toggleBtn = document.getElementById('btnToggleMoOwnerPass');
      if (errEl) {
        errEl.style.display = 'none';
        errEl.textContent = '';
      }
      if (checkboxEl) checkboxEl.checked = false;
      if (pwInput) {
        pwInput.value = '';
        pwInput.type = 'password';
      }
      if (toggleBtn && window.rcIcon) {
        toggleBtn.innerHTML = window.rcIcon('eye', 'w-4 h-4');
      }
      activeMoveOutContext = null;
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!force && typeof closeModal === 'function') {
        closeModal('moveOutConfirmModal');
      }
    }

    function toggleMoPasswordVisibility() {
      const pwInput = document.getElementById('moOwnerPasswordInput');
      const toggleBtn = document.getElementById('btnToggleMoOwnerPass');
      if (!pwInput || !toggleBtn) return;
      if (pwInput.type === 'password') {
        pwInput.type = 'text';
        toggleBtn.innerHTML = window.rcIcon ? window.rcIcon('eye-off', '', 'style="width:18px;height:18px;pointer-events:none;"') : '👁';
        toggleBtn.setAttribute('aria-label', 'Hide password');
        toggleBtn.setAttribute('title', 'Hide Password');
      } else {
        pwInput.type = 'password';
        toggleBtn.innerHTML = window.rcIcon ? window.rcIcon('eye', '', 'style="width:18px;height:18px;pointer-events:none;"') : '👁';
        toggleBtn.setAttribute('aria-label', 'Show password');
        toggleBtn.setAttribute('title', 'Show Password');
      }
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }

    function handleMoveOutBackdropClick(event) {
      if (event.target === document.getElementById('moveOutConfirmModal')) {
        closeMoveOutConfirmModal();
      }
    }

    function markRowAsMovedOutPendingSettlement(tenantId) {
      const idNum = parseInt(tenantId, 10);
      if (Array.isArray(window.directoryUnitsData)) {
        window.directoryUnitsData.forEach(u => {
          (u.tenants || []).forEach(t => {
            if (parseInt(t.id, 10) === idNum) {
              t.rental_status = 'moved_out';
            }
          });
        });
        if (typeof renderDirectoryUnitsGrid === 'function') {
          renderDirectoryUnitsGrid(window.directoryUnitsData);
        }
      }

      const statusBadge = document.getElementById('tdRentalStatusBadge');
      const noticeBox = document.getElementById('tdMovedOutNotice');
      const delBtn = document.getElementById('tdBtnDelete');
      if (statusBadge) {
        statusBadge.className = 'clay-badge';
        statusBadge.style.background = '#fef3c7';
        statusBadge.style.color = '#92400e';
        statusBadge.textContent = 'Moved Out (Pending Settlement)';
      }
      if (noticeBox) noticeBox.style.display = 'block';
      if (delBtn) delBtn.innerHTML = `${window.rcIcon('shield-check', 'w-4 h-4')} Verify Settlement &amp; Archive`;
    }

    function syncDashboardAfterTenantArchived(result) {
      const tenantId = parseInt(result.tenant_id || 0, 10);
      const resolvedUnitId = parseInt(result.unit_id || activeMoveOutContext?.unitId || 0, 10);

      // 1. Remove archived tenant from unit card state & release unit occupancy
      if (Array.isArray(window.directoryUnitsData)) {
        window.directoryUnitsData.forEach(u => {
          const prevLen = (u.tenants || []).length;
          u.tenants = (u.tenants || []).filter(t => parseInt(t.id, 10) !== tenantId);
          if (prevLen > 0 && u.tenants.length === 0) {
            u.is_occupied = false;
            u.is_paid_up = null;
            u.card_state = 'available';
          }
        });
        if (typeof renderDirectoryUnitsGrid === 'function') {
          renderDirectoryUnitsGrid(window.directoryUnitsData);
        }
      }
      if (resolvedUnitId) {
        updateUnitTenantCount(resolvedUnitId);
      }

      // 2. Remove archived tenant rows from active Payment Verification table
      document.querySelectorAll(`#paymentRecordsTableBody .payment-record-row[data-tenant-id="${tenantId}"]`).forEach(pRow => {
        pRow.remove();
      });

      // 3. Synchronize client-side search & payment caches
      if (Array.isArray(OWNER_SEARCH_TENANTS)) {
        OWNER_SEARCH_TENANTS = OWNER_SEARCH_TENANTS.filter(t => parseInt(t.id, 10) !== tenantId);
      }
      if (Array.isArray(OWNER_SEARCH_PAYMENTS)) {
        OWNER_SEARCH_PAYMENTS = OWNER_SEARCH_PAYMENTS.filter(p => parseInt(p.tenant_id, 10) !== tenantId);
      }
      if (Array.isArray(allPaymentsData)) {
        allPaymentsData = allPaymentsData.filter(p => parseInt(p.tenant_id, 10) !== tenantId);
      }

      // 4. Immediately update Overview cards & directory badges
      const activeResEl = document.getElementById('tenantSummaryText');
      if (activeResEl && Array.isArray(OWNER_SEARCH_TENANTS)) {
        activeResEl.textContent = String(OWNER_SEARCH_TENANTS.length);
      }

      const unitsValEl = document.getElementById('overviewUnitsValue');
      if (unitsValEl) {
        const totalUnits = Object.keys(UNIT_LABELS).length || 3;
        const remainingOccupied = resolvedUnitId
          ? occupiedUnitIds.filter(id => id !== resolvedUnitId).length
          : occupiedUnitIds.length;
        const availableUnits = Math.max(0, totalUnits - remainingOccupied);
        unitsValEl.textContent = `${availableUnits} of ${totalUnits}`;
      }

      const archOvEl = document.getElementById('overviewArchivedTenants');
      if (archOvEl) {
        const curArch = parseInt(archOvEl.textContent || '0', 10) || 0;
        archOvEl.textContent = String(curArch + 1);
      }
      const archDirEl = document.getElementById('directoryArchivedCountBadge');
      if (archDirEl) {
        const curDir = parseInt(archDirEl.textContent || '0', 10) || 0;
        archDirEl.textContent = String(curDir + 1);
      }

      // 5. Refresh Archived Tenants folder from database & analytics
      cachedArchivedTenants = [];
      ownerSearchArchivedLoaded = false;
      loadArchivedTenants();
      if (typeof loadDashboardAnalytics === 'function') {
        loadDashboardAnalytics();
      }
    }

    async function submitMoveOutConfirmation() {
      if (isSubmittingMoveOut || !activeMoveOutContext) return;

      const checkboxEl = document.getElementById('moSettlementConfirmCheckbox');
      const moveOutInput = document.getElementById('moMoveOutDate');
      const errEl = document.getElementById('moErrorAlert');
      const confirmBtn = document.getElementById('btnConfirmMoveOut');
      const cancelBtn = document.getElementById('btnCancelMoveOut');

      if (errEl) {
        errEl.style.display = 'none';
        errEl.textContent = '';
      }

      if (!checkboxEl || !checkboxEl.checked) {
        if (errEl) {
          errEl.textContent = 'Please confirm that the tenant is moving out on the selected date before proceeding.';
          errEl.style.display = 'block';
        }
        return;
      }

      const moveOutDate = moveOutInput ? moveOutInput.value : '';
      if (!moveOutDate) {
        if (errEl) {
          errEl.textContent = 'Please select the official move-out date.';
          errEl.style.display = 'block';
        }
        if (moveOutInput) moveOutInput.focus();
        return;
      }

      const pwInput = document.getElementById('moOwnerPasswordInput');
      const ownerPassword = pwInput ? pwInput.value.trim() : '';
      if (!ownerPassword) {
        if (errEl) {
          errEl.textContent = 'Please enter your Landlord password to authorize this move-out.';
          errEl.style.display = 'block';
        }
        if (pwInput) pwInput.focus();
        return;
      }

      isSubmittingMoveOut = true;
      const origConfirmHtml = confirmBtn ? confirmBtn.innerHTML : '<span>Confirm</span>';
      if (confirmBtn) {
        confirmBtn.disabled = true;
        confirmBtn.style.opacity = '0.75';
        confirmBtn.style.cursor = 'not-allowed';
        confirmBtn.innerHTML = '<span class="clay-spinner" style="width: 14px; height: 14px; border-width: 2px; vertical-align: middle; margin-right: 6px;"></span><span>Processing...</span>';
      }
      if (cancelBtn) cancelBtn.disabled = true;

      try {
        const res = await fetch('api/tenant_directory_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'mark_moved_out',
            tenant_id: activeMoveOutContext.tenantId,
            confirm_settlement: true,
            move_out_date: moveOutDate,
            owner_password: ownerPassword
          })
        });
        const result = await res.json();

        if (res.ok && result.status === 'success' && result.archived) {
          showToast(result.message || 'Tenant moved out and automatically archived.');
          closeMoveOutConfirmModal(true);
          closeTenantDetailsModal();
          syncDashboardAfterTenantArchived(result);
        } else if (res.ok && result.status === 'success' && !result.archived) {
          // Decoupled Move-Out with unpaid balance: unit is immediately available, tenant appears under Moved-Out Unsettled Balances
          showToast(result.message || 'Tenant marked as moved out. Unit is now available; account remains under Unsettled Balances until fully paid.', 'info');
          closeMoveOutConfirmModal(true);
          closeTenantDetailsModal();
          markRowAsMovedOutPendingSettlement(activeMoveOutContext.tenantId);
          if (typeof loadDashboardAnalytics === 'function') loadDashboardAnalytics();
          if (typeof fetchActiveDirectoryUnits === 'function') fetchActiveDirectoryUnits();
          if (typeof loadArchivedTenants === 'function') loadArchivedTenants();
        } else if (res.ok && result.status === 'pending_settlement' && !result.archived) {
          if (result.settlement) {
            renderMoveOutSettlementAudit(result.settlement);
          }
          if (errEl) {
            errEl.textContent = result.message || 'Cannot archive tenant while unpaid bills or pending verifications remain.';
            errEl.style.display = 'block';
          }
          markRowAsMovedOutPendingSettlement(activeMoveOutContext.tenantId);
          showToast(result.message || 'Outstanding or pending payments must be settled before archiving.', 'warning');
        } else if (res.status === 409) {
          showToast(result.message || 'This tenant account has already been archived.', 'warning');
          closeMoveOutConfirmModal(true);
          closeTenantDetailsModal();
          syncDashboardAfterTenantArchived({ tenant_id: activeMoveOutContext.tenantId, unit_id: activeMoveOutContext.unitId });
        } else {
          const errMsg = result.message || 'Failed to process move-out.';
          if (errEl) {
            errEl.textContent = errMsg;
            errEl.style.display = 'block';
          }
          if (result && result.settlement) {
            renderMoveOutSettlementAudit(result.settlement);
          }
          showToast(errMsg, 'error');
        }
      } catch (e) {
        const netMsg = 'Network error while confirming move-out. Please try again.';
        if (errEl) {
          errEl.textContent = netMsg;
          errEl.style.display = 'block';
        }
        showToast(netMsg, 'error');
      } finally {
        if (pwInput) pwInput.value = '';
        isSubmittingMoveOut = false;
        if (confirmBtn) {
          confirmBtn.disabled = false;
          confirmBtn.style.opacity = '1';
          confirmBtn.style.cursor = 'pointer';
          confirmBtn.innerHTML = origConfirmHtml;
        }
        if (cancelBtn) cancelBtn.disabled = false;
      }
    }

    async function performTenantMoveOutDelete(tenantId, tenantName, unitNumber, unitId = null, alreadyMovedOut = false, ownerPassword = '') {
      if (isDeletingTenant) return { ok: false, message: 'Deletion is already in progress.' };
      isDeletingTenant = true;
      let outcome = { ok: true, message: '' };

      try {
        const res = await fetch('api/tenant_directory_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'mark_moved_out',
            tenant_id: parseInt(tenantId, 10),
            owner_password: ownerPassword
          })
        });
        const result = await res.json();

        if (res.ok && result.status === 'success' && result.archived) {
          showToast(result.message || 'Tenant account officially archived successfully.');
          closeTenantDetailsModal();
          syncDashboardAfterTenantArchived({ ...result, unit_id: result.unit_id || unitId });
        } else if (result.status === 'pending_settlement') {
          showToast(result.message, 'warning');
          markRowAsMovedOutPendingSettlement(tenantId);
          outcome = { ok: false, message: result.message };
        } else {
          outcome = { ok: false, message: result.message || 'Error processing move-out.' };
          showToast(outcome.message, 'error');
        }
      } catch (e) {
        outcome = { ok: false, message: 'Network error while processing move-out. Please try again.' };
        showToast(outcome.message, 'error');
      } finally {
        isDeletingTenant = false;
      }

      return outcome;
    }

    // Restore active section, unit folder, or profile tab on page load
    document.addEventListener('DOMContentLoaded', () => {
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
      if (typeof window.initSharedSidebar === 'function') {
        window.initSharedSidebar();
      }

      // Universal Modal Backdrop Click-to-Close for Landlord Modals
      try {
        ['paymentDetailsModal', 'configureRentModal', 'addTenantModal', 'tenantCredentialsModal', 'ticketDetailsModal', 'reportDetailsModal', 'tenantDetailsModal', 'archivedTenantModal', 'archivedTenantDetailsModal', 'ownerDeleteConfirmModal', 'moveOutConfirmModal', 'announcementModal', 'viewIdImageModal', 'viewReceiptImageModal'].forEach(mId => {
          const m = document.getElementById(mId);
          if (m) {
            m.addEventListener('click', (e) => {
              if (e.target === m) closeModal(mId);
            });
          }
        });
      } catch (e) {
        console.warn('Landlord modal backdrop listener notice:', e);
      }

      const profileTrigger = document.getElementById('headerProfileTrigger');
      if (profileTrigger) {
        profileTrigger.addEventListener('keydown', (e) => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            toggleSettingsMenu(e);
          }
        });
      }

      if (typeof initGlobalOwnerSearch === 'function') {
        initGlobalOwnerSearch();
      }

      initMoveInDatePicker();

      const moveInInput = document.getElementById('newMoveInDate');
      if (moveInInput) {
        moveInInput.addEventListener('change', function() {
          const todayStr = getManilaTodayStr();
          if (this.value && this.value < todayStr) {
            showToast("Invalid moving-in date. Please select today or a future date.", "error");
            this.value = todayStr;
          }
        });
      }
      const urlParams = new URLSearchParams(window.location.search);
      const targetSection = urlParams.get('section');
      const targetUnitId = urlParams.get('unit_id');
      const targetTab = urlParams.get('tab') || 'accountInfo';

      // Initialize Settings button visibility based on whether Profile section is active
      updateProfileSettingsVisibility(targetSection === 'sectionProfile');

      if (typeof renderReportsFolderViews === 'function') {
        renderReportsFolderViews();
      }
      if (typeof seedArchivedTenantsFromDom === 'function') {
        seedArchivedTenantsFromDom();
      }
      if (typeof applyArchivedFilters === 'function') {
        applyArchivedFilters(false);
      }
      if (typeof applyPendingPaymentFilters === 'function') {
        applyPendingPaymentFilters(true);
      }
      if (typeof applyPaymentFilters === 'function') {
        applyPaymentFilters(true);
      }

      if (targetSection === 'sectionArchivedTenants') {
        const navBtn = document.getElementById('navTenantDirectory');
        if (navBtn) switchSection('sectionDirectory', navBtn, false);
        switchDirectoryTab('archived');
      } else if (targetSection === 'sectionDirectory') {
        const navBtn = document.getElementById('navTenantDirectory');
        if (navBtn) switchSection('sectionDirectory', navBtn, false);
        if (targetUnitId) {
          openUnitFolder(targetUnitId);
        }
      } else if (targetSection === 'sectionTickets') {
        const navBtn = document.getElementById('navMaintenanceTickets');
        if (navBtn) switchSection('sectionTickets', navBtn, false);
        const targetTicketId = urlParams.get('ticket_id');
        if (targetTicketId) {
          window.openTicketDetailsById(targetTicketId);
        }
      } else if (targetSection === 'sectionReports') {
        const navBtn = document.getElementById('navTenantReports');
        if (navBtn) switchSection('sectionReports', navBtn, false);
        const targetReportId = urlParams.get('report_id');
        if (targetReportId && typeof window.openReportDetailsById === 'function') {
          window.openReportDetailsById(targetReportId);
        }
      } else if (targetSection === 'sectionPayments') {
        const navBtn = document.getElementById('navPaymentVerification');
        if (navBtn) switchSection('sectionPayments', navBtn, false);
      } else if (targetSection === 'sectionProfile') {
        openProfileView(targetTab, false);
      } else if (targetSection === 'sectionAnalytics') {
        const navBtn = document.getElementById('navLandlordDashboard');
        if (navBtn) switchSection('sectionAnalytics', navBtn, false);
      }
    });

    // =========================================================================
    // UTILITY: SAFE HTML ESCAPER
    // =========================================================================
    function escapeHtml(str) {
      if (str === null || str === undefined) return '';
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    // =========================================================================
    // TENANT DIRECTORY TABS: ACTIVE TENANTS VS ARCHIVED TENANTS
    // =========================================================================
    function switchDirectoryTab(tab) {
      const activeBtn = document.getElementById('btnTabActiveDirectory');
      const archivedBtn = document.getElementById('btnTabArchivedDirectory');
      const activeView = document.getElementById('directoryActiveView');
      const archivedView = document.getElementById('directoryArchivedView');

      if (tab === 'archived') {
        if (activeBtn) {
          activeBtn.classList.remove('active');
          activeBtn.setAttribute('aria-selected', 'false');
        }
        if (archivedBtn) {
          archivedBtn.classList.add('active');
          archivedBtn.setAttribute('aria-selected', 'true');
        }
        if (activeView) activeView.style.display = 'none';
        if (archivedView) archivedView.style.display = 'block';
        loadArchivedTenants();
      } else {
        if (archivedBtn) {
          archivedBtn.classList.remove('active');
          archivedBtn.setAttribute('aria-selected', 'false');
        }
        if (activeBtn) {
          activeBtn.classList.add('active');
          activeBtn.setAttribute('aria-selected', 'true');
        }
        if (archivedView) archivedView.style.display = 'none';
        if (activeView) activeView.style.display = 'block';
        if (typeof fetchActiveDirectoryUnits === 'function') {
          fetchActiveDirectoryUnits();
        }
      }
    }

    let cachedArchivedTenants = [];
    let cachedUnsettledMovedOut = <?= json_encode($unsettledMovedOutList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let isArchivedTenantsLoading = false;

    function normalizeArchivedUnitLabel(rawUnit) {
      const val = String(rawUnit || '').trim();
      if (!val || val.toLowerCase() === 'unit n/a') return 'Unit N/A';
      if (/^\d+$/.test(val)) return `Unit ${val}`;
      return val;
    }

    function parseArchivedSortTimestamp(rawDate) {
      if (!rawDate) return 0;
      const str = String(rawDate).trim();
      if (!str) return 0;
      const isoLike = str.includes('T') ? str : str.replace(' ', 'T');
      const parsed = Date.parse(isoLike);
      if (!Number.isNaN(parsed)) return parsed;
      const fallback = Date.parse(str);
      return Number.isNaN(fallback) ? 0 : fallback;
    }

    function seedArchivedTenantsFromDom() {
      if (cachedArchivedTenants.length > 0) return cachedArchivedTenants;
      const rows = Array.from(document.querySelectorAll('#archivedTenantsTableBody tr.archived-tenant-row'));
      if (rows.length === 0) return cachedArchivedTenants;
      cachedArchivedTenants = rows.map(tr => {
        const rawMoveOut = (tr.dataset.moveOutRaw || '').trim();
        const unitLabel = normalizeArchivedUnitLabel(tr.dataset.unit || '');
        return {
          id: parseInt(tr.dataset.id || '0', 10) || 0,
          name: tr.dataset.name || '',
          archived_unit_number: unitLabel,
          email: tr.dataset.email || '',
          phone: tr.dataset.contact || '',
          formatted_move_in: tr.dataset.moveIn || '—',
          formatted_move_out: tr.dataset.moveOut || 'Not set',
          move_out_date: rawMoveOut ? rawMoveOut.substring(0, 10) : '',
          deleted_at: rawMoveOut,
          profile_picture: tr.dataset.avatar || ''
        };
      });
      populateArchivedFilterDropdowns(cachedArchivedTenants);
      return cachedArchivedTenants;
    }

    async function loadArchivedTenants(preserveCurrentFilters = true) {
      if (isArchivedTenantsLoading) return;
      isArchivedTenantsLoading = true;

      const tbody = document.getElementById('archivedTenantsTableBody');
      const countBadge = document.getElementById('archivedTenantCountBadge');
      const dirBadge = document.getElementById('directoryArchivedCountBadge');

      if (tbody && cachedArchivedTenants.length === 0) {
        tbody.innerHTML = `
          <tr>
            <td colspan="6" style="text-align: center; padding: 36px 14px; color: var(--text-muted); font-size: 13.5px;">
              <span class="clay-spinner" style="width: 18px; height: 18px; border-width: 2px; vertical-align: middle; margin-right: 8px;"></span>
              Loading archived tenant accounts...
            </td>
          </tr>
        `;
      }

      try {
        const url = 'api/tenant_directory_api.php?action=list_archived';
        const res = await fetch(url);
        const data = await res.json();

        if (res.ok && data.status === 'success') {
          cachedUnsettledMovedOut = (data.unsettled_moved_out || []).map(t => ({
            ...t,
            archived_unit_number: normalizeArchivedUnitLabel(t.archived_unit_number || '')
          }));
          cachedArchivedTenants = (data.archived_tenants || []).map(t => ({
            ...t,
            archived_unit_number: normalizeArchivedUnitLabel(t.archived_unit_number || '')
          }));
          const count = cachedArchivedTenants.length;
          const unsettledCount = cachedUnsettledMovedOut.length;
          const totalDirBadge = count + unsettledCount;

          const unsettledBadge = document.getElementById('unsettledMovedOutCountBadge');
          if (unsettledBadge) unsettledBadge.textContent = `${unsettledCount} Unsettled Moved-Out`;
          if (countBadge) countBadge.textContent = `${count} Settled Archived`;
          if (dirBadge) dirBadge.textContent = totalDirBadge;
          const ovArch = document.getElementById('overviewArchivedTenants');
          if (ovArch) ovArch.textContent = String(count);

          populateArchivedFilterDropdowns([...cachedUnsettledMovedOut, ...cachedArchivedTenants]);
          applyArchivedFilters(!preserveCurrentFilters);
        } else {
          if (tbody) {
            tbody.innerHTML = `
              <tr>
                <td colspan="6" style="text-align: center; padding: 32px 14px; color: #ef4444; font-size: 13.5px;">
                  Failed to load archived records: ${escapeHtml(data.message || 'Server error')}
                </td>
              </tr>
            `;
          }
        }
      } catch (err) {
        console.error('Error loading archived tenants:', err);
        if (tbody && cachedArchivedTenants.length === 0) {
          tbody.innerHTML = `
            <tr>
              <td colspan="6" style="text-align: center; padding: 32px 14px; color: #ef4444; font-size: 13.5px;">
                Network error while loading archived records. Please refresh.
              </td>
            </tr>
          `;
        }
      } finally {
        isArchivedTenantsLoading = false;
      }
    }

    function refreshArchivedTenants() {
      loadArchivedTenants(true);
    }

    function resetArchivedFilters() {
      const sEl = document.getElementById('archivedTenantSearchInput');
      const uEl = document.getElementById('archivedUnitFilter');
      const mEl = document.getElementById('archivedMoveOutFilter');
      const soEl = document.getElementById('archivedSortOrder');
      if (sEl) sEl.value = '';
      if (uEl) uEl.value = '';
      if (mEl) mEl.value = '';
      if (soEl) soEl.value = 'newest';
      applyArchivedFilters(true);
    }

    function filterAndSortArchivedList(records, criteria) {
      const { localQuery, globalQuery, unitFilter, moveOutFilter, sortOrder } = criteria;
      const filtered = (records || []).filter(t => {
        const tUnit = normalizeArchivedUnitLabel(t.archived_unit_number || '');
        const haystack = [
          t.name, t.email, t.phone, tUnit,
          t.formatted_move_in, t.formatted_move_out, t.formatted_deleted_at,
          t.due_overdue_display, t.unsettled_status_label
        ].filter(Boolean).join(' ').toLowerCase();

        if (localQuery && typeof matchesSearchTokens === 'function' && !matchesSearchTokens(haystack, localQuery)) {
          return false;
        }
        if (globalQuery && typeof matchesSearchTokens === 'function' && !matchesSearchTokens(haystack, globalQuery)) {
          return false;
        }
        if (unitFilter && tUnit.toLowerCase() !== unitFilter.toLowerCase()) {
          return false;
        }
        if (moveOutFilter) {
          const rawDate = String(t.move_out_date || t.deleted_at || '').trim();
          if (!rawDate || rawDate.substring(0, 7) !== moveOutFilter) {
            return false;
          }
        }
        return true;
      });

      filtered.sort((a, b) => {
        if (sortOrder === 'name_asc') {
          return String(a.name || '').localeCompare(String(b.name || ''));
        }
        if (sortOrder === 'name_desc') {
          return String(b.name || '').localeCompare(String(a.name || ''));
        }
        if (sortOrder === 'unit_asc') {
          const uA = String(a.archived_unit_number || '');
          const uB = String(b.archived_unit_number || '');
          const nA = parseInt(uA.replace(/\D/g, ''), 10) || 0;
          const nB = parseInt(uB.replace(/\D/g, ''), 10) || 0;
          return (nA - nB) || uA.localeCompare(uB);
        }
        const dA = parseArchivedSortTimestamp(a.move_out_date || a.deleted_at || '');
        const dB = parseArchivedSortTimestamp(b.move_out_date || b.deleted_at || '');
        if (dA !== dB) {
          return sortOrder === 'oldest' ? (dA - dB) : (dB - dA);
        }
        const idA = parseInt(a.id || '0', 10) || 0;
        const idB = parseInt(b.id || '0', 10) || 0;
        return sortOrder === 'oldest' ? (idA - idB) : (idB - idA);
      });

      return filtered;
    }

    /**
     * Combined search + unit filter + move-out month filter + sort + pagination for both Unsettled Moved-Out and Settled Archived tenants.
     */
    function applyArchivedFilters(resetPage = true) {
      seedArchivedTenantsFromDom();
      if (resetPage && typeof ownerPaginationState !== 'undefined') {
        ownerPaginationState.archivedTenants = 1;
      }

      const criteria = {
        localQuery: (document.getElementById('archivedTenantSearchInput')?.value || '').trim().toLowerCase(),
        globalQuery: (typeof getActiveUniversalSearchQuery === 'function') ? getActiveUniversalSearchQuery() : '',
        unitFilter: (document.getElementById('archivedUnitFilter')?.value || '').trim(),
        moveOutFilter: (document.getElementById('archivedMoveOutFilter')?.value || '').trim(),
        sortOrder: (document.getElementById('archivedSortOrder')?.value || 'newest')
      };

      const unsettledAll = cachedUnsettledMovedOut || [];
      const settledAll = cachedArchivedTenants || [];
      const filteredUnsettled = filterAndSortArchivedList(unsettledAll, criteria);
      const filteredSettled = filterAndSortArchivedList(settledAll, criteria);

      const hasActiveCriteria = Boolean(criteria.localQuery || criteria.globalQuery || criteria.unitFilter || criteria.moveOutFilter);
      const unsettledBadge = document.getElementById('unsettledMovedOutCountBadge');
      if (unsettledBadge) {
        unsettledBadge.textContent = hasActiveCriteria
          ? `${filteredUnsettled.length} of ${unsettledAll.length} Unsettled`
          : `${unsettledAll.length} Unsettled Moved-Out`;
      }
      const countBadge = document.getElementById('archivedTenantCountBadge');
      if (countBadge) {
        const total = settledAll.length;
        countBadge.textContent = hasActiveCriteria
          ? `${filteredSettled.length} of ${total} Settled`
          : `${total} Settled Archived`;
      }

      renderUnsettledMovedOutTable(filteredUnsettled, hasActiveCriteria);
      renderArchivedTenantsTable(filteredSettled, hasActiveCriteria);
    }

    function renderUnsettledMovedOutTable(list, isFiltered = false) {
      const tbody = document.getElementById('unsettledMovedOutTableBody');
      if (!tbody) return;

      const items = Array.isArray(list) ? list : [];
      if (items.length === 0) {
        const msg = isFiltered
          ? 'No unsettled moved-out tenants match your filter.'
          : 'No moved-out tenants with unsettled balances.';
        tbody.innerHTML = `
          <tr>
            <td colspan="4" style="text-align: center; padding: 26px 14px; color: #6b563c; font-size: 13px;">
              <strong>${escapeHtml(msg)}</strong>
            </td>
          </tr>
        `;
        return;
      }

      tbody.innerHTML = items.map(t => {
        const tenantUnit = normalizeArchivedUnitLabel(t.archived_unit_number || 'Unit N/A');
        const moveOutFormatted = t.formatted_move_out || 'Not set';
        const dueDisplay = t.due_overdue_display || '0 days';
        const daysOv = parseInt(t.days_overdue || 0, 10) || 0;
        const statusLabel = t.unsettled_status_label || 'Not Paid Yet';
        const isWaiting = t.unsettled_status_type === 'waiting_approval';
        const pillStyle = isWaiting
          ? 'background: #FEF3C7; color: #92400E; border: 1px solid rgba(217, 119, 6, 0.45);'
          : 'background: #FEE2E2; color: #991B1B; border: 1px solid rgba(220, 38, 38, 0.4);';

        return `
          <tr class="cursor-pointer hover:bg-[#FEF3C7]/45 transition-colors archived-tenant-row"
              onclick="openArchivedModal(${t.id})"
              title="Click to inspect unsettled bills, payments, and tenant details"
              style="border-bottom: 1px solid rgba(181, 143, 83, 0.25);">
            <td style="padding: 13px 16px; font-weight: 700; color: #0f172a;">
              <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                ${renderJsTenantAvatarHtml(t, t.name || 'Tenant', 34)}
                <div style="min-width: 0;">
                  <div class="truncate" title="${escapeHtml(t.name || '')}">${escapeHtml(t.name || '')}</div>
                  <span class="clay-badge" style="margin-top: 2px; background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 10.5px; padding: 1px 7px;">${escapeHtml(tenantUnit)}</span>
                </div>
              </div>
            </td>
            <td style="padding: 13px 14px; color: #7c2d12; font-weight: 700; font-size: 13px;">${escapeHtml(moveOutFormatted)}</td>
            <td style="padding: 13px 14px; font-size: 12.5px; font-weight: 700; color: ${daysOv > 0 ? '#b91c1c' : '#475569'};">${escapeHtml(dueDisplay)}</td>
            <td style="padding: 13px 14px;">
              <span class="clay-badge" style="${pillStyle} font-weight: 800; font-size: 11.5px; padding: 4px 10px; border-radius: 9999px; display: inline-block;">
                ${escapeHtml(statusLabel)}
              </span>
            </td>
          </tr>
        `;
      }).join('');
    }

    /**
     * Populate the Unit and Move-Out Date filter dropdowns from cached data.
     */
    function populateArchivedFilterDropdowns(tenants) {
      const unitSelect = document.getElementById('archivedUnitFilter');
      const moveOutSelect = document.getElementById('archivedMoveOutFilter');
      if (!unitSelect || !moveOutSelect) return;

      const prevUnit = unitSelect.value;
      const prevMoveOut = moveOutSelect.value;

      const unitSet = new Set();
      (tenants || []).forEach(t => {
        const u = normalizeArchivedUnitLabel(t.archived_unit_number || '');
        if (u && u !== 'Unit N/A') unitSet.add(u);
      });
      const sortedUnits = Array.from(unitSet).sort((a, b) => {
        const nA = parseInt(a.replace(/\D/g, ''), 10) || 0;
        const nB = parseInt(b.replace(/\D/g, ''), 10) || 0;
        return nA - nB || a.localeCompare(b);
      });
      unitSelect.innerHTML = '<option value="">All Units</option>' +
        sortedUnits.map(u => `<option value="${escapeHtml(u)}"${u === prevUnit ? ' selected' : ''}>${escapeHtml(u)}</option>`).join('');

      const monthSet = new Map();
      const monthNames = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
      (tenants || []).forEach(t => {
        const raw = String(t.move_out_date || t.deleted_at || '').trim();
        if (!raw) return;
        const ym = raw.substring(0, 7);
        if (/^\d{4}-\d{2}$/.test(ym) && !monthSet.has(ym)) {
          const [yyyy, mm] = ym.split('-');
          const monthIdx = parseInt(mm, 10) - 1;
          const label = (monthNames[monthIdx] || mm) + ' ' + yyyy;
          monthSet.set(ym, label);
        }
      });
      const sortedMonths = Array.from(monthSet.entries()).sort((a, b) => b[0].localeCompare(a[0]));
      moveOutSelect.innerHTML = '<option value="">All Move-Out Dates</option>' +
        sortedMonths.map(([val, label]) => `<option value="${escapeHtml(val)}"${val === prevMoveOut ? ' selected' : ''}>${escapeHtml(label)}</option>`).join('');
    }

    function exportArchivedTenantsToCSV() {
      const records = cachedArchivedTenants || [];
      if (records.length === 0) {
        showToast('No archived tenant records available to export.', 'warning');
        return;
      }
      const headers = ['Tenant Name', 'Unit Number', 'Email Address', 'Contact Number', 'Date of Moving In', 'Move-Out Date'];
      const rows = records.map(t => [
        t.name || '',
        t.archived_unit_number || '',
        t.email || '',
        t.phone || '',
        t.formatted_move_in || '',
        t.formatted_move_out || (t.formatted_deleted_at || '')
      ]);

      const csvContent = 'data:text/csv;charset=utf-8,\uFEFF'
        + headers.map(h => `"${h.replace(/"/g, '""')}"`).join(',') + '\n'
        + rows.map(r => r.map(c => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n');

      const encodedUri = encodeURI(csvContent);
      const link = document.createElement('a');
      link.setAttribute('href', encodedUri);
      link.setAttribute('download', `tararent_archived_tenants_${new Date().toISOString().slice(0, 10)}.csv`);
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      showToast('Archived tenants successfully exported to CSV.', 'success');
    }

    function renderArchivedTenantsTable(tenants, isFiltered = false) {
      const tbody = document.getElementById('archivedTenantsTableBody');
      const pagContainer = document.getElementById('archivedTenantsPagination');
      if (!tbody) return;

      const list = Array.isArray(tenants) ? tenants : [];
      if (list.length === 0) {
        const emptyMsg = isFiltered
          ? 'No archived tenants match your selected filter.'
          : 'No archived tenant accounts found.';
        const emptySubMsg = isFiltered
          ? 'Try adjusting your search or filter criteria.'
          : 'Moved-out and settled tenant records will appear here with full historical logs.';
        tbody.innerHTML = `
          <tr>
            <td colspan="6" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 13.5px;">
              <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;">${window.rcIcon ? window.rcIcon('folder-open', 'w-7 h-7') : ''}</div>
              <strong>${emptyMsg}</strong>
              <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">${emptySubMsg}</div>
            </td>
          </tr>
        `;
        if (pagContainer) {
          pagContainer.style.display = 'none';
          pagContainer.innerHTML = '';
        }
        return;
      }

      const pageSize = (typeof getResponsivePageSize === 'function') ? getResponsivePageSize() : 8;
      const curPage = (typeof ownerPaginationState !== 'undefined' && ownerPaginationState.archivedTenants) ? ownerPaginationState.archivedTenants : 1;
      const pagInfo = (typeof renderRcPaginationControls === 'function')
        ? renderRcPaginationControls(pagContainer, list.length, curPage, pageSize, (nextPage) => {
            if (typeof ownerPaginationState !== 'undefined') {
              ownerPaginationState.archivedTenants = nextPage;
            }
            renderArchivedTenantsTable(list, isFiltered);
          })
        : { page: 1, startIdx: 0, endIdx: list.length };

      if (typeof ownerPaginationState !== 'undefined') {
        ownerPaginationState.archivedTenants = pagInfo.page;
      }
      const pagedTenants = list.slice(pagInfo.startIdx, pagInfo.endIdx);

      let html = '';
      pagedTenants.forEach(t => {
        const avatarHtml = renderJsTenantAvatarHtml(t, t.name || 'Tenant', 34);

        const tenantUnit = t.archived_unit_number || 'Unit N/A';
        const moveInFormatted = t.formatted_move_in || '—';
        const moveOutFormatted = t.formatted_move_out || (t.formatted_deleted_at || 'Not set');

        html += `
          <tr id="archived-row-${t.id}"
              class="cursor-pointer hover:bg-[#E8D8B0]/50 transition-colors archived-tenant-row"
              onclick="openArchivedModal(${t.id})"
              data-id="${t.id}"
              data-name="${escapeHtml(t.name || '')}"
              data-unit="${escapeHtml(tenantUnit)}"
              data-email="${escapeHtml(t.email || '—')}"
              data-contact="${escapeHtml(t.phone || '—')}"
              data-move-in="${escapeHtml(moveInFormatted)}"
              data-move-out="${escapeHtml(moveOutFormatted)}"
              data-move-out-raw="${escapeHtml(t.move_out_date || t.deleted_at || '')}"
              data-avatar="${escapeHtml(t.profile_picture || '')}"
              title="Click to view full archived tenant details"
              style="border-bottom: 1px solid rgba(166, 180, 204, 0.25);">
            <td style="padding: 14px 16px; font-weight: 700; color: #0f172a;">
              <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                ${avatarHtml}
                <span class="truncate" title="${escapeHtml(t.name)}">${escapeHtml(t.name)}</span>
              </div>
            </td>
            <td style="padding: 14px 14px;">
              <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11.5px; padding: 3px 9px;">
                ${escapeHtml(tenantUnit)}
              </span>
            </td>
            <td class="truncate" style="padding: 14px 14px; color: #334155; font-size: 13px;" title="${escapeHtml(t.email || '')}">
              ${escapeHtml(t.email || '—')}
            </td>
            <td style="padding: 14px 14px; color: #334155; font-size: 13px;">${escapeHtml(t.phone || '—')}</td>
            <td style="padding: 14px 14px; color: var(--text-muted); font-size: 12.5px;">${escapeHtml(moveInFormatted)}</td>
            <td style="padding: 14px 14px; color: #92400e; font-weight: 700; font-size: 12.5px;">${escapeHtml(moveOutFormatted)}</td>
          </tr>
        `;
      });

      tbody.innerHTML = html;
      if (window.lucide && typeof window.lucide.createIcons === 'function') {
        window.lucide.createIcons();
      }
    }

    let currentArchivedTenantId = null;

    /**
     * Open Archived Tenant Modal via AJAX (fetch_archived_tenant.php)
     * Fetches tenant full profile, payment history, and maintenance history
     */
    async function openArchivedModal(tenantId) {
      // Support both direct ID and element passing
      let id = tenantId;
      if (typeof tenantId === 'object' && tenantId !== null) {
        id = tenantId.getAttribute('data-id') || tenantId.dataset.id || '';
      }
      if (!id) return;
      currentArchivedTenantId = id;

      const modal = document.getElementById('archivedTenantModal');
      if (!modal) return;

      const loadingEl = document.getElementById('archivedModalLoading');
      const errorEl = document.getElementById('archivedModalError');
      const contentEl = document.getElementById('archivedModalBodyContent');

      // Unhide modal immediately and show spinner
      openModal('archivedTenantModal');

      if (loadingEl) loadingEl.style.display = 'block';
      if (errorEl) errorEl.style.display = 'none';
      if (contentEl) contentEl.style.display = 'none';

      try {
        const res = await fetch(`fetch_archived_tenant.php?id=${encodeURIComponent(id)}`);
        const data = await res.json();

        if (!res.ok || data.status !== 'success' || !data.tenant) {
          throw new Error(data.message || 'Unable to load archived tenant records.');
        }

        const t = data.tenant;
        const payments = data.payments || [];
        const maintenance = data.maintenance || data.tickets || [];

        // 1. Inject Profile Data
        const nameEl = document.getElementById('archivedModalName');
        if (nameEl) nameEl.textContent = t.name || '—';
        const headerNameEl = document.getElementById('archivedModalTenantName');
        if (headerNameEl) headerNameEl.textContent = t.name || 'Tenant Name';

        const unitEl = document.getElementById('archivedModalUnit');
        if (unitEl) unitEl.textContent = t.unit_display || t.archived_unit_number || 'Unit N/A';
        const unitBadgeEl = document.getElementById('archivedModalUnitBadge');
        if (unitBadgeEl) unitBadgeEl.textContent = t.unit_display || t.archived_unit_number || 'Unit N/A';

        const userBadgeEl = document.getElementById('archivedModalUsernameBadge');
        if (userBadgeEl) userBadgeEl.textContent = t.username ? `@${t.username}` : '@RC000';

        const emailEl = document.getElementById('archivedModalEmail');
        if (emailEl) {
          emailEl.textContent = t.email || '—';
          emailEl.setAttribute('title', t.email || '');
        }

        const contactEl = document.getElementById('archivedModalContact');
        if (contactEl) contactEl.textContent = t.phone || '—';

        const moveInEl = document.getElementById('archivedModalMoveIn');
        if (moveInEl) moveInEl.textContent = t.formatted_move_in || '—';

        const moveOutEl = document.getElementById('archivedModalMoveOut');
        if (moveOutEl) moveOutEl.textContent = t.formatted_move_out || '—';

        const rentEl = document.getElementById('archivedModalRent');
        if (rentEl) rentEl.textContent = t.monthly_rent_formatted || '—';

        const bdayEl = document.getElementById('archivedModalBirthday');
        if (bdayEl) bdayEl.textContent = t.formatted_birthday || '—';

        const emEl = document.getElementById('archivedModalEmergency');
        if (emEl) emEl.textContent = t.emergency_contact_display || '—';

        const delDateEl = document.getElementById('archivedModalDeletedDate');
        const archBadgeEl = document.getElementById('archivedModalStatusBadge');
        if (t.is_moved_out_unsettled) {
          if (delDateEl) delDateEl.textContent = `Moved out ${t.formatted_move_out || '—'}`;
          if (archBadgeEl) {
            const pCount = (t.settlement && parseInt(t.settlement.pending_count || 0, 10)) || 0;
            archBadgeEl.textContent = pCount > 0 ? 'Moved Out · Waiting Approval' : 'Moved Out · Unsettled';
            archBadgeEl.className = 'px-2 py-0.5 text-[11px] font-bold rounded-full bg-amber-100 text-amber-900 border border-amber-400 uppercase tracking-wide';
          }
        } else {
          if (delDateEl) delDateEl.textContent = `Archived on ${t.formatted_deleted_at || 'Archived'}`;
          if (archBadgeEl) {
            archBadgeEl.textContent = 'Archived · Settled';
            archBadgeEl.className = 'px-2 py-0.5 text-[11px] font-bold rounded-full bg-emerald-100 text-emerald-900 border border-emerald-400 uppercase tracking-wide';
          }
        }

        // Avatar
        const avatarContainer = document.getElementById('archivedModalAvatarContainer');
        if (avatarContainer) {
          const avatarSrc = resolveTenantAvatarSrc(t);
          const initial = (t.name ? t.name.charAt(0) : 'T').toUpperCase();
          if (avatarSrc) {
            avatarContainer.innerHTML = `<img src="${escapeHtml(avatarSrc)}" alt="${escapeHtml(t.name)}" class="w-14 h-14 rounded-full object-cover border-2 border-[#B89B72] shadow-sm" style="width: 56px; height: 56px; border-radius: 50%; object-fit: cover;" onerror="this.style.display='none';if(this.nextElementSibling)this.nextElementSibling.style.display='flex';"><div class="w-14 h-14 rounded-full bg-[#B89B72] text-[#4A3728] font-black text-xl items-center justify-center border-2 border-[#4A3728]/20 shadow-sm" style="display: none;">${escapeHtml(initial)}</div>`;
          } else {
            avatarContainer.innerHTML = `<div class="w-14 h-14 rounded-full bg-[#B89B72] text-[#4A3728] font-black text-xl flex items-center justify-center border-2 border-[#4A3728]/20 shadow-sm">${escapeHtml(initial)}</div>`;
          }
        }

        // 2. Inject Payment History
        const payList = document.getElementById('archivedModalPaymentsList');
        const payCount = document.getElementById('archivedModalPaymentCount');
        if (payCount) payCount.textContent = `${payments.length} Record${payments.length === 1 ? '' : 's'}`;

        if (payList) {
          if (payments.length === 0) {
            payList.innerHTML = `
              <tr>
                <td colspan="7" class="py-6 text-center text-[#4A3728]/70 italic">
                  No historical payment records found for this tenant.
                </td>
              </tr>
            `;
          } else {
            let pRows = '';
            payments.forEach(p => {
              let statusBadgeClass = 'bg-[#E8D8B0] text-[#4A3728] border-[#B89B72]';
              const st = (p.status || '').toLowerCase();
              if (st === 'approved' || st === 'paid') {
                statusBadgeClass = 'bg-[#dcfce7] text-[#166534] border-[#86efac]';
              } else if (st === 'overdue' || st === 'rejected') {
                statusBadgeClass = 'bg-[#fee2e2] text-[#991b1b] border-[#fca5a5]';
              } else if (st === 'pending') {
                statusBadgeClass = 'bg-[#fef3c7] text-[#92400e] border-[#fcd34d]';
              }

              pRows += `
                <tr class="hover:bg-[#FAF5EC] transition-colors">
                  <td class="py-2.5 px-3 font-semibold text-[#4A3728]">${escapeHtml(p.billing_cycle_formatted || p.payment_type || 'Rent')}</td>
                  <td class="py-2.5 px-3 text-[#4A3728]/80">${escapeHtml(p.amount_due_formatted || '₱0.00')}</td>
                  <td class="py-2.5 px-3 font-bold text-[#4A3728]">${escapeHtml(p.amount_paid_formatted || '₱0.00')}</td>
                  <td class="py-2.5 px-3 text-[#4A3728]/80">${escapeHtml(p.due_date_formatted || '—')}</td>
                  <td class="py-2.5 px-3 text-[#4A3728]/80">${escapeHtml(p.payment_date_formatted || 'Pending')}</td>
                  <td class="py-2.5 px-3 text-[#4A3728]/80">${escapeHtml(p.payment_method_label || '—')}</td>
                  <td class="py-2.5 px-3">
                    <span class="inline-block px-2 py-0.5 text-[10.5px] font-extrabold rounded-md border ${statusBadgeClass}">
                      ${escapeHtml(p.status_label || 'Unpaid')}
                    </span>
                  </td>
                </tr>
              `;
            });
            payList.innerHTML = pRows;
          }
        }

        // 3. Inject Maintenance History
        const maintList = document.getElementById('archivedModalMaintenanceList');
        const maintCount = document.getElementById('archivedModalTicketCount');
        if (maintCount) maintCount.textContent = `${maintenance.length} Request${maintenance.length === 1 ? '' : 's'}`;

        if (maintList) {
          if (maintenance.length === 0) {
            maintList.innerHTML = `
              <tr>
                <td colspan="6" class="py-6 text-center text-[#4A3728]/70 italic">
                  No maintenance requests on record for this tenant.
                </td>
              </tr>
            `;
          } else {
            let mRows = '';
            maintenance.forEach(m => {
              let statusBadgeClass = 'bg-[#E8D8B0] text-[#4A3728] border-[#B89B72]';
              const st = (m.status || '').toLowerCase();
              if (st === 'resolved' || st === 'completed') {
                statusBadgeClass = 'bg-[#dcfce7] text-[#166534] border-[#86efac]';
              } else if (st === 'in_progress') {
                statusBadgeClass = 'bg-[#e0e7ff] text-[#3730a3] border-[#a5b4fc]';
              } else if (st === 'open' || st === 'pending') {
                statusBadgeClass = 'bg-[#fef3c7] text-[#92400e] border-[#fcd34d]';
              }

              let priorityBadgeClass = 'bg-[#FAF5EC] text-[#4A3728] border-[#B89B72]/40';
              const pr = (m.priority || '').toLowerCase();
              if (pr === 'high' || pr === 'emergency') {
                priorityBadgeClass = 'bg-[#fee2e2] text-[#991b1b] border-[#fca5a5]';
              } else if (pr === 'medium') {
                priorityBadgeClass = 'bg-[#fef3c7] text-[#92400e] border-[#fcd34d]';
              }

              mRows += `
                <tr class="hover:bg-[#FAF5EC] transition-colors">
                  <td class="py-2.5 px-3">
                    <div class="font-bold text-[#4A3728]">${escapeHtml(m.title || 'Untitled')}</div>
                    <div class="text-[11px] text-[#4A3728]/70 line-clamp-1 truncate max-w-xs">${escapeHtml(m.description || '')}</div>
                  </td>
                  <td class="py-2.5 px-3 text-[#4A3728]/80">${escapeHtml(m.category_label || 'General')}</td>
                  <td class="py-2.5 px-3">
                    <span class="inline-block px-1.5 py-0.5 text-[10px] font-bold rounded border ${priorityBadgeClass}">
                      ${escapeHtml(m.priority_label || 'Medium')}
                    </span>
                  </td>
                  <td class="py-2.5 px-3 text-[#4A3728]/80">${escapeHtml(m.created_at_formatted || '—')}</td>
                  <td class="py-2.5 px-3">
                    <span class="inline-block px-2 py-0.5 text-[10.5px] font-extrabold rounded-md border ${statusBadgeClass}">
                      ${escapeHtml(m.status_label || 'Open')}
                    </span>
                  </td>
                  <td class="py-2.5 px-3 font-semibold text-[#4A3728]">${escapeHtml(m.cost_formatted || '—')}</td>
                </tr>
              `;
            });
            maintList.innerHTML = mRows;
          }
        }

        // Hide loader, show content
        if (loadingEl) loadingEl.style.display = 'none';
        if (contentEl) contentEl.style.display = 'block';

        if (window.lucide && typeof window.lucide.createIcons === 'function') {
          window.lucide.createIcons();
        }

      } catch (err) {
        console.error('Failed to fetch archived tenant:', err);
        if (loadingEl) loadingEl.style.display = 'none';
        if (contentEl) contentEl.style.display = 'none';
        if (errorEl) {
          errorEl.style.display = 'block';
          const msgEl = document.getElementById('archivedModalErrorMessage');
          if (msgEl) msgEl.textContent = err.message || 'Failed to load archived tenant records.';
        }
      }
    }

    function retryFetchArchivedTenant() {
      if (currentArchivedTenantId) {
        openArchivedModal(currentArchivedTenantId);
      }
    }

    /**
     * Close Archived Tenant Modal
     */
    function closeArchivedModal() {
      const modal = document.getElementById('archivedTenantModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      currentArchivedTenantId = null;
    }

    // Keyboard listener for Escape key
    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape') {
        const modal = document.getElementById('archivedTenantModal');
        if (modal && !modal.classList.contains('hidden')) {
          closeArchivedModal();
        }
      }
    });

    window.openArchivedModal = openArchivedModal;
    window.closeArchivedModal = closeArchivedModal;

    async function openArchivedTenantDetails(tenantId) {
      const modal = document.getElementById('archivedTenantDetailsModal');
      if (!modal) return;

      const tenantIdInput = document.getElementById('archivedModalTenantId');
      if (tenantIdInput) tenantIdInput.value = tenantId;

      // Animate modal open & lock body scroll
      openModal('archivedTenantDetailsModal');

      // Reset loading state for payments and maintenance tickets
      const payList = document.getElementById('archivedPaymentsList');
      if (payList) {
        payList.innerHTML = '<tr><td colspan="8" style="text-align: center; padding: 24px 14px; color: var(--text-muted);"><span class="clay-spinner" style="width: 16px; height: 16px; border-width: 2px; vertical-align: middle; margin-right: 6px;"></span>Loading payment records...</td></tr>';
      }
      const ticketList = document.getElementById('archivedTicketsList');
      if (ticketList) {
        ticketList.innerHTML = '<div style="text-align: center; padding: 18px 12px; color: var(--text-muted); font-size: 12.5px;"><span class="clay-spinner" style="width: 15px; height: 15px; border-width: 2px; vertical-align: middle; margin-right: 6px;"></span>Loading maintenance tickets...</div>';
      }

      try {
        const res = await fetch(`api/tenant_directory_api.php?action=get_archived_tenant_details&tenant_id=${tenantId}`);
        const data = await res.json();

        if (res.ok && data.status === 'success') {
          const t = data.tenant;
          const payments = data.payments || [];
          const tickets = data.tickets || [];

          // Header
          const nameEl = document.getElementById('archivedDetailsModalName');
          const dateEl = document.getElementById('archivedModalDeletedDate');
          const avatarEl = document.getElementById('archivedModalAvatar');
          const usernameBadge = document.getElementById('archivedModalUsernameBadge');

          if (nameEl) nameEl.textContent = t.name || 'Archived Tenant';
          if (dateEl) {
            dateEl.textContent = `Moved out on ${t.formatted_move_out || 'N/A'} • Archived on ${t.formatted_deleted_at || 'N/A'}`;
          }
          if (usernameBadge) usernameBadge.textContent = t.username ? `@${t.username}` : '@RC000';
          if (avatarEl) {
            const avatarSrc = resolveTenantAvatarSrc(t);
            const fallbackInitial = (t.name ? t.name.charAt(0) : 'T').toUpperCase();
            if (avatarSrc) {
              avatarEl.innerHTML = `<img src="${escapeHtml(avatarSrc)}" alt="${escapeHtml(t.name)}" style="width: 100%; height: 100%; object-fit: cover; border-radius: 50%;" onerror="this.parentElement.textContent='${escapeHtml(fallbackInitial)}'">`;
            } else {
              avatarEl.textContent = fallbackInitial;
            }
          }

          // Personal Information
          const pName = document.getElementById('archivedPersonalName');
          const pEmail = document.getElementById('archivedPersonalEmail');
          const pPhone = document.getElementById('archivedPersonalPhone');
          const pAddress = document.getElementById('archivedPersonalAddress');
          const pBirthday = document.getElementById('archivedPersonalBirthday');
          const pEmergency = document.getElementById('archivedPersonalEmergency');
          const pOccupants = document.getElementById('archivedPersonalOccupants');

          if (pName) pName.textContent = t.name || '-';
          if (pEmail) pEmail.textContent = t.email || '—';
          if (pPhone) pPhone.textContent = t.phone || '—';
          if (pAddress) pAddress.textContent = t.complete_address || '—';
          if (pBirthday) pBirthday.textContent = t.formatted_birthday || 'Not provided';
          if (pEmergency) {
            const emParts = [t.emergency_contact_name, t.emergency_contact_relationship ? `(${t.emergency_contact_relationship})` : '', t.emergency_contact_phone]
              .filter(Boolean);
            pEmergency.textContent = emParts.length > 0 ? emParts.join(' · ') : (t.emergency_contact || 'Not provided');
          }
          if (pOccupants) {
            const totOcc = parseInt(t.total_occupants || 1, 10) || 1;
            const adults = parseInt(t.adults_count || 1, 10) || 0;
            const kids = parseInt(t.kids_count || 0, 10) || 0;
            pOccupants.textContent = `${totOcc} total (${adults} adult${adults === 1 ? '' : 's'}, ${kids} kid${kids === 1 ? '' : 's'})`;
          }

          // Rental & Move-Out Information
          const rUnit = document.getElementById('archivedRentalUnit');
          const rUnitHist = document.getElementById('archivedRentalUnitHistory');
          const rSpaces = document.getElementById('archivedRentalSpaces');
          const rMoveIn = document.getElementById('archivedRentalMoveIn');
          const rMoveOut = document.getElementById('archivedRentalMoveOut');
          const rRent = document.getElementById('archivedRentalMonthlyRent');
          const rDeposit = document.getElementById('archivedRentalDeposit');
          const rCreatedAt = document.getElementById('archivedRentalCreatedAt');
          const rDeletedAt = document.getElementById('archivedRentalDeletedAt');

          if (rUnit) rUnit.textContent = t.archived_unit_number || 'Unit N/A';
          if (rUnitHist) rUnitHist.textContent = t.unit_history || t.archived_unit_number || 'Not recorded';
          if (rSpaces) rSpaces.textContent = t.archived_spaces_text || 'None';
          if (rMoveIn) rMoveIn.textContent = t.formatted_move_in || '—';
          if (rMoveOut) rMoveOut.textContent = t.formatted_move_out || 'Not recorded';
          if (rRent) rRent.textContent = t.archived_monthly_rent_formatted || '₱3,000.00 / mo';
          if (rDeposit) rDeposit.textContent = t.advance_deposit_formatted || '₱3,000.00';
          if (rCreatedAt) rCreatedAt.textContent = t.formatted_created_at || '—';
          if (rDeletedAt) rDeletedAt.textContent = t.formatted_deleted_at || 'Archived';

          // Account Information
          const aUser = document.getElementById('archivedAccountUsername');
          const aStatus = document.getElementById('archivedAccountRentalStatus');
          const aIdStatus = document.getElementById('archivedAccountIdStatus');

          if (aUser) aUser.textContent = t.username ? `@${t.username}` : '@RC000';
          if (aStatus) aStatus.textContent = t.rental_status_label || 'Archived / Moved Out';
          if (aIdStatus) {
            aIdStatus.textContent = t.id_type ? `${t.id_type} (${t.verification_status || 'verified'})` : 'Verified Account';
          }

          // Payment Records
          const pBadge = document.getElementById('archivedPaymentCountBadge');
          if (pBadge) pBadge.textContent = `${payments.length} Record${payments.length === 1 ? '' : 's'}`;

          if (payList) {
            if (payments.length === 0) {
              payList.innerHTML = '<tr><td colspan="8" style="text-align: center; padding: 24px 14px; color: var(--text-muted);">No payment records found for this archived account.</td></tr>';
            } else {
              payList.innerHTML = payments.map(p => {
                const receiptHref = resolveUploadMediaCandidate(p.receipt_filename || '', 'receipts').primary;
                const receiptLink = p.receipt_filename 
                  ? `<a href="${escapeHtml(receiptHref)}" target="_blank" class="btn-inspect-proof" style="font-size: 11px; padding: 3px 8px; text-decoration: none; white-space: nowrap; display: inline-flex; align-items: center; gap: 4px;">${window.rcIcon('file-text', 'w-3.5 h-3.5')} Receipt</a>`
                  : '<span style="color: #94a3b8; font-size: 11px;">None</span>';
                const methodStr = p.payment_method || 'GCash / Bank Transfer';
                const typeLabel = p.payment_type || 'Rent';
                const unitLabel = p.unit_label || t.archived_unit_number || 'Unit';
                return `
                  <tr style="border-bottom: 1px solid rgba(166, 180, 204, 0.15);">
                    <td style="padding: 9px 10px; font-weight: 700; color: #0f172a;">${escapeHtml(p.billing_cycle_formatted || '-')}</td>
                    <td style="padding: 9px 10px;">
                      <div style="font-weight: 700; color: #56380E; font-size: 12px;">${escapeHtml(typeLabel)}</div>
                      <div style="font-size: 11px; color: var(--text-muted);">${escapeHtml(unitLabel)}</div>
                    </td>
                    <td style="padding: 9px 10px; font-weight: 600; color: #475569;">${escapeHtml(p.amount_due_formatted || '₱0.00')}</td>
                    <td style="padding: 9px 10px; font-weight: 700; color: #047857;">${escapeHtml(p.amount_paid_formatted || '₱0.00')}</td>
                    <td style="padding: 9px 10px; font-size: 12px; color: var(--text-muted);">${escapeHtml(p.payment_date_formatted || 'Pending')}</td>
                    <td style="padding: 9px 10px; font-size: 12px; color: #334155; font-weight: 600;">${escapeHtml(methodStr)}</td>
                    <td style="padding: 9px 10px;"><span class="clay-badge badge-${escapeHtml(p.status)}">${escapeHtml(String(p.status).toUpperCase())}</span></td>
                    <td style="padding: 9px 10px; text-align: center; white-space: nowrap;">${receiptLink}</td>
                  </tr>
                `;
              }).join('');
            }
          }

          // Previous Maintenance Tickets
          const tkBadge = document.getElementById('archivedTicketCountBadge');
          if (tkBadge) tkBadge.textContent = `${tickets.length} Ticket${tickets.length === 1 ? '' : 's'}`;

          if (ticketList) {
            if (tickets.length === 0) {
              ticketList.innerHTML = '<div style="text-align: center; padding: 20px 12px; color: var(--text-muted); font-size: 12.5px;">No maintenance tickets were filed by this tenant.</div>';
            } else {
              ticketList.innerHTML = tickets.map(tk => {
                const st = String(tk.status || 'open');
                const statusBadgeStyle = (st === 'resolved' || st === 'closed')
                  ? 'background: #dcfce7; color: #166534;'
                  : (st === 'in_progress' ? 'background: #fef3c7; color: #92400e;' : 'background: #fee2e2; color: #991b1b;');
                const photos = parseTicketPhotoPaths(tk.photo_path || '');
                const photosHtml = photos.length > 0
                  ? `<div style="display: flex; gap: 6px; flex-wrap: wrap; margin-top: 6px;">` +
                    photos.map((src, idx) => `<a href="${escapeHtml(resolveUploadMediaCandidate(src, 'maintenance').primary)}" target="_blank" style="font-size: 11px; font-weight: 700; color: #56380E; background: #F3E4C6; padding: 2px 8px; border-radius: 6px; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;">${window.rcIcon('image', 'w-3.5 h-3.5')} Photo ${photos.length > 1 ? idx + 1 : ''}</a>`).join('') +
                    `</div>`
                  : '';
                const resHtml = tk.resolution_notes
                  ? `<div style="margin-top: 6px; padding: 6px 8px; background: #FFF9EE; border-radius: 6px; font-size: 11.5px; color: #56380E;"><strong>Resolution:</strong> ${escapeHtml(tk.resolution_notes)}${tk.resolved_at_formatted ? ` <span style="color: var(--text-muted);">(${escapeHtml(tk.resolved_at_formatted)})</span>` : ''}</div>`
                  : '';

                return `
                  <div style="background: #ffffff; border: 1px solid rgba(166, 180, 204, 0.28); border-radius: 10px; padding: 10px 12px;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; flex-wrap: wrap;">
                      <div>
                        <div style="font-size: 13px; font-weight: 800; color: #0f172a;">#${tk.id} · ${escapeHtml(tk.title || 'Maintenance Request')}</div>
                        <div style="font-size: 11.5px; color: var(--text-muted); margin-top: 2px;">
                          ${escapeHtml(tk.unit_label || 'Unit')} • ${escapeHtml(tk.category || 'General')} • Priority: ${escapeHtml(tk.priority_label || 'Medium')} • Filed ${escapeHtml(tk.formatted_date || 'N/A')}
                        </div>
                      </div>
                      <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="font-size: 12px; font-weight: 800; color: #302313;">${escapeHtml(tk.actual_cost_formatted || '₱0.00')}</span>
                        <span class="clay-badge" style="font-size: 10.5px; padding: 2px 8px; font-weight: 800; ${statusBadgeStyle}">${escapeHtml((tk.status_label || st).toUpperCase())}</span>
                      </div>
                    </div>
                    ${tk.description ? `<div style="font-size: 12px; color: #334155; margin-top: 6px; line-height: 1.4;">${escapeHtml(tk.description)}</div>` : ''}
                    ${resHtml}
                    ${photosHtml}
                  </div>
                `;
              }).join('');
            }
          }

        } else {
          showToast(data.message || 'Error fetching archived details', 'error');
        }
      } catch (err) {
        showToast('Error communicating with server', 'error');
      }
    }

    function closeArchivedTenantModal(fromCloseModal = false) {
      const modal = document.getElementById('archivedTenantDetailsModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('archivedTenantDetailsModal');
      }
    }

    function handleArchivedModalBackdropClick(event) {
      if (event.target === document.getElementById('archivedTenantDetailsModal')) {
        closeArchivedTenantModal();
      }
    }

    async function submitRestoreArchivedAccount() {
      const tenantId = document.getElementById('archivedModalTenantId').value;
      if (!tenantId) return;

      const tenantName = document.getElementById('archivedPersonalName').textContent || 'this tenant';
      if (!confirm(`Are you sure you want to restore '${tenantName}' to the Active Tenants list?`)) {
        return;
      }

      const btn = document.getElementById('btnRestoreArchivedAccount');
      const origHtml = btn.innerHTML;
      btn.innerHTML = '<span>Restoring...</span>';
      btn.disabled = true;

      try {
        const res = await fetch('api/tenant_directory_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'restore', tenant_id: parseInt(tenantId, 10) })
        });
        const data = await res.json();
        if (res.ok && data.status === 'success') {
          showToast(data.message || `Tenant '${tenantName}' restored successfully.`);
          closeArchivedTenantModal();
          loadArchivedTenants();
          if (typeof loadTenantsDirectory === 'function') {
            loadTenantsDirectory();
          }
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }
        } else {
          showToast(data.message || 'Failed to restore tenant account.', 'error');
        }
      } catch (err) {
        showToast('Error communicating with server while restoring account.', 'error');
      } finally {
        btn.innerHTML = origHtml;
        btn.disabled = false;
      }
    }

    function submitPermanentDeleteArchived() {
      const tenantId = document.getElementById('archivedModalTenantId').value;
      if (!tenantId || isSubmittingOwnerDelete) return;

      const tenantName = document.getElementById('archivedPersonalName').textContent || 'this tenant';
      openOwnerDeleteConfirmModal({
        mode: 'permanent_delete',
        tenantId: parseInt(tenantId, 10),
        tenantName: tenantName
      });
    }

    async function performPermanentDeleteArchived(tenantId, tenantName, ownerPassword) {
      const btn = document.getElementById('btnPermanentDeleteArchived');
      const origHtml = btn ? btn.innerHTML : '';
      if (btn) {
        btn.innerHTML = 'Deleting...';
        btn.disabled = true;
      }

      try {
        const res = await fetch('api/tenant_directory_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'permanent_delete',
            tenant_id: parseInt(tenantId, 10),
            owner_password: ownerPassword
          })
        });
        const data = await res.json();
        if (res.ok && data.status === 'success') {
          showToast(data.message || `Tenant account '${tenantName}' permanently deleted.`);
          closeArchivedTenantModal();
          loadArchivedTenants();
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }
          return { ok: true, message: data.message };
        } else {
          const errMsg = data.message || 'Failed to permanently delete tenant account.';
          showToast(errMsg, 'error');
          return { ok: false, message: errMsg };
        }
      } catch (err) {
        const errMsg = 'Error communicating with server while deleting account.';
        showToast(errMsg, 'error');
        return { ok: false, message: errMsg };
      } finally {
        if (btn) {
          btn.innerHTML = origHtml;
          btn.disabled = false;
        }
      }
    }

    // =========================================================================
    // MAINTENANCE TICKETS: FOLDER TABS, UNIFIED VIEW & LIVE BACKEND SYNC
    // =========================================================================
    function sortTicketsNewestFirst(list) {
      if (!Array.isArray(list)) return [];
      return [...list].sort((a, b) => {
        const aTime = Date.parse(String(a?.created_at || '').replace(' ', 'T')) || 0;
        const bTime = Date.parse(String(b?.created_at || '').replace(' ', 'T')) || 0;
        if (bTime !== aTime) return bTime - aTime;
        return (parseInt(b?.id, 10) || 0) - (parseInt(a?.id, 10) || 0);
      });
    }

    window.allTicketsData = sortTicketsNewestFirst(<?= json_encode($tickets, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
    let activeTicketTab = 'active';
    let activeBoardStatus = 'All';
    let lastTicketsSnapshot = JSON.stringify(window.allTicketsData || []);
    const maintenanceScrollMemory = { windowY: null, boxTop: 0 };

    function normalizeTicketStatus(statusVal) {
      const st = String(statusVal || '').toLowerCase().trim();
      if (st === 'done' || st === 'resolved' || st === 'closed' || st === 'completed') return 'Done';
      if (st === 'on-going' || st === 'ongoing' || st === 'in_progress') return 'On-Going';
      return 'Pending';
    }

    function getKanbanCategoryBadgeStyle(category) {
      const key = String(category || 'General').trim().toLowerCase();
      const styles = {
        plumbing:   'background: #9E6E2E; color: #FFF8EB; border-color: #302313;',
        carpentry:  'background: #A77532; color: #FFF8EB; border-color: #302313;',
        electrical: 'background: #B98636; color: #261807; border-color: #302313;',
        hvac:       'background: #845921; color: #FFF8EB; border-color: #302313;',
        appliance:  'background: #C5954A; color: #261807; border-color: #302313;',
        structural: 'background: #734A19; color: #FFF8EB; border-color: #302313;',
        general:    'background: #B58F53; color: #261807; border-color: #302313;'
      };
      return styles[key] || 'background: #9C7136; color: #FFF8EB; border-color: #302313;';
    }

    function getKanbanPriorityBadgeStyle(priority) {
      const key = String(priority || 'medium').trim().toLowerCase();
      const styles = {
        urgent: 'background: #DC5454; color: #FFFFFF; border-color: #4A1515;',
        high:   'background: #D97724; color: #FFFFFF; border-color: #4D2507;',
        medium: 'background: #DDA844; color: #2B1B07; border-color: #4A310E;',
        low:    'background: #E7C369; color: #2B1B07; border-color: #4A310E;'
      };
      return styles[key] || styles.medium;
    }

    function captureMaintenanceScrollPositions() {
      const paneActive = document.getElementById('paneActiveTickets');
      if (!paneActive || paneActive.style.display === 'none') return;
      maintenanceScrollMemory.windowY = window.scrollY;
      const boxEl = document.getElementById('maintenanceUnifiedBox');
      if (boxEl) maintenanceScrollMemory.boxTop = boxEl.scrollTop;
    }

    function restoreMaintenanceScrollPositions() {
      requestAnimationFrame(() => {
        const boxEl = document.getElementById('maintenanceUnifiedBox');
        if (boxEl) boxEl.scrollTop = maintenanceScrollMemory.boxTop || 0;
        if (maintenanceScrollMemory.windowY !== null) {
          window.scrollTo({ top: maintenanceScrollMemory.windowY, behavior: 'auto' });
        }
      });
    }

    function handleActiveStatusDropdownChange(selectedVal) {
      const valStr = String(selectedVal || '').trim();
      if (valStr.toLowerCase() === 'all') {
        activeBoardStatus = 'All';
      } else {
        activeBoardStatus = normalizeTicketStatus(valStr) === 'On-Going' ? 'On-Going' : 'Pending';
      }
      const dropdownEl = document.getElementById('activeStatusDropdown');
      if (dropdownEl && dropdownEl.value !== activeBoardStatus) {
        dropdownEl.value = activeBoardStatus;
      }
      if (activeTicketTab !== 'active') {
        switchTicketTab('active');
      }
      renderMaintenanceUnifiedView();
      syncTicketCounters();
    }

    function switchTicketTab(tab) {
      const activeBtn = document.getElementById('btnTabActiveTickets');
      const completedBtn = document.getElementById('btnTabCompletedTickets');
      const activePane = document.getElementById('paneActiveTickets');
      const completedPane = document.getElementById('paneCompletedTickets');

      if (tab === 'completed') {
        if (activeTicketTab === 'active') {
          captureMaintenanceScrollPositions();
        }
        activeTicketTab = 'completed';
        if (activeBtn) {
          activeBtn.classList.remove('active');
          activeBtn.setAttribute('aria-selected', 'false');
        }
        if (completedBtn) {
          completedBtn.classList.add('active');
          completedBtn.setAttribute('aria-selected', 'true');
        }
        if (activePane) activePane.style.display = 'none';
        if (completedPane) completedPane.style.display = 'block';
      } else {
        activeTicketTab = 'active';
        if (completedBtn) {
          completedBtn.classList.remove('active');
          completedBtn.setAttribute('aria-selected', 'false');
        }
        if (activeBtn) {
          activeBtn.classList.add('active');
          activeBtn.setAttribute('aria-selected', 'true');
        }
        if (completedPane) completedPane.style.display = 'none';
        if (activePane) activePane.style.display = 'block';

        // Requirement: Default Active/On-going Maintenance filter to All when opened
        const dropdownEl = document.getElementById('activeStatusDropdown');
        if (dropdownEl && dropdownEl.value !== 'All') {
          dropdownEl.value = 'All';
        }
        activeBoardStatus = 'All';
        renderMaintenanceUnifiedView();
        restoreMaintenanceScrollPositions();
      }
    }

    function createMaintenanceCardHtml(tk) {
      const unitRaw = tk.unit_number ? String(tk.unit_number) : ('Unit ' + (tk.unit_id || ''));
      const unitText = unitRaw.toUpperCase();
      const catText = (tk.category ? String(tk.category) : 'General').trim();
      const prioText = (tk.priority ? String(tk.priority) : 'medium').trim();
      const dateStr = tk.created_at
        ? new Date(String(tk.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
        : '-';
      const hasExtra = !!(tk.photo_path || tk.resolution_notes || (tk.description && String(tk.description).trim() !== ''));

      return `
        <article class="kanban-ticket-card"
                 id="kanban-ticket-${tk.id}"
                 data-ticket-id="${tk.id}"
                 tabindex="0"
                 role="button"
                 aria-label="${escapeHtml(unitText)} - ${escapeHtml(catText)} - ${escapeHtml(prioText)} priority"
                 onclick="openTicketByIdFromCache(${tk.id})"
                 onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openTicketByIdFromCache(${tk.id});}">
          <div class="kanban-card-top">
            <span class="kanban-card-unit">${escapeHtml(unitText)}</span>
            <span class="kanban-card-id">#MT-${String(tk.id).padStart(4, '0')}</span>
          </div>
          <div class="kanban-card-badges">
            <span class="kanban-pill-badge" style="${getKanbanCategoryBadgeStyle(catText)}">${escapeHtml(catText.toUpperCase())}</span>
            <span class="kanban-pill-badge" style="${getKanbanPriorityBadgeStyle(prioText)}">${escapeHtml(prioText.toUpperCase())}</span>
            ${hasExtra ? '<span class="kanban-card-more" title="Click card for full details &amp; photos">+...</span>' : ''}
          </div>
          <div class="kanban-card-title" title="${escapeHtml(tk.title || 'Maintenance Request')}">${escapeHtml(tk.title || 'Maintenance Request')}</div>
          <div class="kanban-card-meta">
            <span style="display:inline-flex;align-items:center;gap:6px;min-width:0;">${renderJsTenantAvatarHtml(tk, tk.tenant_name || 'Tenant', 22)} <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${escapeHtml(tk.tenant_name || 'Tenant')}</span></span>
            <span>${escapeHtml(dateStr)}</span>
          </div>
        </article>
      `;
    }

    function openTicketByIdFromCache(ticketId) {
      const idNum = parseInt(ticketId, 10);
      const found = (window.allTicketsData || []).find(t => parseInt(t.id, 10) === idNum);
      if (found) {
        openTicketDetailsModal(found);
      } else if (typeof window.openTicketDetailsById === 'function') {
        window.openTicketDetailsById(idNum);
      }
    }

    function getResponsivePageSize() {
      return window.innerWidth <= 768 ? 5 : 8;
    }

    const ownerPaginationState = {
      activeTickets: 1,
      completedTickets: 1,
      reviewedReports: 1,
      pendingPayments: 1,
      paymentHistory: 1,
      archivedTenants: 1
    };

    function getActiveUniversalSearchQuery() {
      const el = document.getElementById('ownerGlobalSearchInput');
      return el ? el.value.trim().toLowerCase() : '';
    }

    function matchesSearchTokens(haystack, rawQuery) {
      const q = String(rawQuery || '').trim().toLowerCase();
      if (!q) return true;
      const tokens = q.split(/\s+/).filter(Boolean);
      const h = String(haystack || '').toLowerCase();
      return tokens.every(tok => h.includes(tok));
    }

    function highlightSearchTargetElement(el) {
      if (!el) return;
      try { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (_) {}
      el.classList.remove('rc-search-highlight');
      void el.offsetWidth;
      el.classList.add('rc-search-highlight');
      setTimeout(() => el.classList.remove('rc-search-highlight'), 2600);
    }

    function renderRcPaginationControls(containerEl, totalItems, currentPage, pageSize, onPageChange) {
      if (!containerEl) {
        const totalPagesFallback = Math.max(1, Math.ceil(totalItems / pageSize));
        const safeFallback = Math.max(1, Math.min(currentPage, totalPagesFallback));
        const sIdx = (safeFallback - 1) * pageSize;
        return { page: safeFallback, totalPages: totalPagesFallback, startIdx: sIdx, endIdx: Math.min(totalItems, sIdx + pageSize) };
      }

      if (totalItems <= 0) {
        containerEl.style.display = 'none';
        containerEl.innerHTML = '';
        return { page: 1, totalPages: 1, startIdx: 0, endIdx: 0 };
      }

      const totalPages = Math.max(1, Math.ceil(totalItems / pageSize));
      const safePage = Math.max(1, Math.min(currentPage, totalPages));
      const startIdx = (safePage - 1) * pageSize;
      const endIdx = Math.min(totalItems, startIdx + pageSize);

      if (totalPages <= 1) {
        containerEl.style.display = 'none';
        containerEl.innerHTML = '';
        return { page: safePage, totalPages, startIdx, endIdx };
      }

      containerEl.style.display = 'flex';
      containerEl.innerHTML = '';

      const summary = document.createElement('div');
      summary.className = 'rc-pagination-summary';
      summary.textContent = `Showing ${startIdx + 1}–${endIdx} of ${totalItems}`;
      containerEl.appendChild(summary);

      const controls = document.createElement('div');
      controls.className = 'rc-pagination-controls';

      const createBtn = (label, targetPage, disabled, isActive) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'rc-page-btn' + (isActive ? ' active' : '');
        btn.textContent = label;
        btn.disabled = !!disabled;
        if (!disabled && !isActive) {
          btn.addEventListener('click', () => onPageChange(targetPage));
        }
        return btn;
      };

      controls.appendChild(createBtn('Prev', safePage - 1, safePage <= 1, false));

      const pages = [];
      if (totalPages <= 7) {
        for (let p = 1; p <= totalPages; p++) pages.push(p);
      } else {
        pages.push(1);
        if (safePage > 3) pages.push('...');
        const startWin = Math.max(2, safePage - 1);
        const endWin = Math.min(totalPages - 1, safePage + 1);
        for (let p = startWin; p <= endWin; p++) pages.push(p);
        if (safePage < totalPages - 2) pages.push('...');
        pages.push(totalPages);
      }

      pages.forEach(item => {
        if (item === '...') {
          const dots = document.createElement('span');
          dots.className = 'rc-page-ellipsis';
          dots.textContent = '...';
          controls.appendChild(dots);
        } else {
          controls.appendChild(createBtn(String(item), item, false, item === safePage));
        }
      });

      controls.appendChild(createBtn('Next', safePage + 1, safePage >= totalPages, false));
      containerEl.appendChild(controls);

      return { page: safePage, totalPages, startIdx, endIdx };
    }

    function getTicketPriorityWeight(prio) {
      const k = String(prio || 'medium').trim().toLowerCase();
      if (k === 'urgent' || k === 'very high') return 4;
      if (k === 'high') return 3;
      if (k === 'medium' || k === 'med') return 2;
      return 1;
    }

    function sortTicketsByMode(list, sortMode = 'newest') {
      const arr = Array.isArray(list) ? [...list] : [];
      const mode = String(sortMode || 'newest').toLowerCase().trim();
      return arr.sort((a, b) => {
        if (mode === 'oldest') {
          const aT = Date.parse(String(a?.created_at || '').replace(' ', 'T')) || 0;
          const bT = Date.parse(String(b?.created_at || '').replace(' ', 'T')) || 0;
          if (aT !== bT) return aT - bT;
          return (parseInt(a?.id, 10) || 0) - (parseInt(b?.id, 10) || 0);
        }
        if (mode === 'priority_desc') {
          const pw = getTicketPriorityWeight(b?.priority) - getTicketPriorityWeight(a?.priority);
          if (pw !== 0) return pw;
        } else if (mode === 'priority_asc') {
          const pw = getTicketPriorityWeight(a?.priority) - getTicketPriorityWeight(b?.priority);
          if (pw !== 0) return pw;
        }
        const aTime = Date.parse(String(a?.created_at || '').replace(' ', 'T')) || 0;
        const bTime = Date.parse(String(b?.created_at || '').replace(' ', 'T')) || 0;
        if (bTime !== aTime) return bTime - aTime;
        return (parseInt(b?.id, 10) || 0) - (parseInt(a?.id, 10) || 0);
      });
    }

    function resetActiveTicketsFilters() {
      const sEl = document.getElementById('activeTicketsSearchInput');
      const stEl = document.getElementById('activeStatusDropdown');
      const catEl = document.getElementById('activeTicketsCategoryFilter');
      const prEl = document.getElementById('activeTicketsPriorityFilter');
      const soEl = document.getElementById('activeTicketsSortOrder');
      if (sEl) sEl.value = '';
      if (stEl) stEl.value = 'All';
      activeBoardStatus = 'All';
      if (catEl) catEl.value = 'all';
      if (prEl) prEl.value = 'all';
      if (soEl) soEl.value = 'newest';
      renderMaintenanceUnifiedView(true);
    }

    function renderMaintenanceUnifiedView(resetPage = false) {
      const boxEl = document.getElementById('maintenanceUnifiedBox');
      const gridEl = document.getElementById('maintenanceUnifiedGrid');
      const pagEl = document.getElementById('activeTicketsPagination');
      if (!boxEl || !gridEl) return;

      if (resetPage) ownerPaginationState.activeTickets = 1;

      const prevScrollTop = boxEl.scrollTop;
      const stateLabelText = activeBoardStatus === 'All'
        ? 'All Active Maintenance'
        : (activeBoardStatus === 'On-Going' ? 'On-going Maintenance' : 'Pending Maintenance');

      boxEl.setAttribute('data-board-status', activeBoardStatus);
      const catLabel = document.getElementById('kanbanCategoryStateLabel');
      if (catLabel) catLabel.textContent = stateLabelText;

      const selectedCat = (document.getElementById('activeTicketsCategoryFilter')?.value || 'all').toLowerCase().trim();
      const selectedPrio = (document.getElementById('activeTicketsPriorityFilter')?.value || 'all').toLowerCase().trim();
      const sortMode = (document.getElementById('activeTicketsSortOrder')?.value || 'newest').toLowerCase().trim();
      const localQ = (document.getElementById('activeTicketsSearchInput')?.value || '').trim().toLowerCase();
      const globalQ = getActiveUniversalSearchQuery();

      const baseActive = (window.allTicketsData || []).filter(tk => normalizeTicketStatus(tk.status) !== 'Done');
      const filteredList = sortTicketsByMode(baseActive, sortMode).filter(tk => {
        const norm = normalizeTicketStatus(tk.status);
        const statusOk = activeBoardStatus === 'All' ? true : norm === activeBoardStatus;
        if (!statusOk) return false;

        const catNorm = String(tk.category || 'general').trim().toLowerCase();
        if (selectedCat !== 'all' && catNorm !== selectedCat) return false;

        const prioNorm = String(tk.priority || 'medium').trim().toLowerCase();
        if (selectedPrio !== 'all' && prioNorm !== selectedPrio) return false;

        const tkCode = `#MT-${String(tk.id || '').padStart(4, '0')}`;
        const dateStr = tk.created_at
          ? new Date(String(tk.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
          : '';
        const hay = `${tkCode} MT-${tk.id} ${tk.id} ${tk.tenant_name || ''} ${tk.unit_number || ''} ${tk.title || ''} ${tk.category || ''} ${tk.priority || ''} ${tk.description || ''} ${tk.status || ''} ${dateStr}`;
        if (localQ && !matchesSearchTokens(hay, localQ)) return false;
        if (globalQ && !matchesSearchTokens(hay, globalQ)) return false;
        return true;
      });

      const pageSize = getResponsivePageSize();
      if (baseActive.length === 0) {
        renderRcPaginationControls(pagEl, 0, 1, pageSize, () => {});
        gridEl.innerHTML = `<div class="kanban-empty-placeholder" style="grid-column: 1 / -1;"><strong>No active maintenance requests.</strong><span>New maintenance tickets will appear here.</span></div>`;
      } else if (filteredList.length === 0) {
        renderRcPaginationControls(pagEl, 0, 1, pageSize, () => {});
        gridEl.innerHTML = `<div class="rc-inline-search-empty" style="grid-column: 1 / -1;"><strong>No matching records found.</strong><div style="margin-top:6px;"><a href="javascript:void(0)" onclick="resetActiveTicketsFilters()" style="color:#8C6D43;font-weight:700;text-decoration:underline;">Reset search &amp; filters</a></div></div>`;
      } else {
        const pagInfo = renderRcPaginationControls(
          pagEl,
          filteredList.length,
          ownerPaginationState.activeTickets,
          pageSize,
          (nextPage) => {
            ownerPaginationState.activeTickets = nextPage;
            renderMaintenanceUnifiedView(false);
          }
        );
        ownerPaginationState.activeTickets = pagInfo.page;
        gridEl.innerHTML = filteredList.slice(pagInfo.startIdx, pagInfo.endIdx).map(createMaintenanceCardHtml).join('');
      }

      boxEl.scrollTop = prevScrollTop;
    }

    function resetCompletedTicketsFilters() {
      const catEl = document.getElementById('completedTicketsCategoryFilter');
      const prioEl = document.getElementById('completedTicketsPriorityFilter');
      const sortEl = document.getElementById('completedTicketsSortOrder');
      const searchEl = document.getElementById('completedTicketsSearchInput');
      if (catEl) catEl.value = 'all';
      if (prioEl) prioEl.value = 'all';
      if (sortEl) sortEl.value = 'newest';
      if (searchEl) searchEl.value = '';
      renderCompletedTicketsView(true);
    }

    function renderCompletedTicketsView(resetPage = false) {
      const completedTbody = document.getElementById('completedTicketsTableBody');
      const pagEl = document.getElementById('completedTicketsPagination');
      const countBadge = document.getElementById('completedTicketsCountBadge');
      if (!completedTbody) return;

      if (resetPage) ownerPaginationState.completedTickets = 1;

      const selectedCat = (document.getElementById('completedTicketsCategoryFilter')?.value || 'all').toLowerCase().trim();
      const selectedPrio = (document.getElementById('completedTicketsPriorityFilter')?.value || 'all').toLowerCase().trim();
      const sortMode = (document.getElementById('completedTicketsSortOrder')?.value || 'newest').toLowerCase().trim();
      const localQuery = (document.getElementById('completedTicketsSearchInput')?.value || '').trim().toLowerCase();
      const globalQ = getActiveUniversalSearchQuery();

      const allDone = sortTicketsByMode(
        (window.allTicketsData || []).filter(tk => normalizeTicketStatus(tk.status) === 'Done'),
        sortMode
      );

      const filtered = allDone.filter(tk => {
        const catNorm = String(tk.category || 'general').trim().toLowerCase();
        if (selectedCat !== 'all' && catNorm !== selectedCat) return false;
        const prioNorm = String(tk.priority || 'medium').trim().toLowerCase();
        if (selectedPrio !== 'all' && prioNorm !== selectedPrio) return false;
        const tkCode = `#MT-${String(tk.id || '').padStart(4, '0')}`;
        const dateStr = tk.created_at
          ? new Date(String(tk.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
          : '';
        const hay = `${tkCode} MT-${tk.id} ${tk.id} ${tk.tenant_name || ''} ${tk.unit_number || ''} ${tk.title || ''} ${tk.description || ''} ${tk.category || ''} ${tk.priority || ''} ${dateStr} ${tk.created_at || ''}`;
        if (localQuery && !matchesSearchTokens(hay, localQuery)) return false;
        if (globalQ && !matchesSearchTokens(hay, globalQ)) return false;
        return true;
      });

      if (allDone.length === 0) {
        if (countBadge) countBadge.textContent = 'Showing 0 Records';
        renderRcPaginationControls(pagEl, 0, 1, getResponsivePageSize(), () => {});
        completedTbody.innerHTML = `
          <tr id="emptyCompletedTicketsRow">
            <td colspan="7" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 14px;">
              <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;">${window.rcIcon('clipboard-list', 'w-8 h-8')}</div>
              <strong>No completed maintenance records yet.</strong>
              <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">Resolved tickets will be archived here for historical review.</div>
            </td>
          </tr>
        `;
        return;
      }

      if (filtered.length === 0) {
        if (countBadge) countBadge.textContent = `Showing 0 of ${allDone.length} Records`;
        renderRcPaginationControls(pagEl, 0, 1, getResponsivePageSize(), () => {});
        completedTbody.innerHTML = `
          <tr id="emptyCompletedTicketsRow">
            <td colspan="7" style="text-align: center; padding: 36px 14px; color: var(--text-muted); font-size: 13.5px;">
              <strong>No matching records found.</strong>
              <div style="margin-top: 6px;">
                <a href="javascript:void(0)" onclick="resetCompletedTicketsFilters()" style="color: #8C6D43; font-weight: 700; text-decoration: underline;">Reset search &amp; filters</a>
              </div>
            </td>
          </tr>
        `;
        return;
      }

      const pageSize = getResponsivePageSize();
      const pagInfo = renderRcPaginationControls(
        pagEl,
        filtered.length,
        ownerPaginationState.completedTickets,
        pageSize,
        (nextPage) => {
          ownerPaginationState.completedTickets = nextPage;
          renderCompletedTicketsView(false);
        }
      );
      ownerPaginationState.completedTickets = pagInfo.page;
      const pageItems = filtered.slice(pagInfo.startIdx, pagInfo.endIdx);

      if (countBadge) {
        countBadge.textContent = `Showing ${pagInfo.startIdx + 1}–${pagInfo.endIdx} of ${filtered.length} Records`;
      }

      completedTbody.innerHTML = pageItems.map(tk => {
        const unitStr = tk.unit_number || ('Unit ' + (tk.unit_id || ''));
        const prioLower = String(tk.priority || 'medium').toLowerCase();
        const prioLabel = prioLower.charAt(0).toUpperCase() + prioLower.slice(1);
        const dateStr = tk.created_at
          ? new Date(String(tk.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
          : '-';
        const descRaw = tk.description ? String(tk.description) : '';
        const descPreview = descRaw.length > 60 ? descRaw.slice(0, 57) + '...' : descRaw;

        return `
          <tr class="clickable-ticket-row ticket-record-row"
              id="ticket-row-${tk.id}"
              data-ticket-id="${tk.id}"
              style="border-bottom: 1px solid rgba(166, 180, 204, 0.15);"
              onclick="openTicketByIdFromCache(${tk.id})"
              title="Click to view maintenance ticket details">
            <td style="padding: 14px 16px; font-weight: 700; color: #56380E; white-space: nowrap;">#MT-${String(tk.id).padStart(4, '0')}</td>
            <td style="padding: 14px 16px; font-weight: 600; color: #0f172a; white-space: nowrap;">
              <div style="display: flex; align-items: center; gap: 9px;">
                ${renderJsTenantAvatarHtml(tk, tk.tenant_name || 'Tenant', 30)}
                <span>${escapeHtml(tk.tenant_name || '-')}</span>
              </div>
            </td>
            <td style="padding: 14px 16px; white-space: nowrap;">
              <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11px;">
                ${escapeHtml(unitStr)}
              </span>
            </td>
            <td style="padding: 14px 16px; max-width: 320px;">
              <div style="font-weight: 600; color: #1e293b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="${escapeHtml(tk.title || '')}">
                ${escapeHtml(tk.title || 'Maintenance Request')}
              </div>
              ${descPreview ? `<div style="font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px;" title="${escapeHtml(descRaw)}">${escapeHtml(descPreview)}</div>` : ''}
            </td>
            <td style="padding: 14px 16px; font-size: 12.5px; color: var(--text-muted); white-space: nowrap;">${escapeHtml(dateStr)}</td>
            <td style="padding: 14px 16px; white-space: nowrap;">
              <span class="clay-badge badge-${escapeHtml(prioLower)}" style="font-weight: 700; font-size: 11px; padding: 3px 8px;">
                ${escapeHtml(prioLabel)}
              </span>
            </td>
            <td style="padding: 14px 16px; white-space: nowrap;">
              <span id="ticket-badge-${tk.id}" class="clay-badge badge-done" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                ${escapeHtml(tk.status || 'Done')}
              </span>
            </td>
          </tr>
        `;
      }).join('');
    }

    function syncTicketCounters() {
      const all = window.allTicketsData || [];
      const activeTotal = all.filter(tk => normalizeTicketStatus(tk.status) !== 'Done').length;
      const completedCount = all.filter(tk => normalizeTicketStatus(tk.status) === 'Done').length;

      const activeBadge = document.getElementById('activeTicketCountBadge');
      const completedBadge = document.getElementById('completedTicketCountBadge');
      const overviewTickets = document.getElementById('overviewOpenTickets');
      if (activeBadge) activeBadge.textContent = activeTotal;
      if (completedBadge) completedBadge.textContent = completedCount;
      if (overviewTickets) overviewTickets.textContent = activeTotal;

      const navBtn = document.getElementById('navMaintenanceTickets');
      let sidebarBadge = document.getElementById('sidebarTicketCountBadge');
      if (activeTotal > 0) {
        if (!sidebarBadge && navBtn) {
          sidebarBadge = document.createElement('span');
          sidebarBadge.className = 'sidebar-rail-badge';
          sidebarBadge.id = 'sidebarTicketCountBadge';
          navBtn.appendChild(sidebarBadge);
        }
        if (sidebarBadge) {
          sidebarBadge.textContent = activeTotal;
          sidebarBadge.style.display = '';
        }
      } else if (sidebarBadge) {
        sidebarBadge.style.display = 'none';
      }

      if (typeof OWNER_SEARCH_TICKETS !== 'undefined' && Array.isArray(OWNER_SEARCH_TICKETS)) {
        OWNER_SEARCH_TICKETS.splice(0, OWNER_SEARCH_TICKETS.length, ...all);
      }
    }

    async function fetchMaintenanceTickets(preserveState = true) {
      try {
        const res = await fetch('api/ticket_api.php', { cache: 'no-store' });
        if (!res.ok) return;
        const data = await res.json();
        if (data && data.status === 'success' && Array.isArray(data.tickets)) {
          const normalized = sortTicketsNewestFirst(data.tickets.map(t => ({
            ...t,
            status: normalizeTicketStatus(t.status)
          })));
          const nextSnap = JSON.stringify(normalized);
          if (preserveState && nextSnap === lastTicketsSnapshot) {
            return;
          }
          lastTicketsSnapshot = nextSnap;
          window.allTicketsData = normalized;
          renderMaintenanceUnifiedView();
          renderCompletedTicketsView();
          syncTicketCounters();
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }
        }
      } catch (err) {}
    }

    // Direct Status Update
    async function updateTicketStatus(id, newStatus) {
      const idNum = parseInt(id, 10);
      const cachedTk = (window.allTicketsData || []).find(t => parseInt(t.id, 10) === idNum);
      if (cachedTk && normalizeTicketStatus(cachedTk.status) === 'Done') {
        showToast(`Ticket #MT-${String(id).padStart(4, '0')} is marked as Done and its status is permanently locked.`, 'warning');
        return;
      }
      const normStatus = normalizeTicketStatus(newStatus);

      try {
        const res = await fetch('api/ticket_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'update_status', ticket_id: parseInt(id, 10), status: normStatus })
        });
        const result = await res.json();
        if (result.status === 'success') {
          showToast(`Ticket #MT-${String(id).padStart(4, '0')} updated to ${normStatus}.`);
          moveTicketRowInDOM(id, normStatus);
        } else {
          showToast(result.message || 'Failed to update ticket status', 'error');
        }
      } catch (e) {
        showToast('Error updating ticket status', 'error');
      }
    }

    // Sync cached ticket state, unified view, Completed view, and badges
    function moveTicketRowInDOM(ticketId, status, replyNotes = null) {
      const idNum = parseInt(ticketId, 10);
      const normStatus = normalizeTicketStatus(status);
      const found = (window.allTicketsData || []).find(t => parseInt(t.id, 10) === idNum);
      if (found) {
        found.status = normStatus;
        if (replyNotes !== null) {
          found.resolution_notes = replyNotes;
        }
        found.resolved_at = normStatus === 'Done' ? new Date().toISOString() : null;
      }

      lastTicketsSnapshot = JSON.stringify(window.allTicketsData || []);
      renderMaintenanceUnifiedView();
      renderCompletedTicketsView();
      syncTicketCounters();
    }

    function updateTicket(id, status, cost) {
      updateTicketStatus(id, status);
    }

    // Render initial unified empty/wired view immediately from SSR payload
    renderMaintenanceUnifiedView();

    // =========================================================================
    // ANIMATED MAINTENANCE TICKET DETAILS MODAL
    // =========================================================================
    function openTicketDetailsModal(tk) {
      if (!tk) return;

      // 1. Identifiers and Header
      const idVal = tk.id;
      const ticketIdInput = document.getElementById('mdlTicketId');
      if (ticketIdInput) ticketIdInput.value = idVal;
      
      const badgeNumber = document.getElementById('mdlTicketNumberBadge');
      if (badgeNumber) badgeNumber.textContent = '#MT-' + String(idVal).padStart(4, '0');

      const titleEl = document.getElementById('mdlTicketTitle');
      if (titleEl) titleEl.textContent = tk.title || 'Maintenance Request';

      // 2. Submission Date
      let dateSub = '-';
      if (tk.created_at) {
        dateSub = new Date(tk.created_at.replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      }
      const dateSubEl = document.getElementById('mdlDateSubmitted');
      if (dateSubEl) dateSubEl.textContent = dateSub;

      // 3. Category & Priority Badges
      const catBadge = document.getElementById('mdlCategoryBadge');
      if (catBadge) {
        catBadge.textContent = 'Category: ' + (tk.category || 'General');
        catBadge.className = 'clay-badge badge-' + String(tk.category || 'general').toLowerCase();
      }

      const prioBadge = document.getElementById('mdlPriorityBadge');
      if (prioBadge) {
        const p = String(tk.priority || 'medium').toLowerCase();
        prioBadge.textContent = 'Priority: ' + p.charAt(0).toUpperCase() + p.slice(1);
        prioBadge.className = 'clay-badge badge-' + p;
      }

      // 4. Status Badge & Select
      const rawStatus = String(tk.status || '').toLowerCase().trim();
      const isCompleted = (rawStatus === 'done' || rawStatus === 'completed' || rawStatus === 'resolved' || rawStatus === 'closed');
      const normStatus = isCompleted
        ? 'Done'
        : ((rawStatus === 'on-going' || rawStatus === 'ongoing' || rawStatus === 'in_progress') ? 'On-Going' : 'Pending');

      const statusBadge = document.getElementById('mdlStatusBadge');
      if (statusBadge) {
        statusBadge.textContent = 'Status: ' + (isCompleted ? 'Completed' : normStatus);
        statusBadge.className = 'clay-badge ' + (isCompleted ? 'badge-done' : (normStatus === 'On-Going' ? 'badge-ongoing' : 'badge-pending'));
      }

      const headingIcon = document.getElementById('mdlStatusHeadingIcon');
      const headingText = document.getElementById('mdlStatusHeadingText');
      if (headingText) {
        headingText.textContent = isCompleted ? 'Maintenance Status & Remarks' : 'Update Maintenance Status';
      }
      if (headingIcon) {
        headingIcon.setAttribute('data-lucide', isCompleted ? 'check-circle-2' : 'settings');
      }

      const selStatus = document.getElementById('mdlSelectStatus');
      const statusHelpText = document.getElementById('mdlStatusHelpText');
      const statusLockedNotice = document.getElementById('mdlStatusLockedNotice');
      if (selStatus) {
        selStatus.value = normStatus;
        selStatus.disabled = isCompleted;
        if (isCompleted) {
          selStatus.classList.add('opacity-60', 'cursor-not-allowed');
          selStatus.setAttribute('aria-readonly', 'true');
        } else {
          selStatus.classList.remove('opacity-60', 'cursor-not-allowed');
          selStatus.removeAttribute('aria-readonly');
        }
      }
      if (statusHelpText) {
        statusHelpText.style.display = isCompleted ? 'none' : 'block';
      }
      if (statusLockedNotice) {
        statusLockedNotice.style.display = isCompleted ? 'flex' : 'none';
      }

      // 5. Tenant Info
      const ticketAvatarSlot = document.getElementById('mdlTicketTenantAvatarSlot');
      if (ticketAvatarSlot) {
        ticketAvatarSlot.innerHTML = renderJsTenantAvatarHtml(tk, tk.tenant_name || 'Tenant', 28);
      }
      const tenantNameEl = document.getElementById('mdlTenantName');
      if (tenantNameEl) tenantNameEl.textContent = tk.tenant_name || '-';

      const unitBadge = document.getElementById('mdlUnitBadge');
      if (unitBadge) unitBadge.textContent = tk.unit_number || '-';

      const tenantEmailEl = document.getElementById('mdlTenantEmail');
      if (tenantEmailEl) tenantEmailEl.textContent = tk.tenant_email || 'Not on file';

      // 6. Complete Issue Description
      const descEl = document.getElementById('mdlDescription');
      if (descEl) descEl.textContent = tk.description || tk.title || 'No additional description provided.';

      // 7. Resolution Notes (Owner Remarks / Instructions)
      const notesEl = document.getElementById('mdlResolutionNotes');
      if (notesEl) {
        const rawNotes = (tk.resolution_notes || '').trim();
        if (isCompleted) {
          notesEl.value = rawNotes;
          notesEl.readOnly = true;
          notesEl.disabled = true;
          notesEl.placeholder = rawNotes ? '' : 'No owner remarks provided.';
          notesEl.classList.add('opacity-75', 'cursor-not-allowed');
          notesEl.style.backgroundColor = '#f8fafc';
          notesEl.style.color = rawNotes ? '#1e293b' : '#64748b';
          notesEl.style.borderColor = 'rgba(166, 180, 204, 0.4)';
        } else {
          notesEl.value = rawNotes;
          notesEl.readOnly = false;
          notesEl.disabled = false;
          notesEl.placeholder = 'Add instructions, contractor notes, or an update for the tenant...';
          notesEl.classList.remove('opacity-75', 'cursor-not-allowed');
          notesEl.style.backgroundColor = '';
          notesEl.style.color = '';
          notesEl.style.borderColor = '';
        }
      }

      // 8. Action Buttons (Read-Only Close for Completed, Cancel + Save for Active)
      const activeActions = document.getElementById('mdlActiveActions');
      const completedActions = document.getElementById('mdlCompletedActions');
      const btnSave = document.getElementById('btnModalSubmitStatus');
      const btnCancel = document.getElementById('btnModalCancel');
      const btnCloseOnly = document.getElementById('btnModalCloseOnly');

      if (isCompleted) {
        if (activeActions) activeActions.style.display = 'none';
        if (btnSave) btnSave.style.display = 'none';
        if (btnCancel) btnCancel.style.display = 'none';
        if (completedActions) completedActions.style.display = 'flex';
        if (btnCloseOnly) btnCloseOnly.style.display = 'inline-flex';
      } else {
        if (activeActions) activeActions.style.display = 'flex';
        if (btnSave) btnSave.style.display = 'inline-flex';
        if (btnCancel) btnCancel.style.display = 'inline-flex';
        if (completedActions) completedActions.style.display = 'none';
        if (btnCloseOnly) btnCloseOnly.style.display = 'none';
      }

      // 8. Attached Photos Gallery
      const photosContainer = document.getElementById('mdlPhotosContainer');
      const noPhotosNotice = document.getElementById('mdlNoPhotosNotice');
      if (photosContainer) {
        photosContainer.innerHTML = '';
        const parsedPhotos = parseTicketPhotoPaths(tk.photo_path);
        if (parsedPhotos.length > 0) {
          if (noPhotosNotice) noPhotosNotice.style.display = 'none';
          photosContainer.style.display = 'flex';
          parsedPhotos.forEach((rawItem, idx) => {
            const resolved = resolveTicketPhotoUrl(rawItem);
            if (!resolved.primary) return;

            const photoLabel = parsedPhotos.length > 1 ? `Ticket Photo ${idx + 1}` : 'Ticket Attachment';
            const btnLabel = `View Photo${parsedPhotos.length > 1 ? ' ' + (idx + 1) : ''}`;
            let activeUrl = resolved.primary;
            let triedFallback = false;
            let isUnavailable = false;

            const card = document.createElement('div');
            card.style.cssText = 'width: 160px; border: 1.5px solid rgba(166,180,204,0.35); border-radius: 10px; overflow: hidden; background: #fff; box-shadow: 0 4px 10px rgba(0,0,0,0.06); text-align: center;';

            const thumbFrame = document.createElement('div');
            thumbFrame.style.cssText = 'width: 100%; height: 112px; position: relative; overflow: hidden; background: #FAF5EC; cursor: pointer; display: flex; align-items: center; justify-content: center;';
            thumbFrame.title = 'Click to view full-size photo';

            const imgEl = document.createElement('img');
            imgEl.alt = 'Ticket Attachment';
            imgEl.style.cssText = 'width: 100%; height: 100%; object-fit: cover; display: block; cursor: pointer;';

            const unavailEl = document.createElement('div');
            unavailEl.style.cssText = 'display: none; padding: 12px 8px; font-size: 12px; font-weight: 600; color: #7A6245; flex-direction: column; align-items: center; justify-content: center; gap: 4px; text-align: center;';
            unavailEl.innerHTML = `${window.rcIcon('image-off', 'w-4 h-4')}<span>Photo unavailable</span>`;

            const viewBtn = document.createElement('button');
            viewBtn.type = 'button';
            viewBtn.title = 'Click to view full-size photo';
            viewBtn.style.cssText = 'width: 100%; cursor: pointer; font-size: 11.5px; font-weight: 700; color: #56380E; padding: 7px 6px; background: #FDF7EC; border: 0; border-top: 1px solid rgba(166,180,204,0.2); display: flex; align-items: center; justify-content: center; gap: 4px;';
            viewBtn.innerHTML = `${window.rcIcon('zoom-in', 'w-3.5 h-3.5')} <span>${btnLabel}</span>`;

            const handleOpenPreview = (e) => {
              if (e) {
                e.preventDefault();
                e.stopPropagation();
              }
              if (isUnavailable) {
                if (typeof showToast === 'function') showToast('Photo unavailable.', 'warning');
                return;
              }
              openTicketPhotoLightbox(activeUrl, photoLabel);
            };

            imgEl.onerror = function() {
              if (!triedFallback && resolved.fallback && resolved.fallback !== activeUrl) {
                triedFallback = true;
                activeUrl = resolved.fallback;
                imgEl.src = activeUrl;
                return;
              }
              isUnavailable = true;
              imgEl.onerror = null;
              imgEl.style.display = 'none';
              unavailEl.style.display = 'flex';
              thumbFrame.style.cursor = 'default';
              thumbFrame.title = 'Photo unavailable';
              viewBtn.disabled = true;
              viewBtn.style.opacity = '0.55';
              viewBtn.style.cursor = 'not-allowed';
            };

            imgEl.onload = function() {
              isUnavailable = false;
              imgEl.style.display = 'block';
              unavailEl.style.display = 'none';
              thumbFrame.style.cursor = 'pointer';
            };

            imgEl.src = activeUrl;
            thumbFrame.addEventListener('click', handleOpenPreview);
            viewBtn.addEventListener('click', handleOpenPreview);

            thumbFrame.appendChild(imgEl);
            thumbFrame.appendChild(unavailEl);
            card.appendChild(thumbFrame);
            card.appendChild(viewBtn);
            photosContainer.appendChild(card);
          });
          if (photosContainer.children.length === 0) {
            photosContainer.style.display = 'none';
            if (noPhotosNotice) noPhotosNotice.style.display = 'block';
          }
        } else {
          photosContainer.style.display = 'none';
          if (noPhotosNotice) noPhotosNotice.style.display = 'block';
        }
      }

      // 9. Open Modal with Animation & Lock Body Scroll
      openModal('ticketDetailsModal');
    }

    function parseTicketPhotoPaths(rawPhotoPath) {
      if (!rawPhotoPath) return [];
      let items = [];
      if (Array.isArray(rawPhotoPath)) {
        items = rawPhotoPath;
      } else {
        const rawStr = String(rawPhotoPath).trim();
        if (!rawStr) return [];
        if (rawStr.startsWith('[') || rawStr.startsWith('{') || rawStr.startsWith('"')) {
          try {
            const parsed = JSON.parse(rawStr);
            if (Array.isArray(parsed)) {
              items = parsed;
            } else if (typeof parsed === 'string') {
              items = parsed.split(',');
            } else if (parsed && typeof parsed === 'object') {
              items = Object.values(parsed);
            }
          } catch (e) {
            items = rawStr.replace(/^\[|\]$/g, '').split(',');
          }
        } else if (/^data:image\//i.test(rawStr)) {
          items = [rawStr];
        } else {
          items = rawStr.split(',');
        }
      }
      return items
        .map(v => {
          if (v && typeof v === 'object') {
            v = v.url || v.path || v.src || v.filename || '';
          }
          return String(v || '').trim().replace(/^["']+|["']+$/g, '').trim();
        })
        .filter(Boolean);
    }

    function resolveTicketPhotoUrl(rawItem) {
      return resolveUploadMediaCandidate(rawItem, 'maintenance');
    }

    function decodeSafeSegment(seg) {
      try {
        return decodeURIComponent(seg);
      } catch (e) {
        return seg;
      }
    }

    function encodeRelativeSegments(pathStr) {
      return String(pathStr || '')
        .split('/')
        .filter(Boolean)
        .map(seg => encodeURIComponent(decodeSafeSegment(seg)))
        .join('/');
    }

    function openTicketPhotoLightbox(imageUrl, label = 'Ticket Attachment Preview') {
      const modal = document.getElementById('ticketPhotoLightboxModal');
      const img = document.getElementById('ticketPhotoLightboxImg');
      const empty = document.getElementById('ticketPhotoLightboxEmpty');
      const titleEl = document.getElementById('ticketPhotoLightboxTitle');
      if (!modal || !img) return;

      if (titleEl) {
        const span = titleEl.querySelector('span');
        if (span) span.textContent = label || 'Ticket Attachment Preview';
      }

      const showUnavailable = () => {
        img.onerror = null;
        img.onload = null;
        img.removeAttribute('src');
        img.style.display = 'none';
        if (empty) empty.style.display = 'block';
      };

      if (!imageUrl) {
        showUnavailable();
      } else {
        if (empty) empty.style.display = 'none';
        img.style.display = 'block';
        img.onerror = showUnavailable;
        img.onload = () => {
          img.style.display = 'block';
          if (empty) empty.style.display = 'none';
        };
        img.src = imageUrl;
      }

      openModal('ticketPhotoLightboxModal');
    }

    function closeTicketPhotoLightbox(fromCloseModal = false) {
      const modal = document.getElementById('ticketPhotoLightboxModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
      }
      const ticketModal = document.getElementById('ticketDetailsModal');
      const isTicketModalOpen = ticketModal && !ticketModal.classList.contains('hidden') && ticketModal.style.display !== 'none';
      document.body.style.overflow = isTicketModalOpen ? 'hidden' : '';
    }

    function closeTicketDetailsModal(fromCloseModal = false) {
      const modal = document.getElementById('ticketDetailsModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('ticketDetailsModal');
      }
    }

    function handleTicketModalBackdropClick(event) {
      if (event.target === document.getElementById('ticketDetailsModal')) {
        closeTicketDetailsModal();
      }
    }

    // Universal Escape key listener for closing modals
    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape' || e.keyCode === 27) {
        const reportPhotoLightbox = document.getElementById('reportPhotoLightboxModal');
        if (reportPhotoLightbox && (reportPhotoLightbox.classList.contains('open') || reportPhotoLightbox.classList.contains('active') || reportPhotoLightbox.style.display === 'flex')) {
          closeReportPhotoLightbox();
          return;
        }
        const photoLightbox = document.getElementById('ticketPhotoLightboxModal');
        if (photoLightbox && (photoLightbox.classList.contains('open') || photoLightbox.classList.contains('active') || photoLightbox.style.display === 'flex')) {
          closeTicketPhotoLightbox();
          return;
        }
        if (document.getElementById('ownerDeleteConfirmModal')?.classList.contains('open') || document.getElementById('ownerDeleteConfirmModal')?.classList.contains('active')) {
          closeOwnerDeleteConfirmModal();
          return;
        }
        if (document.getElementById('moveOutConfirmModal')?.classList.contains('open') || document.getElementById('moveOutConfirmModal')?.classList.contains('active')) {
          closeMoveOutConfirmModal();
          return;
        }
        const openBackdrops = document.querySelectorAll('.modal-backdrop.open, .modal-backdrop:not(.hidden):not([style*="display: none"])');
        if (openBackdrops.length > 0) {
          const topModal = openBackdrops[openBackdrops.length - 1];
          if (topModal && topModal.id && typeof window.closeModal === 'function') {
            window.closeModal(topModal.id);
          }
        }
      }
    });

    // Dedicated Status Update inside Modal
    async function submitModalStatusUpdate() {
      const btn = document.getElementById('btnModalSubmitStatus');
      const id = document.getElementById('mdlTicketId').value;
      const status = document.getElementById('mdlSelectStatus').value;
      const reply = document.getElementById('mdlResolutionNotes').value.trim();

      if (!id) return;

      const cachedTk = (window.allTicketsData || []).find(t => parseInt(t.id, 10) === parseInt(id, 10));
      const wasDone = cachedTk && (
        normalizeTicketStatus(cachedTk.status) === 'Done' ||
        ['done', 'completed', 'resolved', 'closed'].includes(String(cachedTk.status || '').toLowerCase().trim())
      );
      if (wasDone) {
        showToast('Completed maintenance requests are read-only and cannot be modified.', 'warning');
        return;
      }

      const origText = btn.innerHTML;
      btn.innerHTML = '<span>Saving...</span>';
      btn.disabled = true;

      try {
        const res = await fetch('api/ticket_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'reply_ticket',
            ticket_id: parseInt(id, 10),
            status: status,
            reply: reply
          })
        });
        const result = await res.json();
        if (result.status === 'success') {
          showToast(result.message || `Ticket #MT-${String(id).padStart(4, '0')} updated to ${status}.`);

          // Update modal status badge if still open
          const statusBadge = document.getElementById('mdlStatusBadge');
          if (statusBadge) {
            statusBadge.textContent = 'Status: ' + status;
            statusBadge.className = 'clay-badge ' + (status === 'Done' ? 'badge-done' : (status === 'On-Going' ? 'badge-ongoing' : 'badge-pending'));
          }

          // Immediately reflect in the Kanban board, Completed view, and ticket counters
          const savedNotes = result.ticket && typeof result.ticket.resolution_notes !== 'undefined'
            ? result.ticket.resolution_notes
            : (reply !== '' ? reply : null);
          moveTicketRowInDOM(id, status, savedNotes);
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }

          // Close modal
          closeTicketDetailsModal();
        } else {
          showToast(result.message || 'Failed to update ticket status', 'error');
        }
      } catch (err) {
        showToast('Error communicating with ticket service', 'error');
      } finally {
        btn.innerHTML = origText;
        btn.disabled = false;
      }
    }

    // Direct lookup helper (used by notifications and URL parameters)
    window.openTicketDetailsById = async function(ticketId) {
      const idNum = parseInt(ticketId, 10);
      if (typeof switchSection === 'function') {
        const navBtn = document.getElementById('navMaintenanceTickets');
        switchSection('sectionTickets', navBtn, false);
      }
      const cachedTk = (window.allTicketsData || []).find(t => parseInt(t.id, 10) === idNum);
      if (cachedTk) {
        const normStatus = normalizeTicketStatus(cachedTk.status);
        if (normStatus === 'Done') {
          switchTicketTab('completed');
        } else {
          handleActiveStatusDropdownChange(normStatus);
        }
        openTicketDetailsModal(cachedTk);
        return;
      }
      try {
        const res = await fetch(`api/ticket_api.php?ticket_id=${idNum}`);
        const data = await res.json();
        if (data.status === 'success' && data.ticket) {
          const normStatus = normalizeTicketStatus(data.ticket.status);
          if (normStatus === 'Done') {
            switchTicketTab('completed');
          } else {
            handleActiveStatusDropdownChange(normStatus);
          }
          openTicketDetailsModal(data.ticket);
        } else {
          showToast('Ticket not found', 'error');
        }
      } catch(err) {
        showToast('Error retrieving ticket details', 'error');
      }
    };

    // =========================================================================
    // GENERAL TENANT REPORTS MANAGEMENT (OWNER PORTAL)
    // =========================================================================
    window.allReportsData = <?= json_encode($tenantReports, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let currentReportFolderTab = 'pending';

    function switchReportTab(tab) {
      currentReportFolderTab = (tab === 'reviewed') ? 'reviewed' : 'pending';
      const pendingBtn = document.getElementById('btnTabPendingReports');
      const reviewedBtn = document.getElementById('btnTabReviewedReports');
      const pendingPane = document.getElementById('panePendingReports');
      const reviewedPane = document.getElementById('paneReviewedReports');
      const stateLabel = document.getElementById('reportsFolderStateLabel');
      const countPill = document.getElementById('reviewedReportsToolbarCount');
      const pendSearchWrap = document.getElementById('pendingReportsSearchWrap');
      const searchWrap = document.getElementById('reviewedReportsSearchWrap');
      const statusWrap = document.getElementById('reviewedReportsStatusWrap');
      const sortWrap = document.getElementById('reportsSortWrap');
      const resetBtn = document.getElementById('reviewedReportsResetBtn');

      const isReviewed = currentReportFolderTab === 'reviewed';
      if (pendingBtn) {
        pendingBtn.classList.toggle('active', !isReviewed);
        pendingBtn.setAttribute('aria-selected', !isReviewed ? 'true' : 'false');
      }
      if (reviewedBtn) {
        reviewedBtn.classList.toggle('active', isReviewed);
        reviewedBtn.setAttribute('aria-selected', isReviewed ? 'true' : 'false');
      }
      if (pendingPane) pendingPane.style.display = isReviewed ? 'none' : 'block';
      if (reviewedPane) reviewedPane.style.display = isReviewed ? 'block' : 'none';
      if (stateLabel) {
        stateLabel.textContent = isReviewed ? 'Reviewed Requests' : 'Pending Tenant Requests';
      }
      if (countPill) countPill.style.display = isReviewed ? 'inline-flex' : 'none';
      if (pendSearchWrap) pendSearchWrap.style.display = isReviewed ? 'none' : 'block';
      if (searchWrap) searchWrap.style.display = isReviewed ? 'block' : 'none';
      if (statusWrap) statusWrap.style.display = isReviewed ? 'inline-flex' : 'none';
      if (sortWrap) sortWrap.style.display = 'inline-flex';
      if (resetBtn) resetBtn.style.display = 'inline-flex';
    }

    function updateReportCounters() {
      const all = Array.isArray(window.allReportsData) ? window.allReportsData : [];
      const pending = all.filter(r => (r.status || 'Pending') === 'Pending');
      const reviewed = all.filter(r => (r.status || 'Pending') !== 'Pending');

      const pendBadge = document.getElementById('pendingReportsCountBadge');
      const revBadge = document.getElementById('reviewedReportsCountBadge');
      const sideBadge = document.getElementById('sidebarReportCountBadge');

      if (pendBadge) pendBadge.textContent = pending.length;
      if (revBadge) revBadge.textContent = reviewed.length;
      if (sideBadge) {
        sideBadge.textContent = pending.length;
        sideBadge.style.display = pending.length > 0 ? 'inline-flex' : 'none';
      }

      if (typeof OWNER_SEARCH_REPORTS !== 'undefined' && Array.isArray(OWNER_SEARCH_REPORTS)) {
        OWNER_SEARCH_REPORTS.splice(0, OWNER_SEARCH_REPORTS.length, ...all);
      }
    }

    function renderReportsCardGrid(gridEl, list, emptyTitle, emptySub) {
      if (!gridEl) return;
      gridEl.innerHTML = '';
      if (!list || list.length === 0) {
        gridEl.innerHTML = `
          <div class="kanban-empty-placeholder" style="grid-column: 1 / -1;">
            <span>${window.rcIcon('clipboard-list', 'w-7 h-7')}</span>
            <strong style="font-size: 13.5px; color: #302313;">${escapeHtml(emptyTitle)}</strong>
            <span>${escapeHtml(emptySub)}</span>
          </div>
        `;
        return;
      }

      list.forEach(rep => {
        const card = document.createElement('div');
        card.className = 'kanban-ticket-card';
        card.tabIndex = 0;
        card.setAttribute('role', 'button');

        const st = String(rep.status || 'Pending');
        const stSlug = st.toLowerCase();
        const unitText = rep.unit_number ? `UNIT ${String(rep.unit_number).toUpperCase()}` : 'UNIT -';
        const catText = rep.category || 'General Inquiry';
        const dateStr = rep.created_at
          ? new Date(String(rep.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
          : '-';

        card.innerHTML = `
          <div class="kanban-card-header">
            <span class="kanban-card-unit">${escapeHtml(unitText)}</span>
            <span class="report-status-pill report-status-pill--${escapeHtml(stSlug)}">${escapeHtml(st.toUpperCase())}</span>
          </div>
          <div style="margin-bottom: 6px;">
            <span class="report-category-pill">${escapeHtml(catText)}</span>
          </div>
          <div class="kanban-card-title" title="${escapeHtml(rep.subject || 'Tenant Request')}">${escapeHtml(rep.subject || 'Tenant Request')}</div>
          <div class="kanban-card-meta">
            <span style="display:inline-flex;align-items:center;gap:6px;min-width:0;">${renderJsTenantAvatarHtml(rep, rep.tenant_name || 'Tenant', 22)} <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${escapeHtml(rep.tenant_name || 'Tenant')}</span></span>
            <span>${escapeHtml(dateStr)}</span>
          </div>
        `;
        card.onclick = () => openReportDetailsModal(rep);
        card.onkeydown = (ev) => {
          if (ev.key === 'Enter' || ev.key === ' ') {
            ev.preventDefault();
            openReportDetailsModal(rep);
          }
        };
        gridEl.appendChild(card);
      });
    }

    function openReportByIdFromCache(reportId) {
      const idNum = parseInt(reportId, 10);
      const found = (Array.isArray(window.allReportsData) ? window.allReportsData : []).find(r => parseInt(r.id, 10) === idNum);
      if (found) {
        openReportDetailsModal(found);
      }
    }

    function renderReviewedReportsTable(tbodyEl, list, emptyTitle, emptySub) {
      if (!tbodyEl) return;
      if (!list || list.length === 0) {
        tbodyEl.innerHTML = `
          <tr id="emptyReviewedReportsRow">
            <td colspan="6" style="text-align: center; padding: 42px 14px; color: var(--text-muted); font-size: 14px;">
              <div style="margin-bottom: 8px; display: flex; justify-content: center; color: #94a3b8;">${window.rcIcon('clipboard-list', 'w-8 h-8')}</div>
              <strong>${escapeHtml(emptyTitle)}</strong>
              <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">${escapeHtml(emptySub)}</div>
            </td>
          </tr>
        `;
        return;
      }

      tbodyEl.innerHTML = list.map(rep => {
        const rawUnit = String(rep.unit_number || '').trim();
        const unitStr = rawUnit
          ? (/^unit\b/i.test(rawUnit) ? rawUnit : `Unit ${rawUnit}`)
          : 'Unassigned';
        const dateStr = rep.created_at
          ? new Date(String(rep.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
          : '-';
        const titleStr = String(rep.subject || rep.category || 'General Request').trim();
        const detailsRaw = String(rep.details || rep.category || '').trim();
        const detailsPreview = detailsRaw.length > 60 ? detailsRaw.slice(0, 57) + '...' : detailsRaw;

        const stNorm = String(rep.status || 'Approved').trim().toLowerCase();
        let badgeClass = 'badge-approved';
        let statusLabel = 'Approved';
        if (stNorm === 'rejected') {
          badgeClass = 'badge-rejected';
          statusLabel = 'Rejected';
        } else if (stNorm === 'acknowledged') {
          badgeClass = 'badge-open';
          statusLabel = 'Acknowledged';
        } else if (stNorm === 'approved') {
          badgeClass = 'badge-approved';
          statusLabel = 'Approved';
        } else {
          statusLabel = stNorm.charAt(0).toUpperCase() + stNorm.slice(1);
        }

        return `
          <tr class="clickable-ticket-row"
              data-report-id="${rep.id}"
              tabindex="0"
              role="button"
              style="border-bottom: 1px solid rgba(166, 180, 204, 0.15); cursor: pointer;"
              onclick="openReportByIdFromCache(${rep.id})"
              onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openReportByIdFromCache(${rep.id}); }"
              title="Click to view reviewed request details">
            <td style="padding: 14px 16px; font-weight: 700; color: #56380E; white-space: nowrap;">#GR-${String(rep.id).padStart(4, '0')}</td>
            <td style="padding: 14px 16px; font-weight: 600; color: #0f172a; white-space: nowrap;">
              <div style="display: flex; align-items: center; gap: 9px;">
                ${renderJsTenantAvatarHtml(rep, rep.tenant_name || 'Tenant', 30)}
                <span>${escapeHtml(rep.tenant_name || '-')}</span>
              </div>
            </td>
            <td style="padding: 14px 16px; white-space: nowrap;">
              <span class="clay-badge" style="background: #F3E4C6; color: #56380E; border: 1px solid rgba(181, 143, 83, 0.35); font-weight: 800; font-size: 11px;">
                ${escapeHtml(unitStr)}
              </span>
            </td>
            <td style="padding: 14px 16px; max-width: 320px;">
              <div style="font-weight: 600; color: #1e293b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="${escapeHtml(titleStr)}">
                ${escapeHtml(titleStr)}
              </div>
              ${detailsPreview ? `<div style="font-size: 12px; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px;" title="${escapeHtml(detailsRaw)}">${escapeHtml(detailsPreview)}</div>` : ''}
            </td>
            <td style="padding: 14px 16px; font-size: 12.5px; color: var(--text-muted); white-space: nowrap;">${escapeHtml(dateStr)}</td>
            <td style="padding: 14px 16px; white-space: nowrap;">
              <span class="clay-badge ${badgeClass}" style="font-weight: 700; font-size: 11.5px; padding: 4px 10px;">
                ${escapeHtml(statusLabel)}
              </span>
            </td>
          </tr>
        `;
      }).join('');
    }

    function resetReviewedReportsFilters() {
      const catEl = document.getElementById('reportsCategoryFilter');
      const statusEl = document.getElementById('reviewedReportsStatusFilter');
      const sortEl = document.getElementById('reportsSortOrder');
      const pendSearchEl = document.getElementById('pendingReportsSearchInput');
      const searchEl = document.getElementById('reviewedReportsSearchInput');
      if (catEl) catEl.value = 'ALL';
      if (statusEl) statusEl.value = 'all';
      if (sortEl) sortEl.value = 'newest';
      if (pendSearchEl) pendSearchEl.value = '';
      if (searchEl) searchEl.value = '';
      renderReportsFolderViews(true);
    }

    function renderReportsFolderViews(resetReviewedPage = false) {
      if (resetReviewedPage) ownerPaginationState.reviewedReports = 1;

      const all = Array.isArray(window.allReportsData) ? window.allReportsData : [];
      const filterEl = document.getElementById('reportsCategoryFilter');
      const catFilter = filterEl ? filterEl.value : 'ALL';
      const revStatusFilter = (document.getElementById('reviewedReportsStatusFilter')?.value || 'all').toLowerCase().trim();
      const sortOrder = (document.getElementById('reportsSortOrder')?.value || 'newest').toLowerCase().trim();
      const pendLocalQuery = (document.getElementById('pendingReportsSearchInput')?.value || '').trim().toLowerCase();
      const revLocalQuery = (document.getElementById('reviewedReportsSearchInput')?.value || '').trim().toLowerCase();
      const globalQ = getActiveUniversalSearchQuery();

      const matchesCat = (r) => {
        if (catFilter === 'ALL') return true;
        const rCat = String(r.category || '').trim().toLowerCase();
        const fCat = String(catFilter).trim().toLowerCase();
        if (fCat === 'others' || fCat === 'other...' || fCat === 'other') {
          return rCat === 'others' || rCat.startsWith('others:') || rCat.startsWith('other');
        }
        if (rCat === fCat) return true;
        if (fCat === 'unit customization' && rCat.includes('customization')) return true;
        if (fCat === 'pet addition' && rCat.includes('pet')) return true;
        if (fCat === 'additional occupant' && rCat.includes('occupant')) return true;
        return false;
      };
      const matchesRepQuery = (r, q) => {
        if (!q) return true;
        const repCode = `#GR-${String(r.id || '').padStart(4, '0')}`;
        const dateStr = r.created_at
          ? new Date(String(r.created_at).replace(' ', 'T')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
          : '';
        return matchesSearchTokens(`${repCode} GR-${r.id} ${r.id} ${r.tenant_name || ''} ${r.unit_number || ''} ${r.category || ''} ${r.subject || ''} ${r.details || ''} ${r.status || ''} ${dateStr}`, q);
      };
      const sortReports = (arr) => {
        return [...arr].sort((a, b) => {
          if (sortOrder === 'tenant_asc') {
            return String(a.tenant_name || '').localeCompare(String(b.tenant_name || ''));
          }
          const tA = Date.parse(String(a?.created_at || '').replace(' ', 'T')) || 0;
          const tB = Date.parse(String(b?.created_at || '').replace(' ', 'T')) || 0;
          if (tA !== tB) return sortOrder === 'oldest' ? (tA - tB) : (tB - tA);
          return sortOrder === 'oldest' ? ((parseInt(a.id, 10) || 0) - (parseInt(b.id, 10) || 0)) : ((parseInt(b.id, 10) || 0) - (parseInt(a.id, 10) || 0));
        });
      };

      const pendingList = sortReports(all.filter(r =>
        (r.status || 'Pending') === 'Pending'
        && matchesCat(r)
        && matchesRepQuery(r, pendLocalQuery)
        && matchesRepQuery(r, globalQ)
      ));
      const allReviewedInCat = all.filter(r => (r.status || 'Pending') !== 'Pending' && matchesCat(r));
      const reviewedFiltered = sortReports(allReviewedInCat.filter(r => {
        const stLower = String(r.status || '').trim().toLowerCase();
        if (revStatusFilter !== 'all' && stLower !== revStatusFilter) return false;
        return matchesRepQuery(r, revLocalQuery) && matchesRepQuery(r, globalQ);
      }));

      const hasPendingFilter = Boolean(pendLocalQuery || globalQ || catFilter !== 'ALL');
      renderReportsCardGrid(
        document.getElementById('reportsPendingGrid'),
        pendingList,
        hasPendingFilter ? 'No matching records found.' : 'No pending tenant requests',
        hasPendingFilter ? 'Try adjusting your search or category filter.' : 'New tenant requests will appear here for review.'
      );

      const revTbody = document.getElementById('reviewedReportsTableBody');
      const revPagEl = document.getElementById('reviewedReportsPagination');
      const revCountBadge = document.getElementById('reviewedReportsToolbarCount');
      const pageSize = getResponsivePageSize();

      if (allReviewedInCat.length === 0) {
        if (revCountBadge) revCountBadge.textContent = 'Showing 0 Records';
        renderRcPaginationControls(revPagEl, 0, 1, pageSize, () => {});
        renderReviewedReportsTable(
          revTbody,
          [],
          'No reviewed tenant requests yet',
          catFilter === 'ALL' ? 'Approved and rejected requests appear here.' : `No reviewed requests under "${catFilter}".`
        );
      } else if (reviewedFiltered.length === 0) {
        if (revCountBadge) revCountBadge.textContent = `Showing 0 of ${allReviewedInCat.length} Records`;
        renderRcPaginationControls(revPagEl, 0, 1, pageSize, () => {});
        if (revTbody) {
          revTbody.innerHTML = `
            <tr id="emptyReviewedReportsRow">
              <td colspan="6" style="text-align: center; padding: 36px 14px; color: var(--text-muted); font-size: 13.5px;">
                <strong>No matching records found.</strong>
                <div style="margin-top: 6px;">
                  <a href="javascript:void(0)" onclick="resetReviewedReportsFilters()" style="color: #8C6D43; font-weight: 700; text-decoration: underline;">Reset search &amp; filters</a>
                </div>
              </td>
            </tr>
          `;
        }
      } else {
        const pagInfo = renderRcPaginationControls(
          revPagEl,
          reviewedFiltered.length,
          ownerPaginationState.reviewedReports,
          pageSize,
          (nextPage) => {
            ownerPaginationState.reviewedReports = nextPage;
            renderReportsFolderViews(false);
          }
        );
        ownerPaginationState.reviewedReports = pagInfo.page;
        if (revCountBadge) {
          revCountBadge.textContent = `Showing ${pagInfo.startIdx + 1}–${pagInfo.endIdx} of ${reviewedFiltered.length} Records`;
        }
        renderReviewedReportsTable(
          revTbody,
          reviewedFiltered.slice(pagInfo.startIdx, pagInfo.endIdx),
          'No reviewed tenant requests yet',
          'Approved and rejected requests appear here.'
        );
      }

      updateReportCounters();
    }

    async function fetchTenantReports(silent = true) {
      try {
        const res = await fetch('api/report_api.php');
        const data = await res.json();
        if (data.status === 'success' && Array.isArray(data.reports)) {
          window.allReportsData = data.reports;
          renderReportsFolderViews();
        }
      } catch (err) {
        if (!silent) showToast('Failed to fetch tenant requests', 'error');
      }
    }

    function openReportDetailsModal(rep) {
      const modal = document.getElementById('reportDetailsModal');
      if (!modal || !rep) return;
      window.currentViewingReport = rep;

      const st = String(rep.status || 'Pending');
      const stSlug = st.toLowerCase().trim();
      const isReviewed = (stSlug !== 'pending' && stSlug !== 'open') || Boolean(rep.reviewed_at && String(rep.reviewed_at).trim() !== '');

      document.getElementById('mdlReportId').value = rep.id || '';
      document.getElementById('mdlReportIdBadge').textContent = `#GR-${String(rep.id || 0).padStart(4, '0')}`;
      document.getElementById('mdlReportCategory').textContent = rep.category || 'General Inquiry';

      const pillEl = document.getElementById('mdlReportStatusPill');
      pillEl.textContent = st.toUpperCase();
      pillEl.className = `report-status-pill report-status-pill--${stSlug}`;

      document.getElementById('mdlReportSubject').textContent = rep.subject || 'General Request';
      const createdFmt = rep.created_at
        ? new Date(String(rep.created_at).replace(' ', 'T')).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
        : '-';
      document.getElementById('mdlReportDate').textContent = `Submitted on ${createdFmt}`;

      const tName = rep.tenant_name || 'Resident';
      const tInitial = tName.trim().charAt(0).toUpperCase() || 'T';
      const avatarEl = document.getElementById('mdlReportTenantAvatar');
      if (avatarEl) {
        const avatarSrc = resolveReportTenantAvatarUrl(rep);
        avatarEl.innerHTML = '';
        if (avatarSrc) {
          const avImg = document.createElement('img');
          avImg.src = avatarSrc;
          avImg.alt = tName;
          avImg.style.cssText = 'width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: block;';
          avImg.onerror = function() {
            avImg.onerror = null;
            avatarEl.innerHTML = '';
            avatarEl.textContent = tInitial;
          };
          avatarEl.appendChild(avImg);
        } else {
          avatarEl.textContent = tInitial;
        }
      }
      document.getElementById('mdlReportTenantName').textContent = tName;

      const rawUnit = String(rep.unit_number || '').trim();
      const formattedUnit = rawUnit
        ? (/^unit\b/i.test(rawUnit) ? rawUnit : `Unit ${rawUnit}`)
        : 'Unassigned';
      document.getElementById('mdlReportUnitBadge').textContent = formattedUnit;
      document.getElementById('mdlReportTenantMeta').textContent = [rep.tenant_phone || '', rep.tenant_email || ''].filter(Boolean).join(' • ') || 'Registered Tenant';
      document.getElementById('mdlReportDetails').textContent = rep.details || 'No details provided.';

      const attSec = document.getElementById('mdlReportAttachmentsSection');
      const attCont = document.getElementById('mdlReportAttachmentsContainer');
      const noAttNotice = document.getElementById('mdlReportNoAttachmentsNotice');
      attCont.innerHTML = '';
      if (attSec) attSec.style.display = 'block';
      const reportFiles = typeof parseTicketPhotoPaths === 'function'
        ? parseTicketPhotoPaths(rep.attachment_path)
        : String(rep.attachment_path || '').split(',').map(s => s.trim()).filter(Boolean);

      if (reportFiles.length > 0) {
        attCont.style.display = 'flex';
        if (noAttNotice) noAttNotice.style.display = 'none';
        reportFiles.forEach((rawSrc, idx) => {
          const resolved = resolveReportAttachmentUrl(rawSrc);
          if (!resolved.primary) return;

          const ext = extractMediaExtension(rawSrc, resolved.primary);
          const isDoc = ['pdf', 'doc', 'docx'].includes(ext);

          if (isDoc) {
            const fileName = decodeSafeSegment(String(rawSrc).split('?')[0].split('/').pop() || 'Attachment');
            const isPdf = ext === 'pdf';
            const link = document.createElement('a');
            link.href = resolved.primary;
            link.target = '_blank';
            link.rel = 'noopener';
            link.style.cssText = 'display:inline-flex;align-items:center;gap:6px;padding:8px 12px;border-radius:10px;background:#FFF9EE;border:1.5px solid #B89B72;color:#56380E;font-size:12px;font-weight:700;text-decoration:none;cursor:pointer;';
            link.innerHTML = `${window.rcIcon('file-text', 'w-4 h-4')} <span>${isPdf ? 'Open PDF' : escapeHtml(fileName)}</span>`;
            attCont.appendChild(link);
            return;
          }

          let activeUrl = resolved.primary;
          let triedFallback = false;
          let isUnavailable = false;
          const label = reportFiles.length > 1 ? `Supporting Photo ${idx + 1}` : 'Supporting Photo Preview';

          const thumbCard = document.createElement('div');
          thumbCard.style.cssText = 'width: 90px; height: 90px; border-radius: 10px; overflow: hidden; border: 1.5px solid #B89B72; background: #FAF5EC; box-shadow: 0 3px 10px rgba(74,55,40,0.1); cursor: pointer; position: relative; display: flex; align-items: center; justify-content: center; flex-shrink: 0; text-decoration: none; transition: transform 0.15s ease, box-shadow 0.15s ease;';
          thumbCard.title = 'Click to view full photo';

          const img = document.createElement('img');
          img.alt = 'Supporting Photo';
          img.style.cssText = 'width: 100%; height: 100%; object-fit: cover; display: block;';

          const unavailEl = document.createElement('div');
          unavailEl.style.cssText = 'display: none; flex-direction: column; align-items: center; justify-content: center; gap: 3px; padding: 6px; text-align: center; font-size: 10.5px; font-weight: 700; color: #7A6245;';
          unavailEl.innerHTML = `${window.rcIcon('image-off', 'w-4 h-4')}<span>Photo unavailable</span>`;

          img.onerror = function() {
            if (!triedFallback && resolved.fallback && resolved.fallback !== activeUrl) {
              triedFallback = true;
              activeUrl = resolved.fallback;
              img.src = activeUrl;
              return;
            }
            isUnavailable = true;
            img.onerror = null;
            img.style.display = 'none';
            unavailEl.style.display = 'flex';
            thumbCard.style.cursor = 'default';
            thumbCard.title = 'Photo unavailable';
          };

          img.onload = function() {
            isUnavailable = false;
            img.style.display = 'block';
            unavailEl.style.display = 'none';
            thumbCard.style.cursor = 'pointer';
          };

          thumbCard.addEventListener('mouseenter', () => {
            if (!isUnavailable) {
              thumbCard.style.transform = 'scale(1.03)';
              thumbCard.style.boxShadow = '0 6px 14px rgba(74,55,40,0.2)';
            }
          });
          thumbCard.addEventListener('mouseleave', () => {
            thumbCard.style.transform = 'scale(1)';
            thumbCard.style.boxShadow = '0 3px 10px rgba(74,55,40,0.1)';
          });
          thumbCard.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (isUnavailable) {
              if (typeof showToast === 'function') showToast('Photo unavailable.', 'warning');
              return;
            }
            openReportPhotoLightbox(activeUrl, label, resolved.fallback);
          });

          img.src = activeUrl;
          thumbCard.appendChild(img);
          thumbCard.appendChild(unavailEl);
          attCont.appendChild(thumbCard);
        });
        if (attCont.children.length === 0) {
          attCont.style.display = 'none';
          if (noAttNotice) noAttNotice.style.display = 'block';
        }
      } else {
        attCont.style.display = 'none';
        if (noAttNotice) noAttNotice.style.display = 'block';
      }

      // Owner Remarks & Conditional Action Buttons
      const remarksEl = document.getElementById('mdlReportRemarks');
      const actionBtns = document.getElementById('mdlReportActionButtons');
      const reviewedActions = document.getElementById('mdlReportReviewedActions');
      const btnCloseOnly = document.getElementById('btnReportCloseOnly');
      const rawRemarks = String(rep.owner_remarks || '').trim();

      if (isReviewed) {
        if (actionBtns) actionBtns.style.display = 'none';
        if (reviewedActions) reviewedActions.style.display = 'flex';
        if (btnCloseOnly) btnCloseOnly.style.display = 'inline-flex';
        if (remarksEl) {
          remarksEl.value = rawRemarks;
          remarksEl.readOnly = true;
          remarksEl.disabled = true;
          remarksEl.placeholder = rawRemarks ? '' : 'No owner remarks provided.';
          remarksEl.style.backgroundColor = '#f8fafc';
          remarksEl.style.cursor = 'default';
          remarksEl.style.color = rawRemarks ? '#1e293b' : '#64748b';
          remarksEl.style.borderColor = 'rgba(166, 180, 204, 0.4)';
        }
      } else {
        if (actionBtns) actionBtns.style.display = '';
        if (reviewedActions) reviewedActions.style.display = 'none';
        if (btnCloseOnly) btnCloseOnly.style.display = 'none';
        if (remarksEl) {
          remarksEl.value = rawRemarks;
          remarksEl.readOnly = false;
          remarksEl.disabled = false;
          remarksEl.placeholder = 'Write approval conditions, lease addendum notes, or reason for rejection...';
          remarksEl.style.backgroundColor = '';
          remarksEl.style.cursor = '';
          remarksEl.style.color = '';
          remarksEl.style.borderColor = '';
        }
      }

      const revMeta = document.getElementById('mdlReportReviewedMeta');
      if (rep.reviewed_at) {
        const revFmt = formatManilaDateTimeClient(rep.reviewed_at);
        revMeta.textContent = `Reviewed on ${revFmt}${rep.reviewer_name ? ' by ' + rep.reviewer_name : ''}`;
      } else {
        revMeta.textContent = 'Not yet reviewed';
      }

      openModal('reportDetailsModal');
    }

    function resolveReportTenantAvatarUrl(rep) {
      return resolveTenantAvatarSrc(rep);
    }

    function resolveReportAttachmentUrl(rawItem) {
      return resolveUploadMediaCandidate(rawItem, 'reports');
    }

    function openReportPhotoLightbox(imageUrl, label = 'Supporting Photo Preview', fallbackUrl = '') {
      const modal = document.getElementById('reportPhotoLightboxModal');
      const img = document.getElementById('reportPhotoLightboxImg');
      const empty = document.getElementById('reportPhotoLightboxEmpty');
      const titleEl = document.getElementById('reportPhotoLightboxTitle');
      if (!modal || !img) return;

      if (titleEl) {
        const span = titleEl.querySelector('span');
        if (span) span.textContent = label || 'Supporting Photo Preview';
      }

      const showUnavailable = () => {
        img.onerror = null;
        img.onload = null;
        img.removeAttribute('src');
        img.style.display = 'none';
        if (empty) empty.style.display = 'block';
      };

      if (!imageUrl) {
        showUnavailable();
      } else {
        if (empty) empty.style.display = 'none';
        img.style.display = 'block';
        let triedFallback = false;
        img.onerror = () => {
          if (!triedFallback && fallbackUrl && fallbackUrl !== img.getAttribute('src')) {
            triedFallback = true;
            img.src = fallbackUrl;
            return;
          }
          showUnavailable();
        };
        img.onload = () => {
          img.style.display = 'block';
          if (empty) empty.style.display = 'none';
        };
        img.src = imageUrl;
      }

      openModal('reportPhotoLightboxModal');
    }

    function closeReportPhotoLightbox(fromCloseModal = false) {
      const modal = document.getElementById('reportPhotoLightboxModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
      }
      const reportModal = document.getElementById('reportDetailsModal');
      const isReportModalOpen = reportModal && !reportModal.classList.contains('hidden') && reportModal.style.display !== 'none';
      document.body.style.overflow = isReportModalOpen ? 'hidden' : '';
    }

    function closeReportDetailsModal(fromCloseModal = false) {
      const modal = document.getElementById('reportDetailsModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('reportDetailsModal');
      }
    }

    function handleReportModalBackdropClick(event) {
      if (event.target === document.getElementById('reportDetailsModal')) {
        closeReportDetailsModal();
      }
    }

    async function handleReportDecision(decision) {
      if (window.currentViewingReport) {
        const curSt = String(window.currentViewingReport.status || 'Pending').toLowerCase().trim();
        const curIsReviewed = (curSt !== 'pending' && curSt !== 'open') || Boolean(window.currentViewingReport.reviewed_at && String(window.currentViewingReport.reviewed_at).trim() !== '');
        if (curIsReviewed) {
          showToast('This report has already been reviewed and cannot be modified.', 'warning');
          return;
        }
      }
      const id = document.getElementById('mdlReportId').value;
      const remarks = document.getElementById('mdlReportRemarks').value.trim();
      if (!id) return;

      const btns = [
        document.getElementById('btnReportApprove'),
        document.getElementById('btnReportReject')
      ].filter(Boolean);
      btns.forEach(b => { b.disabled = true; });

      try {
        const res = await fetch('api/report_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'review_report',
            report_id: parseInt(id, 10),
            status: decision,
            owner_remarks: remarks
          })
        });
        const result = await res.json();
        if (res.ok && result.status === 'success' && result.report) {
          showToast(result.message || `Report #GR-${String(id).padStart(4, '0')} marked ${decision}.`);
          const updated = result.report;
          const idx = (window.allReportsData || []).findIndex(r => parseInt(r.id, 10) === parseInt(id, 10));
          if (idx >= 0) {
            window.allReportsData[idx] = updated;
          } else if (Array.isArray(window.allReportsData)) {
            window.allReportsData.unshift(updated);
          }
          renderReportsFolderViews();
          closeReportDetailsModal();
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }
        } else {
          showToast(result.message || 'Failed to update report status', 'error');
        }
      } catch (err) {
        showToast('Error communicating with report service', 'error');
      } finally {
        btns.forEach(b => { b.disabled = false; });
      }
    }

    window.openReportDetailsById = async function(reportId) {
      const idNum = parseInt(reportId, 10);
      if (typeof switchSection === 'function') {
        const navBtn = document.getElementById('navTenantReports');
        switchSection('sectionReports', navBtn, false);
      }
      const cached = (window.allReportsData || []).find(r => parseInt(r.id, 10) === idNum);
      if (cached) {
        switchReportTab((cached.status || 'Pending') === 'Pending' ? 'pending' : 'reviewed');
        openReportDetailsModal(cached);
        return;
      }
      try {
        const res = await fetch(`api/report_api.php?report_id=${idNum}`);
        const data = await res.json();
        if (data.status === 'success' && data.report) {
          switchReportTab((data.report.status || 'Pending') === 'Pending' ? 'pending' : 'reviewed');
          openReportDetailsModal(data.report);
        } else {
          showToast('Report not found', 'error');
        }
      } catch (err) {
        showToast('Error retrieving report details', 'error');
      }
    };

    // Forwarding functions for backwards compatibility
    window.openTicketDetailPage = openTicketDetailsModal;
    window.closeTicketDetailPage = closeTicketDetailsModal;
    window.submitTicketStatusUpdateFromPage = submitModalStatusUpdate;
    function openTicketReplyModal(id, title, tenant, unit, status, cost, notes) {
      openTicketDetailsModal({
        id: id,
        title: title,
        tenant_name: tenant,
        unit_number: unit,
        status: status,
        resolution_notes: notes,
        category: 'General',
        priority: 'medium',
        description: notes || title
      });
    }
    function closeTicketReplyModal() {
      closeTicketDetailsModal();
    }
    function submitTicketReply() {
      return submitModalStatusUpdate();
    }

    // Rent Due Announcement Modal Controls
    function openAnnouncementModal() {
      document.getElementById('announcementForm').reset();
      document.getElementById('announcementUnitsContainer').style.display = 'none';
      openModal('announcementModal');
    }

    function closeAnnouncementModal(fromCloseModal = false) {
      const modal = document.getElementById('announcementModal');
      if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('open', 'active');
        modal.style.display = 'none';
        modal.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('announcementModal');
      }
    }

    function toggleAnnouncementUnitSelector(val) {
      const container = document.getElementById('announcementUnitsContainer');
      if (container) {
        container.style.display = (val === 'selected') ? 'block' : 'none';
      }
    }

    async function submitAnnouncement() {
      const btn = document.getElementById('btnSubmitAnnouncement');
      const title = document.getElementById('announcementTitle').value.trim();
      const dueDate = document.getElementById('announcementDueDate').value;
      const targetType = document.getElementById('announcementTargetType').value;
      const message = document.getElementById('announcementMessage').value.trim();

      if (!title || !message) {
        showToast('Please fill in title and message.', 'error');
        return;
      }

      let selectedUnits = [];
      if (targetType === 'selected') {
        const checked = document.querySelectorAll('input[name="announcement_units[]"]:checked');
        checked.forEach(cb => selectedUnits.push(parseInt(cb.value)));
        if (selectedUnits.length === 0) {
          showToast('Please select at least one unit.', 'error');
          return;
        }
      }

      const origText = btn.innerHTML;
      btn.innerHTML = 'Sending Emails...';
      btn.disabled = true;

      try {
        const res = await fetch('api/announcement_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            title: title,
            due_date: dueDate,
            target_type: targetType,
            target_units: selectedUnits,
            message: message
          })
        });
        const result = await res.json();
        if (result.status === 'success') {
          showToast(result.message);
          closeAnnouncementModal();
        } else {
          showToast(result.message || 'Failed to send announcement', 'error');
        }
      } catch (e) {
        showToast('Network error while sending announcement', 'error');
      } finally {
        btn.innerHTML = origText;
        btn.disabled = false;
      }
    }

    // =========================================================================
    // PAYMENT VERIFICATION & AUDIT MODAL CONTROLS & FILTERING
    // =========================================================================
    let allPaymentsData = <?= json_encode($payments) ?>;
    let isPaymentVerificationInProgress = false;
    let currentViewingPayment = null;
    let currentPaymentFolderTab = 'pending';

    function switchPaymentTab(tab) {
      currentPaymentFolderTab = (tab === 'history') ? 'history' : 'pending';
      const pendingBtn = document.getElementById('btnTabPendingPayments');
      const historyBtn = document.getElementById('btnTabPaymentHistory');
      const pendingPane = document.getElementById('panePendingPayments');
      const historyPane = document.getElementById('panePaymentHistory');

      const isHistory = currentPaymentFolderTab === 'history';
      if (pendingBtn) {
        pendingBtn.classList.toggle('active', !isHistory);
        pendingBtn.setAttribute('aria-selected', !isHistory ? 'true' : 'false');
      }
      if (historyBtn) {
        historyBtn.classList.toggle('active', isHistory);
        historyBtn.setAttribute('aria-selected', isHistory ? 'true' : 'false');
      }
      if (pendingPane) pendingPane.style.display = isHistory ? 'none' : 'block';
      if (historyPane) historyPane.style.display = isHistory ? 'block' : 'none';
    }

    function applyPendingPaymentFilters(resetPage = false) {
      if (resetPage) ownerPaginationState.pendingPayments = 1;

      const filterType = (document.getElementById('pendingPaymentsFilter')?.value || 'all').toLowerCase();
      const sortOrder = (document.getElementById('pendingPaymentsSortOrder')?.value || 'newest').toLowerCase();
      const localQ = (document.getElementById('pendingPaymentsSearchInput')?.value || '').trim().toLowerCase();
      const globalQ = getActiveUniversalSearchQuery();

      const tbody = document.getElementById('pendingVerificationTableBody');
      const rows = Array.from(document.querySelectorAll('#pendingVerificationTableBody tr.pending-verification-row'));
      const matchedRows = [];

      rows.forEach(row => {
        const payType = (row.getAttribute('data-pay-type') || 'rent').toLowerCase();
        const timeliness = (row.getAttribute('data-timeliness') || 'ontime').toLowerCase();
        const hay = (row.getAttribute('data-search') || row.textContent || '').toLowerCase();

        let typeMatch = true;
        if (filterType === 'ontime') typeMatch = timeliness === 'ontime';
        else if (filterType === 'late') typeMatch = timeliness === 'late';
        else if (filterType === 'rent') typeMatch = payType === 'rent';
        else if (filterType === 'advance') typeMatch = payType === 'advance payment';
        else if (filterType === 'deposit') typeMatch = payType === 'advance deposit';

        const qMatch = (!localQ || matchesSearchTokens(hay, localQ)) && (!globalQ || matchesSearchTokens(hay, globalQ));

        if (typeMatch && qMatch) {
          matchedRows.push(row);
        } else {
          row.style.display = 'none';
        }
      });

      matchedRows.sort((a, b) => {
        if (sortOrder === 'tenant_asc') {
          return (a.getAttribute('data-tenant-name') || '').localeCompare(b.getAttribute('data-tenant-name') || '');
        }
        if (sortOrder === 'amount_desc' || sortOrder === 'amount_asc') {
          const amtA = parseFloat(a.getAttribute('data-sort-amount') || '0') || 0;
          const amtB = parseFloat(b.getAttribute('data-sort-amount') || '0') || 0;
          if (amtA !== amtB) return sortOrder === 'amount_asc' ? (amtA - amtB) : (amtB - amtA);
        }
        const dtA = parseInt(a.getAttribute('data-sort-date') || '0', 10) || 0;
        const dtB = parseInt(b.getAttribute('data-sort-date') || '0', 10) || 0;
        if (dtA !== dtB) return sortOrder === 'oldest' ? (dtA - dtB) : (dtB - dtA);
        const idA = parseInt(a.getAttribute('data-id') || '0', 10) || 0;
        const idB = parseInt(b.getAttribute('data-id') || '0', 10) || 0;
        return sortOrder === 'oldest' ? (idA - idB) : (idB - idA);
      });

      if (tbody && matchedRows.length > 0) {
        const emptyNoRes = document.getElementById('pendingPaymentsNoFilterResultsRow');
        matchedRows.forEach(row => tbody.appendChild(row));
        if (emptyNoRes) tbody.appendChild(emptyNoRes);
      }

      const pagEl = document.getElementById('pendingPaymentsPagination');
      const pageSize = getResponsivePageSize();
      const pagInfo = renderRcPaginationControls(
        pagEl,
        matchedRows.length,
        ownerPaginationState.pendingPayments,
        pageSize,
        (nextPage) => {
          ownerPaginationState.pendingPayments = nextPage;
          applyPendingPaymentFilters(false);
        }
      );
      ownerPaginationState.pendingPayments = pagInfo.page;

      matchedRows.forEach((row, idx) => {
        const inPage = idx >= pagInfo.startIdx && idx < pagInfo.endIdx;
        row.style.display = inPage ? '' : 'none';
      });

      const emptyRow = document.getElementById('pendingPaymentsNoFilterResultsRow');
      if (emptyRow) {
        emptyRow.style.display = (matchedRows.length === 0 && rows.length > 0) ? '' : 'none';
      }

      const badge = document.getElementById('pendingVerificationStatusBadge');
      if (badge && rows.length > 0) {
        badge.textContent = matchedRows.length === 1
          ? '1 payment waiting for approval'
          : `${matchedRows.length} payments waiting for approval`;
      }
    }

    function resetPendingPaymentFilters() {
      const fEl = document.getElementById('pendingPaymentsFilter');
      const soEl = document.getElementById('pendingPaymentsSortOrder');
      const sEl = document.getElementById('pendingPaymentsSearchInput');
      if (fEl) fEl.value = 'all';
      if (soEl) soEl.value = 'newest';
      if (sEl) sEl.value = '';
      applyPendingPaymentFilters(true);
    }

    // Filter payments ledger table by Status, Month, Year, Sort, Search & Responsive Pagination
    function applyPaymentFilters(resetPage = false) {
      if (resetPage) ownerPaginationState.paymentHistory = 1;

      const selectedStatus = (document.getElementById('paymentFilterStatus')?.value || 'all').toLowerCase();
      const selectedMonth = document.getElementById('paymentFilterMonth')?.value || 'all';
      const selectedYear = document.getElementById('paymentFilterYear')?.value || 'all';
      const sortOrder = (document.getElementById('paymentSortOrder')?.value || 'newest').toLowerCase();
      const localQuery = (document.getElementById('paymentHistorySearchInput')?.value || '').trim().toLowerCase();
      const globalQ = getActiveUniversalSearchQuery();

      applyPendingPaymentFilters(resetPage);

      const tbody = document.getElementById('paymentRecordsTableBody');
      const rows = Array.from(document.querySelectorAll('.payment-record-row'));
      const matchedRows = [];

      rows.forEach(row => {
        const rowStatus = (row.getAttribute('data-status') || '').toLowerCase();
        const rowMonth = row.getAttribute('data-month') || '';
        const rowYear = row.getAttribute('data-year') || '';
        const rowSearch = (row.getAttribute('data-search') || `${row.getAttribute('data-tenant-name') || ''} ${row.getAttribute('data-unit') || ''} ${row.textContent || ''}`).toLowerCase();

        const statusMatch = (selectedStatus === 'all')
          || (selectedStatus === 'approved' ? ['approved', 'verified', 'paid'].includes(rowStatus) : rowStatus === selectedStatus);
        const monthMatch = (selectedMonth === 'all') || (rowMonth === selectedMonth);
        const yearMatch = (selectedYear === 'all') || (rowYear === selectedYear);
        const searchMatch = (!localQuery || matchesSearchTokens(rowSearch, localQuery))
          && (!globalQ || matchesSearchTokens(rowSearch, globalQ));

        if (statusMatch && monthMatch && yearMatch && searchMatch) {
          matchedRows.push(row);
        } else {
          row.style.display = 'none';
        }
      });

      matchedRows.sort((a, b) => {
        if (sortOrder === 'tenant_asc') {
          return (a.getAttribute('data-tenant-name') || '').localeCompare(b.getAttribute('data-tenant-name') || '');
        }
        if (sortOrder === 'amount_desc' || sortOrder === 'amount_asc') {
          const amtA = parseFloat(a.getAttribute('data-sort-amount') || '0') || 0;
          const amtB = parseFloat(b.getAttribute('data-sort-amount') || '0') || 0;
          if (amtA !== amtB) return sortOrder === 'amount_asc' ? (amtA - amtB) : (amtB - amtA);
        }
        const dtA = parseInt(a.getAttribute('data-sort-date') || '0', 10) || 0;
        const dtB = parseInt(b.getAttribute('data-sort-date') || '0', 10) || 0;
        if (dtA !== dtB) return sortOrder === 'oldest' ? (dtA - dtB) : (dtB - dtA);
        const idA = parseInt(a.getAttribute('data-id') || '0', 10) || 0;
        const idB = parseInt(b.getAttribute('data-id') || '0', 10) || 0;
        return sortOrder === 'oldest' ? (idA - idB) : (idB - idA);
      });

      if (tbody && matchedRows.length > 0) {
        const emptyNoRes = document.getElementById('paymentNoFilterResultsRow');
        matchedRows.forEach(row => tbody.appendChild(row));
        if (emptyNoRes) tbody.appendChild(emptyNoRes);
      }

      const pagEl = document.getElementById('paymentHistoryPagination');
      const pageSize = getResponsivePageSize();
      const pagInfo = renderRcPaginationControls(
        pagEl,
        matchedRows.length,
        ownerPaginationState.paymentHistory,
        pageSize,
        (nextPage) => {
          ownerPaginationState.paymentHistory = nextPage;
          applyPaymentFilters(false);
        }
      );
      ownerPaginationState.paymentHistory = pagInfo.page;

      matchedRows.forEach((row, idx) => {
        const inPage = idx >= pagInfo.startIdx && idx < pagInfo.endIdx;
        row.style.display = inPage ? '' : 'none';
      });

      const emptyRow = document.getElementById('paymentNoFilterResultsRow');
      if (emptyRow) {
        emptyRow.style.display = (matchedRows.length === 0 && rows.length > 0) ? '' : 'none';
      }

      const badge = document.getElementById('paymentFilterCountBadge');
      if (badge) {
        badge.textContent = matchedRows.length > 0
          ? `Showing ${pagInfo.startIdx + 1}–${pagInfo.endIdx} of ${matchedRows.length} Records`
          : `Showing 0 of ${rows.length} Records`;
      }
    }

    // Reset status, month, year, sort & search filters to default
    function resetPaymentFilters() {
      const statusSelect = document.getElementById('paymentFilterStatus');
      const monthSelect = document.getElementById('paymentFilterMonth');
      const yearSelect = document.getElementById('paymentFilterYear');
      const sortSelect = document.getElementById('paymentSortOrder');
      const searchInput = document.getElementById('paymentHistorySearchInput');
      if (statusSelect) statusSelect.value = 'all';
      if (monthSelect) monthSelect.value = 'all';
      if (yearSelect) yearSelect.value = 'all';
      if (sortSelect) sortSelect.value = 'newest';
      if (searchInput) searchInput.value = '';
      applyPaymentFilters(true);
    }

    window.openPaymentDetailsById = async function(paymentId) {
      const idNum = parseInt(paymentId, 10);
      if (typeof switchSection === 'function') {
        switchSection('sectionPayments', document.getElementById('navPaymentVerification'), false);
      }
      const cached = (typeof allPaymentsData !== 'undefined' && Array.isArray(allPaymentsData))
        ? allPaymentsData.find(p => parseInt(p.id, 10) === idNum)
        : null;
      if (cached) {
        if (typeof switchPaymentTab === 'function') {
          switchPaymentTab(String(cached.status || '').toLowerCase() === 'pending' ? 'pending' : 'history');
        }
        openPaymentDetailsModal(cached);
        return;
      }
      try {
        const res = await fetch(`api/payment_api.php?id=${idNum}`);
        const data = await res.json();
        if (data && data.status === 'success' && data.payment) {
          if (typeof switchPaymentTab === 'function') {
            switchPaymentTab(String(data.payment.status || '').toLowerCase() === 'pending' ? 'pending' : 'history');
          }
          openPaymentDetailsModal(data.payment);
        }
      } catch (e) {}
    };

    // Open Comprehensive Payment Details & Verification Modal (Sections A, B, C)
    function openPaymentDetailsModal(p, defaultDecision = '') {
      if (!p) return;
      currentViewingPayment = p;
      isPaymentVerificationInProgress = false;

      document.getElementById('pdPaymentId').value = p.id;
      document.getElementById('reviewPaymentId').value = p.id;

      // Section A: Billing Information
      const payTypeElem = document.getElementById('pdPaymentType');
      if (payTypeElem) {
        payTypeElem.textContent = p.payment_type || 'Rent';
        payTypeElem.style.color = (p.payment_type === 'Advance Deposit') ? '#8C5319' : '#2E6F4E';
      }

      const pdAvatarSlot = document.getElementById('pdTenantAvatarSlot');
      if (pdAvatarSlot) {
        pdAvatarSlot.innerHTML = renderJsTenantAvatarHtml(p, p.tenant_name || 'Resident', 32);
      }
      document.getElementById('pdTenantName').textContent = p.tenant_name || 'Resident';
      document.getElementById('pdUnitNumber').textContent = p.unit_number || ('Unit ' + (p.unit_id || ''));

      if (p.billing_cycle) {
        const bDate = new Date(p.billing_cycle.includes('T') ? p.billing_cycle : p.billing_cycle + 'T00:00:00');
        document.getElementById('pdBillingMonth').textContent = bDate.toLocaleDateString('en-US', { month: 'long' });
        document.getElementById('pdBillingYear').textContent = bDate.getFullYear();
      } else {
        document.getElementById('pdBillingMonth').innerHTML = '<span style="color: #92400e; font-style: italic;">To be assigned</span>';
        document.getElementById('pdBillingYear').innerHTML = '<span style="color: #92400e; font-style: italic;">To be assigned</span>';
      }

      if (p.move_in_date) {
        const mDate = new Date(p.move_in_date.includes('T') ? p.move_in_date : p.move_in_date + 'T00:00:00');
        document.getElementById('pdMoveInDate').textContent = mDate.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      } else {
        document.getElementById('pdMoveInDate').innerHTML = '<span style="color: var(--text-light);">N/A</span>';
      }

      if (p.due_date) {
        const dDate = new Date(p.due_date.includes('T') ? p.due_date : p.due_date + 'T00:00:00');
        document.getElementById('pdDueDate').textContent = dDate.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      } else {
        document.getElementById('pdDueDate').innerHTML = '<span style="color: #92400e; font-style: italic;">To be assigned</span>';
      }

      // Financials
      const amtDue = p.amount_due !== null ? parseFloat(p.amount_due) : null;
      const amtPaid = parseFloat(p.amount_paid || 0);

      document.getElementById('pdAmountDue').textContent = (String(p.payment_type || '').toLowerCase() === 'advance payment')
        ? '₱0.00 (Advance Credit)'
        : ((amtDue !== null && amtDue > 0)
          ? '₱' + amtDue.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
          : 'Not yet configured');

      document.getElementById('pdAmountPaid').textContent = '₱' + amtPaid.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

      const remBalElem = document.getElementById('pdRemainingBalance');
      if (p.status === 'approved') {
        remBalElem.textContent = '₱0.00';
        remBalElem.style.color = '#047857';
      } else if (amtDue === null || amtDue === 0) {
        remBalElem.textContent = '—';
        remBalElem.style.color = 'var(--text-muted)';
      } else {
        const remaining = Math.max(0, amtDue - amtPaid);
        remBalElem.textContent = '₱' + remaining.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        remBalElem.style.color = remaining > 0 ? '#dc2626' : '#047857';
      }

      // Status Badge
      const statusBadge = document.getElementById('pdStatusBadge');
      if (statusBadge) {
        if (p.status === 'pending_setup') {
          statusBadge.className = 'clay-badge';
          statusBadge.style.cssText = 'background: #fef3c7; color: #92400e; font-weight: 800; border: 1px solid rgba(245, 158, 11, 0.35); font-size: 11px; padding: 4px 10px;';
          statusBadge.textContent = 'AWAITING CONFIGURATION';
        } else if (p.status === 'unpaid') {
          statusBadge.className = 'clay-badge';
          statusBadge.style.cssText = 'background: #fee2e2; color: #991b1b; font-weight: 800; border: 1px solid rgba(239, 68, 68, 0.35); font-size: 11px; padding: 4px 10px;';
          statusBadge.textContent = 'UNPAID';
        } else if (p.status === 'pending') {
          statusBadge.className = 'clay-badge badge-pending';
          statusBadge.style.cssText = '';
          statusBadge.textContent = 'PENDING REVIEW';
        } else if (p.status === 'approved') {
          statusBadge.className = 'clay-badge badge-approved';
          statusBadge.style.cssText = '';
          statusBadge.textContent = 'APPROVED';
        } else if (p.status === 'rejected') {
          statusBadge.className = 'clay-badge badge-rejected';
          statusBadge.style.cssText = '';
          statusBadge.textContent = 'REJECTED';
        } else {
          statusBadge.className = 'clay-badge badge-' + String(p.status || '').toLowerCase();
          statusBadge.style.cssText = '';
          statusBadge.textContent = String(p.status || '').toUpperCase();
        }
      }

      // Section B: Payment Information
      document.getElementById('pdPaymentMethod').textContent = p.payment_method || 'GCash / Bank Transfer';

      let payDateStr = 'Pending submission';
      const subDateRaw = pickPaymentSubmissionRaw(p);
      if (subDateRaw && String(p.status || '').toLowerCase() !== 'pending_setup') {
        payDateStr = formatManilaDateTimeClient(subDateRaw) || 'Pending submission';
      }
      document.getElementById('pdPaymentDate').textContent = payDateStr;

      const timelinessWrap = document.getElementById('pdSubmissionTimelinessWrap');
      if (timelinessWrap) {
        timelinessWrap.innerHTML = '';
        const pSt = String(p.status || '').toLowerCase();
        if (p.due_date && subDateRaw && pSt !== 'pending_setup' && pSt !== 'unpaid') {
          const daysLate = computeDaysLateClient(p.due_date, subDateRaw);
          if (daysLate !== null) {
            if (daysLate > 0) {
              timelinessWrap.innerHTML = `<span class="clay-badge" style="background: #FEE2E2; color: #991B1B; border: 1px solid rgba(220, 38, 38, 0.35); font-weight: 800; font-size: 11px; padding: 3px 10px; border-radius: 9999px; display: inline-block;">Submitted ${daysLate} ${daysLate === 1 ? 'day' : 'days'} late</span>`;
            } else {
              timelinessWrap.innerHTML = `<span class="clay-badge" style="background: #DCFCE7; color: #166534; border: 1px solid rgba(22, 163, 74, 0.35); font-weight: 800; font-size: 11px; padding: 3px 10px; border-radius: 9999px; display: inline-block;">Submitted On Time</span>`;
            }
          }
        } else if (p.due_date && (pSt === 'unpaid' || pSt === 'overdue' || pSt === 'rejected')) {
          const daysOverdue = computeDaysLateClient(p.due_date, SERVER_MANILA_TODAY);
          if (daysOverdue !== null && daysOverdue > 0) {
            timelinessWrap.innerHTML = `<span class="clay-badge" style="background: #FEE2E2; color: #991B1B; border: 1px solid rgba(220, 38, 38, 0.35); font-weight: 800; font-size: 11px; padding: 3px 10px; border-radius: 9999px; display: inline-block;">Overdue (${daysOverdue} ${daysOverdue === 1 ? 'day' : 'days'} late)</span>`;
          }
        }
      }

      // Reference Number
      document.getElementById('pdRefNumber').textContent = p.reference_number || ('PAY-' + String(p.id).padStart(5, '0'));

      // Tenant Remarks
      const tenantRemarksElem = document.getElementById('pdTenantRemarks');
      if (tenantRemarksElem) {
        tenantRemarksElem.textContent = p.tenant_remarks || (p.verification_notes && p.status === 'pending' ? p.verification_notes : 'None provided');
      }

      // Receipt Proof
      const receiptInspectBtn = document.getElementById('pdReceiptInspectBtn');
      const receiptContent = document.getElementById('pdReceiptContent');
      const noReceiptMsg = document.getElementById('pdNoReceiptMsg');
      const previewBox = document.getElementById('pdReceiptPreviewBox');
      const previewImage = document.getElementById('pdReceiptImage');

      if (p.receipt_filename && p.receipt_filename.trim() !== '') {
        const resolved = resolveUploadMediaCandidate(p.receipt_filename, 'receipts');
        const fileUrl = resolved.primary;
        receiptInspectBtn.href = fileUrl;
        receiptInspectBtn.innerHTML = `${window.rcIcon('file-text', 'w-4 h-4')} Inspect Uploaded Proof`;
        receiptContent.style.display = 'block';
        noReceiptMsg.style.display = 'none';

        const ext = extractMediaExtension(p.receipt_filename, fileUrl);
        if (['png', 'jpg', 'jpeg', 'webp', 'gif'].includes(ext)) {
          let triedFallback = false;
          previewImage.onerror = () => {
            if (!triedFallback && resolved.fallback && resolved.fallback !== previewImage.getAttribute('src')) {
              triedFallback = true;
              previewImage.src = resolved.fallback;
              receiptInspectBtn.href = resolved.fallback;
              return;
            }
            previewImage.onerror = null;
          };
          previewImage.src = fileUrl;
          previewBox.style.display = 'block';
        } else {
          previewImage.onerror = null;
          previewImage.removeAttribute('src');
          previewBox.style.display = 'none';
        }
      } else {
        previewImage.onerror = null;
        previewImage.removeAttribute('src');
        receiptContent.style.display = 'none';
        noReceiptMsg.style.display = 'block';
        previewBox.style.display = 'none';
      }

      // Section C: Actions & Remarks
      const notesField = document.getElementById('pdVerificationNotes');
      const notesReqLabel = document.getElementById('pdNotesRequiredLabel');
      const setupRow = document.getElementById('pdSetupActionRow');
      const actionRow = document.getElementById('pdActionButtonsRow');
      const processedRow = document.getElementById('pdProcessedActionsRow');
      const closeOnlyBtn = document.getElementById('btnPdCloseOnly');
      const processingIndicator = document.getElementById('pdProcessingIndicator');
      const verifiedMeta = document.getElementById('pdVerifiedMeta');

      if (notesReqLabel) notesReqLabel.style.display = 'none';
      if (processingIndicator) processingIndicator.style.display = 'none';

      if (verifiedMeta) {
        const formattedVerifiedAt = p.verified_at ? formatManilaDateTimeClient(p.verified_at) : '';
        verifiedMeta.textContent = formattedVerifiedAt ? ((p.verified_by_landlord ? 'Verified on ' : 'Audited on ') + formattedVerifiedAt) : '';
      }

      const pStatusNorm = String(p.status || '').toLowerCase().trim();
      const isAlreadyProcessed = (pStatusNorm !== 'pending' && pStatusNorm !== 'pending_setup') || Boolean(p.verified_at && String(p.verified_at).trim() !== '' && pStatusNorm !== 'pending');

      if (isAlreadyProcessed) {
        // Read-only state for processed / verified payment history
        if (setupRow) setupRow.style.display = 'none';
        if (actionRow) actionRow.style.display = 'none';
        if (processedRow) processedRow.style.display = 'flex';
        if (closeOnlyBtn) closeOnlyBtn.style.display = 'inline-flex';
        notesField.value = p.verification_notes || '';
        notesField.readOnly = true;
        notesField.disabled = true;
        notesField.style.backgroundColor = '#f8fafc';
        notesField.style.cursor = 'default';
        notesField.style.color = (p.verification_notes && p.verification_notes.trim()) ? '#1e293b' : '#64748b';
        notesField.style.borderColor = 'rgba(166, 180, 204, 0.4)';
        notesField.placeholder = (p.verification_notes && p.verification_notes.trim()) ? '' : 'No decision remarks provided.';
      } else if (p.status === 'pending_setup') {
        if (setupRow) setupRow.style.display = 'block';
        if (actionRow) actionRow.style.display = 'none';
        if (processedRow) processedRow.style.display = 'none';
        notesField.value = p.verification_notes || '';
        notesField.readOnly = false;
        notesField.disabled = true;
        notesField.style.backgroundColor = '';
        notesField.style.cursor = '';
        notesField.style.color = '';
        notesField.style.borderColor = '';
        notesField.placeholder = 'Enter verification feedback or explanation (e.g. Bank transfer reference confirmed, or Payment proof was blurry/partial amount)...';
      } else {
        // Active pending payment review
        if (setupRow) setupRow.style.display = 'none';
        if (actionRow) actionRow.style.display = 'flex';
        if (processedRow) processedRow.style.display = 'none';
        notesField.readOnly = false;
        notesField.disabled = false;
        notesField.style.backgroundColor = '';
        notesField.style.cursor = '';
        notesField.style.color = '';
        notesField.style.borderColor = '';
        if (defaultDecision === 'approved') {
          notesField.value = 'Payment receipt verified and approved.';
        } else if (defaultDecision === 'rejected') {
          notesField.value = 'Payment proof rejected: ';
          if (notesReqLabel) notesReqLabel.style.display = 'inline';
        } else if (p.verification_notes) {
          notesField.value = p.verification_notes;
        } else {
          notesField.value = '';
        }
        notesField.placeholder = 'Enter verification feedback or explanation (e.g. Bank transfer reference confirmed, or Payment proof was blurry/partial amount)...';
        document.getElementById('btnPdApprove').disabled = false;
        document.getElementById('btnPdReject').disabled = false;
      }

      // Open Modal
      openModal('paymentDetailsModal');
    }

    function closePaymentDetailsModal(fromCloseModal = false) {
      const m = document.getElementById('paymentDetailsModal');
      if (m) {
        m.classList.add('hidden');
        m.classList.remove('open', 'active');
        m.style.display = 'none';
        m.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('paymentDetailsModal');
      }
    }

    // Trigger Configure Rent modal directly from details view
    function triggerSetupFromModal() {
      if (!currentViewingPayment) return;
      closePaymentDetailsModal();
      openConfigureRentModal(
        currentViewingPayment.id,
        currentViewingPayment.tenant_name,
        currentViewingPayment.unit_number,
        currentViewingPayment.amount_due,
        currentViewingPayment.billing_cycle,
        currentViewingPayment.due_date
      );
    }

    // Handle Approve / Reject Decision with double-click protection & feedback
    async function handlePaymentVerificationDecision(decision) {
      if (isPaymentVerificationInProgress) return;

      if (currentViewingPayment) {
        const pStatusNorm = String(currentViewingPayment.status || '').toLowerCase().trim();
        const isAlreadyProcessed = (pStatusNorm !== 'pending' && pStatusNorm !== 'pending_setup') || Boolean(currentViewingPayment.verified_at && String(currentViewingPayment.verified_at).trim() !== '' && pStatusNorm !== 'pending');
        if (isAlreadyProcessed) {
          showToast('This payment has already been verified and cannot be modified.', 'warning');
          return;
        }
      }

      const paymentId = document.getElementById('pdPaymentId').value;
      const notes = document.getElementById('pdVerificationNotes').value.trim();

      if (!paymentId) return;

      if (decision === 'rejected') {
        if (!notes || notes === 'Payment proof rejected:' || notes === 'Payment proof rejected: ') {
          showToast('Please enter an explanation or reason for rejecting this payment proof.', 'error');
          const notesField = document.getElementById('pdVerificationNotes');
          if (notesField) {
            notesField.focus();
            const reqLabel = document.getElementById('pdNotesRequiredLabel');
            if (reqLabel) reqLabel.style.display = 'inline';
          }
          return;
        }
      }

      // Activate Concurrency & Double-Click Protection
      isPaymentVerificationInProgress = true;
      const actionRow = document.getElementById('pdActionButtonsRow');
      const processingIndicator = document.getElementById('pdProcessingIndicator');
      const btnApprove = document.getElementById('btnPdApprove');
      const btnReject = document.getElementById('btnPdReject');

      if (btnApprove) btnApprove.disabled = true;
      if (btnReject) btnReject.disabled = true;
      if (actionRow) actionRow.style.display = 'none';
      if (processingIndicator) {
        document.getElementById('pdProcessingText').textContent = (decision === 'approved')
          ? 'Approving payment receipt & notifying tenant via email...'
          : 'Rejecting payment receipt & notifying tenant via email...';
        processingIndicator.style.display = 'flex';
      }

      try {
        const res = await fetch('api/payment_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'verify_payment',
            payment_id: parseInt(paymentId, 10),
            decision: decision,
            notes: notes
          })
        });

        const result = await res.json();
        if (res.ok && result.status === 'success') {
          showToast(result.message);
          closePaymentDetailsModal();
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }
          setTimeout(() => {
            window.location.href = 'admin_dashboard.php?section=sectionPayments';
          }, 900);
        } else {
          showToast(result.message || 'Error updating payment status', 'error');
          isPaymentVerificationInProgress = false;
          if (processingIndicator) processingIndicator.style.display = 'none';
          if (actionRow) actionRow.style.display = 'flex';
          if (btnApprove) btnApprove.disabled = false;
          if (btnReject) btnReject.disabled = false;
        }
      } catch (err) {
        showToast('Network error verifying payment receipt', 'error');
        isPaymentVerificationInProgress = false;
        if (processingIndicator) processingIndicator.style.display = 'none';
        if (actionRow) actionRow.style.display = 'flex';
        if (btnApprove) btnApprove.disabled = false;
        if (btnReject) btnReject.disabled = false;
      }
    }

    // Backward Compatibility Forwarders
    function openReviewModal(paymentId, tenantName, unitNumber, billingCycle, amountPaid, receiptFilename, defaultDecision = '') {
      const found = allPaymentsData.find(p => p.id == paymentId);
      if (found) {
        openPaymentDetailsModal(found, defaultDecision);
      } else {
        openPaymentDetailsModal({
          id: paymentId,
          tenant_name: tenantName,
          unit_number: unitNumber,
          billing_cycle: billingCycle,
          amount_paid: amountPaid,
          amount_due: amountPaid,
          receipt_filename: receiptFilename,
          status: defaultDecision ? (defaultDecision === 'approved' ? 'approved' : 'rejected') : 'pending'
        }, defaultDecision);
      }
    }

    function closeReviewModal() {
      closePaymentDetailsModal();
    }

    async function submitPaymentReview(decision) {
      await handlePaymentVerificationDecision(decision);
    }

    // Configure Placeholder Rent Modal Controls
    function openConfigureRentModal(paymentId, tenantName, unitNumber, currentRent, currentCycle, currentDueDate) {
      document.getElementById('configPaymentId').value = paymentId;
      document.getElementById('configTenantName').textContent = tenantName || '-';
      document.getElementById('configUnitNumber').textContent = unitNumber || '-';
      
      const rentInput = document.getElementById('configMonthlyRent');
      if (currentRent && parseFloat(currentRent) > 0) {
        rentInput.value = parseFloat(currentRent).toFixed(2);
      } else {
        rentInput.value = '3000.00';
      }

      const cycleInput = document.getElementById('configBillingCycle');
      if (currentCycle && currentCycle.length >= 7) {
        cycleInput.value = currentCycle.substring(0, 7);
      } else {
        const now = new Date();
        const yyyy = now.getFullYear();
        const mm = String(now.getMonth() + 1).padStart(2, '0');
        cycleInput.value = `${yyyy}-${mm}`;
      }

      const dueDateInput = document.getElementById('configDueDate');
      const defaultBillingDay = (currentDueDate && currentDueDate.length >= 10)
        ? parseInt(currentDueDate.slice(8, 10), 10)
        : getManilaDateDetails().day;
      const clampMonthDue = (ym, targetDay) => {
        const [yStr, mStr] = ym.split('-');
        const yNum = parseInt(yStr, 10);
        const mNum = parseInt(mStr, 10);
        const daysInMonth = new Date(yNum, mNum, 0).getDate();
        const dd = String(Math.max(1, Math.min(targetDay || 1, daysInMonth))).padStart(2, '0');
        return `${yStr}-${mStr}-${dd}`;
      };
      if (currentDueDate && currentDueDate.length >= 10) {
        dueDateInput.value = currentDueDate;
      } else {
        dueDateInput.value = clampMonthDue(cycleInput.value, defaultBillingDay);
      }

      // Auto-update due date when billing month changes using active billing day
      cycleInput.onchange = function() {
        if (cycleInput.value) {
          dueDateInput.value = clampMonthDue(cycleInput.value, defaultBillingDay);
        }
      };

      openModal('configureRentModal');
    }

    function closeConfigureRentModal(fromCloseModal = false) {
      const m = document.getElementById('configureRentModal');
      if (m) {
        m.classList.add('hidden');
        m.classList.remove('open', 'active');
        m.style.display = 'none';
        m.style.pointerEvents = 'none';
        document.body.style.overflow = '';
      }
      if (!fromCloseModal && typeof closeModal === 'function') {
        closeModal('configureRentModal');
      }
    }

    async function submitConfigureRent() {
      const paymentId = document.getElementById('configPaymentId').value;
      const rentAmount = document.getElementById('configMonthlyRent').value;
      const cycle = document.getElementById('configBillingCycle').value;
      const dueDate = document.getElementById('configDueDate').value;

      if (!paymentId) return;
      if (!rentAmount || parseFloat(rentAmount) <= 0) {
        showToast('Please enter a valid monthly rent amount greater than 0', 'error');
        return;
      }
      if (!cycle) {
        showToast('Please select a billing month', 'error');
        return;
      }
      if (!dueDate) {
        showToast('Please select a payment due date', 'error');
        return;
      }

      try {
        const res = await fetch('api/payment_api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'configure_rent',
            payment_id: parseInt(paymentId, 10),
            monthly_rent: parseFloat(rentAmount),
            billing_cycle: cycle + '-01',
            due_date: dueDate
          })
        });

        const result = await res.json();
        if (res.ok && result.status === 'success') {
          showToast(result.message);
          closeConfigureRentModal();
          if (typeof loadDashboardAnalytics === 'function') {
            loadDashboardAnalytics();
          }
          setTimeout(() => {
            window.location.href = 'admin_dashboard.php?section=sectionPayments';
          }, 1000);
        } else {
          showToast(result.message || 'Error configuring rent', 'error');
        }
      } catch (err) {
        showToast('Network error configuring rent', 'error');
      }
    }

    // =========================================================================
    // GLOBAL OWNER SEARCH (UNITS, TENANTS, ARCHIVED, TICKETS, PAYMENTS, SECTIONS)
    // =========================================================================
    const OWNER_SEARCH_UNITS = <?= json_encode($units, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let OWNER_SEARCH_TENANTS = <?= json_encode($allTenants, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const OWNER_SEARCH_TICKETS = <?= json_encode($tickets, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let OWNER_SEARCH_REPORTS = <?= json_encode($tenantReports, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let OWNER_SEARCH_PAYMENTS = <?= json_encode($payments, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let ownerSearchArchivedLoaded = false;
    let activeGlobalSearchResults = [];

    function preloadArchivedForGlobalSearch() {
      if (ownerSearchArchivedLoaded || (Array.isArray(cachedArchivedTenants) && cachedArchivedTenants.length > 0)) {
        ownerSearchArchivedLoaded = true;
        return;
      }
      ownerSearchArchivedLoaded = true;
      fetch('api/tenant_directory_api.php?action=list_archived')
        .then(r => r.ok ? r.json() : null)
        .then(data => {
          if (data && data.status === 'success' && Array.isArray(data.archived_tenants)) {
            cachedArchivedTenants = data.archived_tenants;
            const input = document.getElementById('ownerGlobalSearchInput');
            if (input && input.value.trim().length > 0) {
              renderGlobalOwnerSearchResults(input.value);
            }
          }
        })
        .catch(() => {});
    }

    function applyGlobalSearchToActiveSection(rawQuery) {
      const q = String(rawQuery || '').trim().toLowerCase();
      const activeSec = document.querySelector('.app-view-section.active-section');
      const secId = activeSec ? activeSec.id : '';

      // 1. Dashboard: filter Unit Collection & Watchlist rows
      if (!secId || secId === 'sectionAnalytics') {
        const unitRows = document.querySelectorAll('#baUnitOverviewTableBody tr');
        unitRows.forEach(tr => {
          if (!q) {
            tr.style.display = '';
          } else {
            tr.style.display = matchesSearchTokens(tr.textContent || '', q) ? '' : 'none';
          }
        });
      }

      // 2. Tenant Directory: filter Unit cards & Archived table rows
      if (!secId || secId === 'sectionDirectory') {
        if (typeof applyActiveDirectoryFilters === 'function') {
          applyActiveDirectoryFilters();
        }
        if (typeof applyArchivedFilters === 'function') {
          applyArchivedFilters(true);
        }
      }

      // 3. Maintenance & Completed Fixes
      if (!secId || secId === 'sectionTickets') {
        if (typeof renderMaintenanceUnifiedView === 'function') renderMaintenanceUnifiedView();
        if (typeof renderCompletedTicketsView === 'function') renderCompletedTicketsView(true);
      }

      // 4. Tenant Requests & Reviewed Requests
      if (!secId || secId === 'sectionReports') {
        if (typeof renderReportsFolderViews === 'function') renderReportsFolderViews(true);
      }

      // 5. Payment Verification & Payment History
      if (!secId || secId === 'sectionPayments') {
        if (typeof applyPaymentFilters === 'function') applyPaymentFilters(true);
      }
    }

    function clearGlobalOwnerSearch() {
      const input = document.getElementById('ownerGlobalSearchInput');
      const clearBtn = document.getElementById('ownerGlobalSearchClear');
      if (input) input.value = '';
      if (clearBtn) clearBtn.classList.remove('visible');
      closeGlobalSearchDropdown();
      applyGlobalSearchToActiveSection('');
    }

    function selectGlobalSearchResult(idx) {
      const item = activeGlobalSearchResults[idx];
      if (!item) return;
      closeGlobalSearchDropdown();

      if (item.kind === 'section') {
        switchSection(item.sectionId, document.getElementById(item.navId));
      } else if (item.kind === 'archived_section') {
        switchSection('sectionDirectory', document.getElementById('navTenantDirectory'));
        switchDirectoryTab('archived');
      } else if (item.kind === 'unit') {
        switchSection('sectionDirectory', document.getElementById('navTenantDirectory'));
        switchDirectoryTab('active');
        setTimeout(() => {
          const card = document.querySelector(`#directoryUnitsGrid [data-unit-id="${item.payload.id}"]`) || document.querySelector('#directoryUnitsGrid .unit-dir-card');
          if (card) highlightSearchTargetElement(card);
        }, 80);
        openUnitFolder(item.payload.id);
      } else if (item.kind === 'tenant') {
        switchSection('sectionDirectory', document.getElementById('navTenantDirectory'));
        switchDirectoryTab('active');
        openTenantDetailsModal(item.payload, item.payload.unit_number || '', item.payload.unit_id || '');
      } else if (item.kind === 'archived_tenant') {
        switchSection('sectionDirectory', document.getElementById('navTenantDirectory'));
        switchDirectoryTab('archived');
        openArchivedTenantDetails(item.payload.id);
      } else if (item.kind === 'ticket') {
        switchSection('sectionTickets', document.getElementById('navMaintenanceTickets'));
        const stNorm = typeof normalizeTicketStatus === 'function' ? normalizeTicketStatus(item.payload.status) : String(item.payload.status || '');
        if (typeof switchTicketTab === 'function') {
          switchTicketTab(stNorm === 'Done' ? 'completed' : 'active');
        }
        setTimeout(() => {
          const row = document.getElementById(`ticket-row-${item.payload.id}`) || document.querySelector(`[data-ticket-id="${item.payload.id}"]`);
          if (row) highlightSearchTargetElement(row);
        }, 90);
        openTicketDetailsModal(item.payload);
      } else if (item.kind === 'report') {
        switchSection('sectionReports', document.getElementById('navTenantReports'));
        const isPendingRep = String(item.payload.status || 'Pending').toLowerCase() === 'pending';
        switchReportTab(isPendingRep ? 'pending' : 'reviewed');
        setTimeout(() => {
          const row = document.querySelector(`[data-report-id="${item.payload.id}"]`);
          if (row) highlightSearchTargetElement(row);
        }, 90);
        openReportDetailsModal(item.payload);
      } else if (item.kind === 'payment') {
        switchSection('sectionPayments', document.getElementById('navPaymentVerification'));
        const pStatus = ((item.payload && item.payload.status) || '').toLowerCase();
        if (pStatus !== 'pending' && typeof switchPaymentTab === 'function') {
          switchPaymentTab('history');
          resetPaymentFilters();
          setTimeout(() => {
            const pRow = document.getElementById(`payment-row-${item.payload.id}`);
            if (pRow) highlightSearchTargetElement(pRow);
          }, 90);
        } else if (typeof switchPaymentTab === 'function') {
          switchPaymentTab('pending');
        }
        openPaymentDetailsModal(item.payload);
      }
    }

    function renderGlobalOwnerSearchResults(rawQuery) {
      const dd = document.getElementById('globalSearchDropdown');
      const clearBtn = document.getElementById('ownerGlobalSearchClear');
      if (!dd) return;

      const q = (rawQuery || '').trim().toLowerCase();
      if (clearBtn) {
        clearBtn.classList.toggle('visible', q.length > 0);
      }

      applyGlobalSearchToActiveSection(rawQuery);

      if (!q) {
        activeGlobalSearchResults = [];
        dd.innerHTML = '';
        dd.classList.remove('open');
        return;
      }

      const tokens = q.split(/\s+/).filter(Boolean);
      function matchesTokens(haystack) {
        const h = String(haystack || '').toLowerCase();
        return tokens.every(tok => h.includes(tok));
      }

      const grouped = [
        { group: 'Units', items: [] },
        { group: 'Tenants', items: [] },
        { group: 'Archived Tenants', items: [] },
        { group: 'Maintenance Tickets', items: [] },
        { group: 'Tenant Requests', items: [] },
        { group: 'Payments', items: [] },
        { group: 'Sections', items: [] }
      ];

      (OWNER_SEARCH_UNITS || []).forEach(u => {
        const unitName = String(u.unit_number || '');
        const rentStr = u.monthly_rent ? `₱${Number(u.monthly_rent).toLocaleString()}/mo` : '';
        const hay = `${unitName} unit ${unitName} floor ${u.floor_level || ''} ${rentStr}`.toLowerCase();
        if (matchesTokens(hay)) {
          grouped[0].items.push({
            title: unitName.toLowerCase().startsWith('unit') ? unitName : `Unit ${unitName}`,
            sub: `${rentStr} • Floor ${u.floor_level || '-'}`,
            tag: 'Unit',
            kind: 'unit',
            payload: u
          });
        }
      });

      (OWNER_SEARCH_TENANTS || []).forEach(t => {
        const hay = `${t.name || ''} ${t.username || ''} ${t.email || ''} ${t.phone || ''} ${t.unit_number || ''}`.toLowerCase();
        if (matchesTokens(hay)) {
          grouped[1].items.push({
            title: t.name || 'Tenant',
            sub: `${t.unit_number || 'Unit'} • @${t.username || ''} • ${t.email || ''}`,
            tag: 'Tenant',
            kind: 'tenant',
            payload: t
          });
        }
      });

      (cachedArchivedTenants || []).forEach(a => {
        const hay = `${a.name || ''} ${a.username || ''} ${a.email || ''} ${a.phone || ''} ${a.archived_unit_number || ''}`.toLowerCase();
        if (matchesTokens(hay)) {
          grouped[2].items.push({
            title: a.name || 'Archived Tenant',
            sub: `${a.archived_unit_number || 'Archived'} • ${a.email || ''}`,
            tag: 'Archived',
            kind: 'archived_tenant',
            payload: a
          });
        }
      });

      (OWNER_SEARCH_TICKETS || []).forEach(tk => {
        const tkCode = `#MT-${String(tk.id || '').padStart(4, '0')}`;
        const rawCode = `MT-${tk.id} ${tk.id}`;
        const hay = `${tkCode} ${rawCode} ${tk.title || ''} ${tk.category || ''} ${tk.description || ''} ${tk.tenant_name || ''} ${tk.unit_number || ''} ${tk.status || ''}`.toLowerCase();
        if (matchesTokens(hay)) {
          grouped[3].items.push({
            title: `${tkCode} — ${tk.title || 'Maintenance Request'}`,
            sub: `${tk.unit_number || ''} • ${tk.tenant_name || ''} • ${tk.status || ''}`,
            tag: 'Ticket',
            kind: 'ticket',
            payload: tk
          });
        }
      });

      (OWNER_SEARCH_REPORTS || []).forEach(rep => {
        const repCode = `#GR-${String(rep.id || '').padStart(4, '0')}`;
        const rawCode = `GR-${rep.id} ${rep.id}`;
        const hay = `${repCode} ${rawCode} ${rep.subject || ''} ${rep.category || ''} ${rep.details || ''} ${rep.tenant_name || ''} ${rep.unit_number || ''} ${rep.status || ''}`.toLowerCase();
        if (matchesTokens(hay)) {
          grouped[4].items.push({
            title: `${repCode} — ${rep.subject || 'General Request'}`,
            sub: `${rep.unit_number || ''} • ${rep.category || ''} • ${rep.status || 'Pending'}`,
            tag: 'Request',
            kind: 'report',
            payload: rep
          });
        }
      });

      (OWNER_SEARCH_PAYMENTS || []).forEach(pm => {
        const payCode = `#PAY-${String(pm.id || '').padStart(4, '0')}`;
        const amt = Number(pm.amount_due || pm.amount_paid || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const hay = `${payCode} PAY-${pm.id} ${pm.tenant_name || ''} ${pm.unit_number || ''} ${pm.reference_number || ''} ${pm.payment_method || ''} ${pm.payment_type || ''} ${pm.status || ''} ${pm.billing_cycle || ''} ₱${amt}`.toLowerCase();
        if (matchesTokens(hay)) {
          grouped[5].items.push({
            title: `${payCode} · ${pm.tenant_name || 'Resident'} — ₱${amt}`,
            sub: `${pm.unit_number || ''} • ${pm.billing_cycle || 'Cycle'} • ${String(pm.status || '').toUpperCase()}${pm.reference_number ? ' • Ref: ' + pm.reference_number : ''}`,
            tag: 'Payment',
            kind: 'payment',
            payload: pm
          });
        }
      });

      const quickSections = [
        { title: 'Owner Dashboard & Business Analytics', sub: 'KPI cards, analytics charts & unit summary', tag: 'Dashboard', kind: 'section', sectionId: 'sectionAnalytics', navId: 'navLandlordDashboard', keys: 'dashboard analytics overview revenue rent collected rate' },
        { title: 'Tenant Directory & Units', sub: 'Manage units and active residents', tag: 'Directory', kind: 'section', sectionId: 'sectionDirectory', navId: 'navTenantDirectory', keys: 'tenants directory units apartments residents' },
        { title: 'Archived Tenant Accounts', sub: 'Moved-out and archived resident records', tag: 'Archive', kind: 'archived_section', keys: 'archived tenants moved out history deleted' },
        { title: 'Maintenance & Completed Fixes', sub: 'Active fixes needed and completed maintenance history', tag: 'Repairs', kind: 'section', sectionId: 'sectionTickets', navId: 'navMaintenanceTickets', keys: 'maintenance tickets repairs completed fixes issues' },
        { title: 'Tenant Requests & Reviewed History', sub: 'Occupants, pets, modifications & reviewed requests', tag: 'Requests', kind: 'section', sectionId: 'sectionReports', navId: 'navTenantReports', keys: 'requests reports reviewed general occupant pet customization modification inquiry' },
        { title: 'Payment Verification & Payment History', sub: 'Verify payment proofs and view payment history', tag: 'Payments', kind: 'section', sectionId: 'sectionPayments', navId: 'navPaymentVerification', keys: 'payments receipts verification history ledger billing rent' },
        { title: 'Account Settings & Password', sub: 'Manage owner profile and login security', tag: 'Settings', kind: 'section', sectionId: 'sectionProfile', navId: null, keys: 'settings profile password account security' }
      ];
      quickSections.forEach(s => {
        const hay = `${s.title} ${s.sub} ${s.keys}`.toLowerCase();
        if (matchesTokens(hay)) grouped[6].items.push(s);
      });

      const flatOrdered = [];
      let htmlParts = [];
      grouped.forEach(g => {
        if (!g.items.length || flatOrdered.length >= 16) return;
        const take = g.items.slice(0, Math.min(4, 16 - flatOrdered.length));
        htmlParts.push(`<div class="global-search-group-label">${escapeHtml(g.group)}</div>`);
        take.forEach(m => {
          const idx = flatOrdered.length;
          flatOrdered.push(m);
          htmlParts.push(`
            <button type="button" class="global-search-item" role="option" onclick="selectGlobalSearchResult(${idx})">
              <div class="global-search-meta">
                <span class="global-search-title">${escapeHtml(m.title)}</span>
                <span class="global-search-sub">${escapeHtml(m.sub)}</span>
              </div>
              <span class="global-search-tag">${escapeHtml(m.tag)}</span>
            </button>
          `);
        });
      });

      activeGlobalSearchResults = flatOrdered;
      if (activeGlobalSearchResults.length === 0) {
        dd.innerHTML = `<div style="padding: 16px 14px; text-align: center; font-size: 13px; color: var(--tr-text-muted);">No matching tenants, units, tickets, or payments for "<strong>${escapeHtml(rawQuery)}</strong>".</div>`;
      } else {
        dd.innerHTML = htmlParts.join('');
      }
      dd.classList.add('open');
    }

    let _rcLastOwnerPageSize = getResponsivePageSize();
    let _rcOwnerResizeBound = false;

    function initGlobalOwnerSearch() {
      const input = document.getElementById('ownerGlobalSearchInput');
      if (input && input.dataset.searchBound !== '1') {
        input.dataset.searchBound = '1';
        input.addEventListener('focus', () => {
          preloadArchivedForGlobalSearch();
          if (input.value.trim().length > 0) {
            renderGlobalOwnerSearchResults(input.value);
          }
        });

        input.addEventListener('input', () => {
          renderGlobalOwnerSearchResults(input.value);
        });

        input.addEventListener('keydown', (e) => {
          if (e.key === 'Escape') {
            clearGlobalOwnerSearch();
            input.blur();
          } else if (e.key === 'Enter' && activeGlobalSearchResults.length > 0) {
            e.preventDefault();
            selectGlobalSearchResult(0);
          }
        });
      }

      if (!_rcOwnerResizeBound) {
        _rcOwnerResizeBound = true;
        const onViewportChange = () => {
          const nextSize = getResponsivePageSize();
          if (nextSize !== _rcLastOwnerPageSize) {
            _rcLastOwnerPageSize = nextSize;
            if (typeof renderMaintenanceUnifiedView === 'function') renderMaintenanceUnifiedView(false);
            if (typeof renderCompletedTicketsView === 'function') renderCompletedTicketsView(false);
            if (typeof renderReportsFolderViews === 'function') renderReportsFolderViews(false);
            if (typeof applyPendingPaymentFilters === 'function') applyPendingPaymentFilters(false);
            if (typeof applyPaymentFilters === 'function') applyPaymentFilters(false);
            if (typeof applyArchivedFilters === 'function') applyArchivedFilters(false);
          }
        };
        window.addEventListener('resize', onViewportChange);
        window.addEventListener('orientationchange', onViewportChange);
      }
    }

    // Initialize immediately if DOM is ready
    if (document.readyState === 'complete' || document.readyState === 'interactive') {
      initGlobalOwnerSearch();
      if (typeof renderCompletedTicketsView === 'function') renderCompletedTicketsView(true);
      if (typeof renderReportsFolderViews === 'function') renderReportsFolderViews(true);
      if (typeof applyPaymentFilters === 'function') applyPaymentFilters(true);
      if (typeof applyArchivedFilters === 'function') applyArchivedFilters(true);
    }

    let baPaymentMethodChartInstance = null;
    let baOverdueAgingChartInstance = null;
    let baForecastChartInstance = null;
    let baParetoChartInstance = null;

    const baBarValueLabelsPlugin = {
      id: 'baBarValueLabels',
      afterDatasetsDraw(chart) {
        const cfg = chart.options?.plugins?.baBarValueLabels;
        if (!cfg || !cfg.display) return;
        const meta = chart.getDatasetMeta(0);
        if (!meta || !meta.data) return;
        const formatMode = cfg.formatMode || 'number';
        const { ctx, data } = chart;
        const isHorizontal = chart.options?.indexAxis === 'y';
        ctx.save();
        ctx.font = '700 11px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
        ctx.fillStyle = '#4A3728';
        meta.data.forEach((bar, i) => {
          if (!bar || !Number.isFinite(bar.x) || !Number.isFinite(bar.y)) return;
          const rawVal = Number(data.datasets[0]?.data?.[i] ?? 0);
          let text = '';
          if (formatMode === 'currency') {
            text = formatPhpOwnerDash(rawVal);
          } else if (formatMode === 'currencyNonZero') {
            text = rawVal > 0 ? formatPhpOwnerDash(rawVal) : '';
          } else if (formatMode === 'intNonZero') {
            text = rawVal > 0 ? String(Math.round(rawVal)) : '';
          } else {
            text = String(rawVal);
          }
          if (!text) return;
          if (isHorizontal) {
            ctx.textAlign = 'left';
            ctx.textBaseline = 'middle';
            ctx.fillText(text, bar.x + 6, bar.y);
          } else {
            ctx.textAlign = 'center';
            ctx.textBaseline = 'bottom';
            ctx.fillText(text, bar.x, Math.max(12, bar.y - 5));
          }
        });
        ctx.restore();
      }
    };

    function escapeHtmlOwnerDash(str) {
      return String(str ?? '').replace(/[&<>"']/g, s => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
      }[s]));
    }

    function formatPhpOwnerDash(val) {
      return '₱' + Number(val || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function renderBusinessAnalyticsPillars(ba, monthlyCollections, kpis) {
      if (!ba) return;

      // -----------------------------------------------------------------------
      // PILLAR 4: PRESCRIPTIVE ("RECOMMENDED ACTIONS FOR TODAY" — NO DUPLICATE NAV LINKS)
      // -----------------------------------------------------------------------
      const insightsContainer = document.getElementById('smartInsightsList');
      const insightsBadge = document.getElementById('smartInsightsBadge');
      const insights = ba.prescriptive?.smart_insights || [];
      if (insightsBadge) {
        insightsBadge.textContent = `${insights.length} Suggestion${insights.length === 1 ? '' : 's'} Today`;
      }
      if (insightsContainer) {
        if (insights.length === 0) {
          insightsContainer.innerHTML = '<div class="ba-empty-box">Everything looks caught up! No urgent actions recommended today.</div>';
        } else {
          insightsContainer.innerHTML = insights.map(item => {
            const sevClass = item.severity === 'urgent' ? 'sev-urgent' : '';
            return `
              <div class="ba-insight-item ${sevClass}">
                <div>
                  <div class="ba-insight-top">
                    <span class="ba-insight-badge">${escapeHtmlOwnerDash(item.badge || 'Suggestion')}</span>
                    <span class="ba-insight-metric">${escapeHtmlOwnerDash(item.metric_highlight || '')}</span>
                  </div>
                  <h4>${escapeHtmlOwnerDash(item.title)}</h4>
                  <p>${escapeHtmlOwnerDash(item.recommendation)}</p>
                </div>
              </div>
            `;
          }).join('');
        }
      }

      // -----------------------------------------------------------------------
      // CHART 1: PAYMENT METHOD BREAKDOWN (DOUGHNUT)
      // -----------------------------------------------------------------------
      const methodRows = Array.isArray(ba.diagnostic?.payment_method_breakdown) ? ba.diagnostic.payment_method_breakdown : [];
      const methodTotalCount = methodRows.reduce((s, r) => s + Number(r.payment_count || 0), 0);
      const methodTotalAmount = methodRows.reduce((s, r) => s + Number(r.total_amount || 0), 0);
      const elMethodBadge = document.getElementById('baPaymentMethodsCountBadge');
      const elMethodCenter = document.getElementById('baPaymentMethodsCenter');
      const elMethodCenterVal = document.getElementById('baPaymentMethodsCenterValue');
      const elMethodCenterLbl = document.getElementById('baPaymentMethodsCenterLabel');
      const elMethodLegend = document.getElementById('baPaymentMethodsLegend');
      const elMethodEmpty = document.getElementById('baPaymentMethodsEmpty');
      const methodCanvas = document.getElementById('chartPaymentMethods');
      const methodPalette = ['#4A3728', '#B89B72', '#4F775A', '#D99B26', '#8C6D43', '#C97B63'];

      if (elMethodBadge) elMethodBadge.textContent = `${methodTotalCount} Verified`;
      if (elMethodCenterVal) elMethodCenterVal.textContent = formatPhpOwnerDash(methodTotalAmount);
      if (elMethodCenterLbl) elMethodCenterLbl.textContent = `${methodTotalCount} Payment${methodTotalCount === 1 ? '' : 's'}`;

      if (baPaymentMethodChartInstance) {
        baPaymentMethodChartInstance.destroy();
        baPaymentMethodChartInstance = null;
      }
      if (methodCanvas && typeof window.Chart !== 'undefined' && typeof window.Chart.getChart === 'function') {
        const leftoverMethodChart = window.Chart.getChart(methodCanvas);
        if (leftoverMethodChart) {
          leftoverMethodChart.destroy();
        }
      }
      if (methodRows.length === 0 || methodTotalCount === 0) {
        if (elMethodEmpty) elMethodEmpty.classList.add('is-visible');
        if (elMethodCenter) elMethodCenter.style.display = 'none';
        if (elMethodLegend) elMethodLegend.innerHTML = '';
      } else {
        if (elMethodEmpty) elMethodEmpty.classList.remove('is-visible');
        if (elMethodCenter) elMethodCenter.style.display = 'flex';
        if (elMethodLegend) {
          elMethodLegend.innerHTML = methodRows.map((r, idx) => {
            const swatch = methodPalette[idx % methodPalette.length];
            const pct = Number(r.share_pct || 0).toFixed(1);
            return `
              <span class="ba-method-legend-pill">
                <span class="ba-method-swatch" style="background:${swatch};"></span>
                <span>${escapeHtmlOwnerDash(r.method)}: ${Number(r.payment_count || 0)} (${pct}%)</span>
              </span>
            `;
          }).join('');
        }
        if (methodCanvas && typeof window.Chart !== 'undefined') {
          const isSingleMethod = methodRows.length === 1;
          baPaymentMethodChartInstance = new Chart(methodCanvas, {
            type: 'doughnut',
            data: {
              labels: methodRows.map(r => r.method),
              datasets: [{
                data: methodRows.map(r => {
                  const amt = Number(r.total_amount || 0);
                  return amt > 0 ? amt : Number(r.payment_count || 0);
                }),
                backgroundColor: methodRows.map((_, idx) => methodPalette[idx % methodPalette.length]),
                borderColor: '#FFFDF9',
                borderWidth: isSingleMethod ? 0 : 2.5,
                hoverOffset: 6
              }]
            },
            options: {
              responsive: true,
              maintainAspectRatio: false,
              rotation: 0,
              circumference: 360,
              cutout: '70%',
              radius: '96%',
              layout: { padding: 4 },
              animation: false,
              plugins: {
                legend: { display: false },
                tooltip: {
                  backgroundColor: '#F5F0E6',
                  titleColor: '#4A3728',
                  bodyColor: '#4A3728',
                  borderColor: '#B89B72',
                  borderWidth: 1,
                  callbacks: {
                    label: ctx => {
                      const row = methodRows[ctx.dataIndex] || {};
                      const cnt = Number(row.payment_count || 0);
                      const amt = formatPhpOwnerDash(row.total_amount || 0);
                      const pct = Number(row.share_pct || 0).toFixed(1);
                      return ` ${row.method || ctx.label}: ${cnt} payment${cnt === 1 ? '' : 's'} (${amt} - ${pct}%)`;
                    }
                  }
                }
              }
            }
          });
        }
      }

      // -----------------------------------------------------------------------
      // CHART 2: OVERDUE AGING ANALYSIS (4 DAY BUCKETS)
      // -----------------------------------------------------------------------
      const aging = ba.diagnostic?.overdue_aging || {};
      const agingBuckets = Array.isArray(aging.buckets) && aging.buckets.length === 4
        ? aging.buckets
        : [
            { bucket: '1–7 Days Late', tier: 'minor', unpaid_amount: 0, bills_count: 0, affected_tenants: 0 },
            { bucket: '8–14 Days Late', tier: 'moderate', unpaid_amount: 0, bills_count: 0, affected_tenants: 0 },
            { bucket: '15–30 Days Late', tier: 'serious', unpaid_amount: 0, bills_count: 0, affected_tenants: 0 },
            { bucket: '30+ Days Late', tier: 'critical', unpaid_amount: 0, bills_count: 0, affected_tenants: 0 }
          ];
      const totalOverdueAmt = Number(aging.total_overdue_amount || 0);
      const elAgingBadge = document.getElementById('baOverdueAgingBadge');
      const elAgingPills = document.getElementById('baOverdueAgingPills');
      const elAgingEmpty = document.getElementById('baOverdueAgingEmpty');
      const agingCanvas = document.getElementById('chartOverdueAging');
      const agingColors = ['#F59E0B', '#EA580C', '#E11D48', '#991B1B'];

      if (elAgingBadge) {
        const affectedCount = Number(aging.total_affected_tenants || 0);
        elAgingBadge.textContent = totalOverdueAmt > 0
          ? `${formatPhpOwnerDash(totalOverdueAmt)} (${affectedCount} Tenant${affectedCount === 1 ? '' : 's'})`
          : '₱0.00 Overdue';
      }
      if (elAgingPills) {
        elAgingPills.innerHTML = agingBuckets.map(b => {
          const tCount = Number(b.affected_tenants || 0);
          return `
            <div class="ba-aging-pill tier-${escapeHtmlOwnerDash(b.tier || 'minor')}">
              <div class="ba-aging-pill-label">${escapeHtmlOwnerDash(b.bucket)}</div>
              <div class="ba-aging-pill-val">${formatPhpOwnerDash(b.unpaid_amount || 0)}</div>
              <div class="ba-aging-pill-meta">${tCount} tenant${tCount === 1 ? '' : 's'}</div>
            </div>
          `;
        }).join('');
      }
      if (baOverdueAgingChartInstance) {
        baOverdueAgingChartInstance.destroy();
        baOverdueAgingChartInstance = null;
      }
      if (agingCanvas && typeof window.Chart !== 'undefined' && typeof window.Chart.getChart === 'function') {
        const leftoverAgingChart = window.Chart.getChart(agingCanvas);
        if (leftoverAgingChart) leftoverAgingChart.destroy();
      }
      if (totalOverdueAmt <= 0) {
        if (elAgingEmpty) elAgingEmpty.classList.add('is-visible');
      } else {
        if (elAgingEmpty) elAgingEmpty.classList.remove('is-visible');
        if (agingCanvas && typeof window.Chart !== 'undefined') {
          baOverdueAgingChartInstance = new Chart(agingCanvas, {
            type: 'bar',
            data: {
              labels: agingBuckets.map(b => b.bucket),
              datasets: [{
                label: 'Unpaid Balance (₱)',
                data: agingBuckets.map(b => Number(b.unpaid_amount || 0)),
                backgroundColor: agingColors,
                borderRadius: 8,
                maxBarThickness: 26
              }]
            },
            plugins: [baBarValueLabelsPlugin],
            options: {
              indexAxis: 'y',
              responsive: true,
              maintainAspectRatio: false,
              layout: { padding: { right: 76 } },
              plugins: {
                legend: { display: false },
                baBarValueLabels: {
                  display: true,
                  formatMode: 'currencyNonZero'
                },
                tooltip: {
                  backgroundColor: '#F5F0E6',
                  titleColor: '#4A3728',
                  bodyColor: '#4A3728',
                  borderColor: '#B89B72',
                  borderWidth: 1,
                  callbacks: {
                    label: ctx => {
                      const b = agingBuckets[ctx.dataIndex] || {};
                      const tCount = Number(b.affected_tenants || 0);
                      const billCount = Number(b.bills_count || 0);
                      return ` Unpaid: ${formatPhpOwnerDash(b.unpaid_amount || 0)} (${tCount} tenant${tCount === 1 ? '' : 's'} · ${billCount} bill${billCount === 1 ? '' : 's'})`;
                    }
                  }
                }
              },
              scales: {
                x: {
                  beginAtZero: true,
                  grid: { color: 'rgba(140, 109, 67, 0.14)' },
                  ticks: { color: '#8C6D43', font: { size: 10.5, weight: '600' }, callback: v => `₱${Number(v).toLocaleString()}` }
                },
                y: {
                  grid: { display: false },
                  ticks: { color: '#4A3728', font: { size: 11, weight: '700' } }
                }
              }
            }
          });
        }
      }

      // -----------------------------------------------------------------------
      // CHART 4 / PILLAR 3A: NEXT-MONTH EXPECTED CASH FLOW KPI + 3-BAR CHART
      // -----------------------------------------------------------------------
      const cf = ba.predictive?.cash_flow_forecast || {};
      const elFcMonth = document.getElementById('baForecastMonthBadge');
      const elFcExp = document.getElementById('baForecastExpected');
      const elFcConf = document.getElementById('baForecastConfidenceBadge');
      const elFcSub = document.getElementById('baForecastSub');
      const elFcProjectedTotal = document.getElementById('baForecastProjectedTotal');
      const elFcRent = document.getElementById('baForecastRent');

      const baseUnitRent = Number(cf.occupied_unit_rent_potential || 0);
      const parkingAddons = Number(cf.parking_addons_potential || 0);
      const projectedCollection = Number(cf.expected_cash_inflow || 0);
      const collectionFactorPct = Number(cf.historical_collection_factor_pct || 0).toFixed(1);

      if (elFcMonth) {
        elFcMonth.textContent = cf.forecast_month_label
          ? `${cf.forecast_month_label} · Total ${formatPhpOwnerDash(projectedCollection)}`
          : `Total ${formatPhpOwnerDash(projectedCollection)}`;
      }
      if (elFcExp) elFcExp.textContent = formatPhpOwnerDash(projectedCollection);
      if (elFcConf) {
        elFcConf.textContent = cf.has_historical_baseline
          ? `Collection Rate: ${collectionFactorPct}%`
          : `Baseline: ${collectionFactorPct}%`;
      }
      if (elFcSub) {
        elFcSub.textContent = `For ${cf.forecast_month_label || 'next month'} · Parking/Add-ons: ${formatPhpOwnerDash(parkingAddons)}`;
      }
      if (elFcProjectedTotal) elFcProjectedTotal.textContent = formatPhpOwnerDash(projectedCollection);
      if (elFcRent) elFcRent.textContent = formatPhpOwnerDash(baseUnitRent + parkingAddons);

      const forecastCanvas = document.getElementById('chartCashFlowForecast');
      if (forecastCanvas && typeof window.Chart !== 'undefined') {
        if (baForecastChartInstance) {
          baForecastChartInstance.destroy();
          baForecastChartInstance = null;
        }
        if (typeof window.Chart.getChart === 'function') {
          const leftoverForecastChart = window.Chart.getChart(forecastCanvas);
          if (leftoverForecastChart) leftoverForecastChart.destroy();
        }
        baForecastChartInstance = new Chart(forecastCanvas, {
          type: 'bar',
          data: {
            labels: ['Expected Base Rent', 'Projected Collection', 'Parking & Add-ons'],
            datasets: [{
              label: 'Cash Flow (₱)',
              data: [baseUnitRent, projectedCollection, parkingAddons],
              backgroundColor: ['#B89B72', '#4A3728', '#4F775A'],
              borderColor: ['#8C6D43', '#4A3728', '#3B5E44'],
              borderWidth: 1.5,
              borderRadius: 10,
              maxBarThickness: 54
            }]
          },
          plugins: [baBarValueLabelsPlugin],
          options: {
            responsive: true,
            maintainAspectRatio: false,
            layout: { padding: { top: 24 } },
            plugins: {
              legend: { display: false },
              baBarValueLabels: {
                display: true,
                formatMode: 'currency'
              },
              tooltip: {
                backgroundColor: '#F5F0E6',
                titleColor: '#4A3728',
                bodyColor: '#4A3728',
                borderColor: '#B89B72',
                borderWidth: 1,
                callbacks: {
                  label: ctx => {
                    const idx = ctx.dataIndex;
                    const amt = formatPhpOwnerDash(ctx.parsed.y || 0);
                    if (idx === 0) return ` Base unit rent: ${amt}`;
                    if (idx === 1) return ` Projected inflow (${collectionFactorPct}% rate): ${amt}`;
                    return ` Assigned parking & storage: ${amt}`;
                  }
                }
              }
            },
            scales: {
              x: { grid: { display: false }, ticks: { color: '#4A3728', font: { size: 11, weight: '700' } } },
              y: {
                beginAtZero: true,
                grid: { color: 'rgba(140, 109, 67, 0.14)' },
                ticks: { color: '#8C6D43', font: { size: 11, weight: '600' }, callback: v => `₱${Number(v).toLocaleString()}` }
              }
            }
          }
        });
      }

      // -----------------------------------------------------------------------
      // PILLAR 2B: UNIT COLLECTION & WATCHLIST TABLE (RECONCILED WITH TOTAL RENT COLLECTED)
      // -----------------------------------------------------------------------
      const unitHealthRows = ba.diagnostic?.unit_health_index || [];
      const unitTbody = document.getElementById('baUnitOverviewTableBody');
      const unitTfoot = document.getElementById('baUnitOverviewTableFoot');
      const unitBadge = document.getElementById('baUnitCollectionBadge');
      const totalUnitCollected = unitHealthRows.reduce((sum, u) => sum + Number(u.unit_collected_rent || 0), 0);
      const totalUnitUnpaid = unitHealthRows.reduce((sum, u) => sum + Number(u.unit_unpaid_rent || 0), 0);
      const totalUnitOpenReqs = unitHealthRows.reduce((sum, u) => sum + Number(u.open_tickets || 0), 0);

      if (unitBadge) {
        unitBadge.textContent = `All-Time Verified · ${formatPhpOwnerDash(totalUnitCollected)}`;
      }
      if (unitTbody) {
        if (unitHealthRows.length === 0) {
          unitTbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#8C6D43;padding:24px;">No units configured yet.</td></tr>';
          if (unitTfoot) unitTfoot.innerHTML = '';
        } else {
          unitTbody.innerHTML = unitHealthRows.map(u => {
            const tier = u.health_tier || 'healthy';
            const tierLabel = tier === 'problematic' ? 'Needs Inspection' : (tier === 'monitor' ? 'Watchlist' : 'Healthy');
            const badgeStyle = tier === 'problematic'
              ? 'background:#4A3728;color:#F5F0E6;'
              : (tier === 'monitor' ? 'background:#8C6D43;color:#F5F0E6;' : 'background:#E8D8B0;color:#4A3728;');
            return `
              <tr>
                <td><strong>${escapeHtmlOwnerDash(u.unit_number)}</strong></td>
                <td style="white-space:nowrap;">${formatPhpOwnerDash(u.unit_collected_rent)}</td>
                <td style="white-space:nowrap;">${formatPhpOwnerDash(u.unit_unpaid_rent)}</td>
                <td style="white-space:nowrap;">${u.open_tickets} open <span style="color:#8C6D43;font-size:11px;">(${u.ticket_count} total)</span></td>
                <td style="white-space:nowrap;">
                  <span style="font-size:10.5px;font-weight:800;padding:3px 9px;border-radius:9999px;${badgeStyle}">${tierLabel}</span>
                </td>
              </tr>
            `;
          }).join('');
          if (unitTfoot) {
            unitTfoot.innerHTML = `
              <tr style="background:rgba(232, 216, 176, 0.52);font-weight:800;border-top:2px solid rgba(140, 109, 67, 0.3);">
                <td style="color:#4A3728;">Total (${unitHealthRows.length} ${unitHealthRows.length === 1 ? 'Unit' : 'Units'})</td>
                <td style="white-space:nowrap;color:#4A3728;">${formatPhpOwnerDash(totalUnitCollected)}</td>
                <td style="white-space:nowrap;color:#4A3728;">${formatPhpOwnerDash(totalUnitUnpaid)}</td>
                <td style="white-space:nowrap;color:#4A3728;">${totalUnitOpenReqs} open</td>
                <td style="white-space:nowrap;">
                  <span style="font-size:10.5px;font-weight:800;padding:3px 9px;border-radius:9999px;background:#E8D8B0;color:#4A3728;">Reconciled</span>
                </td>
              </tr>
            `;
          }
        }
      }

      // -----------------------------------------------------------------------
      // CHART 3 / PILLAR 2A: MAINTENANCE REQUESTS BY CATEGORY (SORTED HORIZONTAL BARS — VOLUME ONLY)
      // -----------------------------------------------------------------------
      const rawMaintRows = Array.isArray(ba.diagnostic?.pareto_maintenance) ? ba.diagnostic.pareto_maintenance : [];
      const sortedMaintRows = [...rawMaintRows].sort((a, b) => Number(b.ticket_count || 0) - Number(a.ticket_count || 0));
      const nonZeroMaintRows = sortedMaintRows.filter(r => Number(r.ticket_count || 0) > 0);
      const maintChartRows = nonZeroMaintRows.length > 0 ? nonZeroMaintRows : sortedMaintRows;
      const maintTotalRequests = sortedMaintRows.reduce((s, r) => s + Number(r.ticket_count || 0), 0);

      const elMaintBadge = document.getElementById('baMaintenanceTotalBadge');
      const elMaintTopCat = document.getElementById('baMaintenanceTopCat');
      const elMaintTotalReqs = document.getElementById('baMaintenanceTotalRequests');
      const elMaintEmpty = document.getElementById('baMaintenanceEmpty');
      const maintCanvas = document.getElementById('chartMaintenanceCategory');
      const maintPalette = ['#4A3728', '#8C6D43', '#B89B72', '#C9B18B', '#D4BD94', '#E8D8B0'];

      if (elMaintBadge) elMaintBadge.textContent = `${maintTotalRequests} Request${maintTotalRequests === 1 ? '' : 's'}`;
      if (elMaintTopCat) {
        elMaintTopCat.textContent = nonZeroMaintRows.length > 0
          ? `${nonZeroMaintRows[0].category} (${Number(nonZeroMaintRows[0].ticket_count || 0)})`
          : 'No Requests Yet';
      }
      if (elMaintTotalReqs) elMaintTotalReqs.textContent = `${maintTotalRequests} Request${maintTotalRequests === 1 ? '' : 's'}`;

      if (baParetoChartInstance) {
        baParetoChartInstance.destroy();
        baParetoChartInstance = null;
      }
      if (maintCanvas && typeof window.Chart !== 'undefined' && typeof window.Chart.getChart === 'function') {
        const leftoverMaintChart = window.Chart.getChart(maintCanvas);
        if (leftoverMaintChart) leftoverMaintChart.destroy();
      }
      if (maintTotalRequests === 0) {
        if (elMaintEmpty) elMaintEmpty.classList.add('is-visible');
      } else {
        if (elMaintEmpty) elMaintEmpty.classList.remove('is-visible');
        if (maintCanvas && typeof window.Chart !== 'undefined') {
          baParetoChartInstance = new Chart(maintCanvas, {
            type: 'bar',
            data: {
              labels: maintChartRows.map(r => r.category),
              datasets: [{
                label: 'Requests',
                data: maintChartRows.map(r => Number(r.ticket_count || 0)),
                backgroundColor: maintChartRows.map((_, idx) => maintPalette[idx % maintPalette.length]),
                borderRadius: 8,
                maxBarThickness: 26
              }]
            },
            plugins: [baBarValueLabelsPlugin],
            options: {
              indexAxis: 'y',
              responsive: true,
              maintainAspectRatio: false,
              animation: { duration: 300 },
              layout: { padding: { right: 36 } },
              plugins: {
                legend: { display: false },
                baBarValueLabels: {
                  display: true,
                  formatMode: 'intNonZero'
                },
                tooltip: {
                  backgroundColor: '#F5F0E6',
                  titleColor: '#4A3728',
                  bodyColor: '#4A3728',
                  borderColor: '#B89B72',
                  borderWidth: 1,
                  callbacks: {
                    label: ctx => {
                      const row = maintChartRows[ctx.dataIndex] || {};
                      const cnt = Number(row.ticket_count || 0);
                      const share = Number(row.request_share_percentage || 0).toFixed(1);
                      return ` Requests: ${cnt} (${share}%)`;
                    }
                  }
                }
              },
              scales: {
                x: {
                  beginAtZero: true,
                  grid: { color: 'rgba(140, 109, 67, 0.14)' },
                  ticks: { color: '#8C6D43', font: { size: 11, weight: '600' }, stepSize: 1, precision: 0 }
                },
                y: {
                  grid: { display: false },
                  ticks: { color: '#4A3728', font: { size: 11.5, weight: '700' } }
                }
              }
            }
          });
        }
      }
    }

    // Load Deduplicated Owner Dashboard Overview & 4 BA Pillars
    async function loadDashboardAnalytics() {
      try {
        const res = await fetch('api/analytics_api.php', { cache: 'no-store' });
        const data = await res.json();
        if (data.status === 'success' && data.kpis) {
          const fin = data.kpis.financials || {};
          const units = data.kpis.units || {};
          const maint = data.kpis.maintenance || {};
          const reports = data.kpis.reports || {};
          const pendingApprovals = Number(data.kpis.manual_verification?.pending_receipts_count || 0);

          // 1. Total Rent Collected (Single Source)
          const now = new Date();
          const curMonthKey = data.current_month_key || `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
          const monthlyArr = Array.isArray(data.charts?.monthly_collection_efficiency)
            ? data.charts.monthly_collection_efficiency
            : [];
          const curMonthRow = monthlyArr.find(m => m.month_key === curMonthKey);
          const allTimeCollected = Number(fin.total_revenue_collected || 0);
          const thisMonthCollected = curMonthRow ? Number(curMonthRow.collected_rent || 0) : 0;

          const elRev = document.getElementById('kpiRevenue');
          const elPaidTag = document.getElementById('kpiPaidTag');
          const elRevSub = document.getElementById('kpiRevenueSubtitle');
          if (elRev) {
            elRev.textContent = formatPhpOwnerDash(allTimeCollected);
          }
          if (elPaidTag) {
            elPaidTag.textContent = `${Number(fin.overall_collection_efficiency_pct || 0).toFixed(1)}% Paid`;
          }
          if (elRevSub) {
            elRevSub.textContent = thisMonthCollected > 0
              ? `All-time verified · This month (${curMonthRow.month_label || curMonthKey}): ${formatPhpOwnerDash(thisMonthCollected)}`
              : 'All-time verified rent collected';
          }

          // 2. Pending & Unpaid Rent (Single Source)
          const elOut = document.getElementById('kpiOutstanding');
          const elPendTag = document.getElementById('kpiPendingApprovalTag');
          if (elOut) {
            elOut.textContent = formatPhpOwnerDash(fin.total_outstanding_balance || 0);
          }
          if (elPendTag) {
            elPendTag.textContent = pendingApprovals > 0 ? `${pendingApprovals} Waiting for Approval` : 'Up to Date';
            elPendTag.classList.toggle('accent', pendingApprovals > 0);
          }

          // 3. Open Requests (Maintenance + Tenant Requests combined once)
          const openMaint = Number(maint.active_tickets || 0);
          const resolvedMaint = Number(maint.resolved_tickets || 0);
          const pendReports = Number(reports.pending_reports || 0);
          const revReports = Number(reports.reviewed_reports || 0);
          const totalOpen = openMaint + pendReports;
          const elOpenReq = document.getElementById('kpiOpenRequestsCount');
          const elMaintTag = document.getElementById('kpiMaintStatusTag');
          const elOpenReqSub = document.getElementById('kpiOpenRequestsSub');
          if (elOpenReq) elOpenReq.textContent = String(totalOpen);
          if (elMaintTag) {
            elMaintTag.textContent = totalOpen > 0 ? 'Needs Attention' : 'All Clear';
            elMaintTag.classList.toggle('accent', totalOpen > 0);
          }
          if (elOpenReqSub) {
            elOpenReqSub.textContent = `${openMaint} Maintenance · ${pendReports} Tenant Request${pendReports === 1 ? '' : 's'}`;
          }

          // Reconcile sidebar & tab count badges with live analytics
          const syncBadge = (id, val, hideWhenZero = false) => {
            const b = document.getElementById(id);
            if (!b) return;
            b.textContent = String(val);
            if (hideWhenZero) {
              b.style.display = val > 0 ? 'inline-flex' : 'none';
            }
          };
          syncBadge('sidebarPaymentCountBadge', pendingApprovals, true);
          syncBadge('pendingVerificationCountBadge', pendingApprovals, false);
          syncBadge('sidebarTicketCountBadge', openMaint, true);
          syncBadge('activeTicketCountBadge', openMaint, false);
          syncBadge('completedTicketCountBadge', resolvedMaint, false);
          syncBadge('sidebarReportCountBadge', pendReports, true);
          syncBadge('pendingReportsCountBadge', pendReports, false);
          syncBadge('reviewedReportsCountBadge', revReports, false);

          // 5. Hydrate all Business Analytics Charts & Reconciled Unit Collection Table
          if (data.business_analytics) {
            renderBusinessAnalyticsPillars(data.business_analytics, monthlyArr, data.kpis);
          }

          if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
          }
        }
      } catch (e) {
        console.warn('Analytics loading error:', e);
      }
    }

    document.addEventListener('DOMContentLoaded', () => {
      initGlobalOwnerSearch();
      loadDashboardAnalytics();
      if (typeof renderCompletedTicketsView === 'function') renderCompletedTicketsView(true);
      if (typeof renderReportsFolderViews === 'function') renderReportsFolderViews(true);
      if (typeof applyPaymentFilters === 'function') applyPaymentFilters(true);
      if (typeof applyArchivedFilters === 'function') applyArchivedFilters(true);
      const urlParams = new URLSearchParams(window.location.search);
      if (urlParams.get('tab') === 'archived' || urlParams.get('section') === 'archived' || window.location.hash === '#directoryArchivedView') {
        if (typeof switchSection === 'function' && typeof switchDirectoryTab === 'function') {
          switchSection('sectionDirectory', document.getElementById('navTenantDirectory'));
          switchDirectoryTab('archived');
        }
      }
    });
  </script>
  <!-- Real-time Centralized Notification Client Handler -->
  <script src="assets/js/notifications.js"></script>
  <script>
    (function() {
      let notifFetchInFlight = false;

      function escNotifHtml(str) {
        if (!str) return '';
        return String(str)
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;')
          .replace(/'/g, '&#039;');
      }

      function getNotifIconMarkup(type) {
        switch (type) {
          case 'payment':
            return '<div class="notif-icon-circle notif-icon-payment"><i data-lucide="receipt" aria-hidden="true"></i></div>';
          case 'maintenance':
            return '<div class="notif-icon-circle notif-icon-maintenance"><i data-lucide="wrench" aria-hidden="true"></i></div>';
          case 'report':
            return '<div class="notif-icon-circle notif-icon-announcement"><i data-lucide="file-text" aria-hidden="true"></i></div>';
          case 'announcement':
            return '<div class="notif-icon-circle notif-icon-announcement"><i data-lucide="bell" aria-hidden="true"></i></div>';
          case 'account':
          default:
            return '<div class="notif-icon-circle notif-icon-account"><i data-lucide="user-round" aria-hidden="true"></i></div>';
        }
      }

      function renderFriendlyEmptyState() {
        const listContainer = document.getElementById('notificationListContainer');
        if (!listContainer) return;
        listContainer.innerHTML = `
          <div class="notification-empty-state">
            <div class="empty-icon"><i data-lucide="bell-off" aria-hidden="true"></i></div>
            <h4>No Notifications Yet</h4>
            <p>You're all caught up! No new notifications at this time.</p>
          </div>
        `;
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
          window.lucide.createIcons();
        }
      }

      function renderNotificationListSafe(data) {
        const unreadCount = parseInt((data && data.unread_count) || 0, 10) || 0;
        const badge = document.getElementById('notificationBadge');
        const unreadPill = document.getElementById('notificationUnreadPill');
        const listContainer = document.getElementById('notificationListContainer');

        if (badge) {
          if (unreadCount > 0) {
            badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
            badge.style.display = 'flex';
          } else {
            badge.style.display = 'none';
          }
        }

        if (unreadPill) {
          if (unreadCount > 0) {
            unreadPill.textContent = `${unreadCount} new`;
            unreadPill.style.display = 'inline-block';
          } else {
            unreadPill.style.display = 'none';
          }
        }

        if (!listContainer) return;
        const items = (data && Array.isArray(data.notifications)) ? data.notifications : [];
        if (items.length === 0) {
          renderFriendlyEmptyState();
          return;
        }

        listContainer.innerHTML = items.map(n => {
          const isUnread = parseInt(n.is_read, 10) === 0;
          return `
            <div class="notification-item ${isUnread ? 'unread' : 'read'}"
                 data-id="${n.id}"
                 data-link="${escNotifHtml(n.link || '')}"
                 data-ref-id="${escNotifHtml(n.reference_id || '')}"
                 data-ref-type="${escNotifHtml(n.reference_type || '')}"
                 data-type="${escNotifHtml(n.type || '')}"
                 onclick="handleNotificationClick(event, ${n.id}, '${escNotifHtml(n.link || '')}', '${escNotifHtml(n.reference_id || '')}', '${escNotifHtml(n.reference_type || '')}', '${escNotifHtml(n.type || '')}')"
                 onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();handleNotificationClick(event, ${n.id}, '${escNotifHtml(n.link || '')}', '${escNotifHtml(n.reference_id || '')}', '${escNotifHtml(n.reference_type || '')}', '${escNotifHtml(n.type || '')}');}"
                 role="button"
                 tabindex="0">
              ${getNotifIconMarkup(n.type)}
              <div class="notif-content">
                <div class="notif-title">${escNotifHtml(n.title)}</div>
                <div class="notif-message">${escNotifHtml(n.message)}</div>
                <div class="notif-time">${escNotifHtml(n.time_ago || '')}${n.formatted_date ? ' • ' + escNotifHtml(n.formatted_date) : ''}</div>
              </div>
              ${isUnread ? '<span class="notification-unread-dot" title="Unread"></span>' : ''}
            </div>
          `;
        }).join('');

        if (window.lucide && typeof window.lucide.createIcons === 'function') {
          window.lucide.createIcons();
        }
      }

      function ensureBellAlwaysInteractive() {
        const bellBtn = document.getElementById('headerNotificationBtn');
        if (!bellBtn) return;
        bellBtn.disabled = false;
        bellBtn.removeAttribute('disabled');
        bellBtn.removeAttribute('aria-disabled');
        bellBtn.style.pointerEvents = 'auto';
        bellBtn.style.cursor = 'pointer';
      }

      window.loadNotifications = function(silent = false) {
        if (notifFetchInFlight) return;
        notifFetchInFlight = true;
        fetch('api/notification_api.php?action=list', { cache: 'no-store' })
          .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
          })
          .then(data => {
            notifFetchInFlight = false;
            if (data && data.status === 'success') {
              renderNotificationListSafe(data);
            } else {
              renderFriendlyEmptyState();
            }
          })
          .catch(err => {
            notifFetchInFlight = false;
            const listContainer = document.getElementById('notificationListContainer');
            if (listContainer && !listContainer.querySelector('.notification-item')) {
              renderFriendlyEmptyState();
            }
            if (!silent) console.warn('Notification load notice:', err);
          });
      };

      window.closeNotificationPanel = function() {
        const notifPanel = document.getElementById('notificationDropdown');
        const bellBtn = document.getElementById('headerNotificationBtn');
        if (notifPanel) notifPanel.classList.remove('show');
        if (bellBtn) bellBtn.setAttribute('aria-expanded', 'false');
      };

      window.toggleNotificationPanel = function(e) {
        if (e) {
          e.preventDefault();
          e.stopPropagation();
        }
        ensureBellAlwaysInteractive();

        const settingsPanel = document.getElementById('settingsDropdown');
        if (settingsPanel) settingsPanel.classList.remove('show');
        if (typeof closeGlobalSearchDropdown === 'function') {
          closeGlobalSearchDropdown();
        }

        const notifPanel = document.getElementById('notificationDropdown');
        const bellBtn = document.getElementById('headerNotificationBtn');
        if (!notifPanel) return;

        const isShowing = notifPanel.classList.toggle('show');
        if (bellBtn) bellBtn.setAttribute('aria-expanded', isShowing ? 'true' : 'false');

        if (isShowing) {
          const listContainer = document.getElementById('notificationListContainer');
          if (listContainer && !listContainer.querySelector('.notification-item') && !listContainer.querySelector('.notification-empty-state')) {
            renderFriendlyEmptyState();
          }
          window.loadNotifications(true);
        }
      };

      document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
          const notifPanel = document.getElementById('notificationDropdown');
          if (notifPanel && notifPanel.classList.contains('show')) {
            window.closeNotificationPanel();
          }
        }
      });

      document.addEventListener('click', function(e) {
        const notifPanel = document.getElementById('notificationDropdown');
        if (notifPanel && notifPanel.classList.contains('show')) {
          if (!e.target.closest('#headerNotificationBtn') && !e.target.closest('#notificationDropdown')) {
            window.closeNotificationPanel();
          }
        }
      });

      ensureBellAlwaysInteractive();
      if (document.readyState !== 'loading') {
        window.loadNotifications(true);
      } else {
        document.addEventListener('DOMContentLoaded', () => {
          ensureBellAlwaysInteractive();
          window.loadNotifications(true);
        });
      }
    })();

    (function initOwnerLiveGreetingClock() {
      const greetingEl = document.getElementById('ownerGreetingPrefix');
      const clockEl = document.getElementById('ownerLiveDateTime');
      if (!greetingEl && !clockEl) return;

      const updateClock = () => {
        const now = new Date();
        const hrParts = new Intl.DateTimeFormat('en-US', {
          timeZone: 'Asia/Manila',
          hour: 'numeric',
          hour12: false
        }).formatToParts(now);
        const hrPart = hrParts.find(p => p.type === 'hour');
        const hour = hrPart ? (parseInt(hrPart.value, 10) % 24) : now.getHours();

        if (greetingEl) {
          greetingEl.textContent = (hour >= 5 && hour < 12)
            ? 'Good Morning'
            : ((hour >= 12 && hour < 18) ? 'Good Afternoon' : 'Good Evening');
        }
        if (clockEl) {
          const datePart = new Intl.DateTimeFormat('en-US', {
            timeZone: 'Asia/Manila',
            weekday: 'long',
            month: 'long',
            day: 'numeric',
            year: 'numeric'
          }).format(now);
          const timePart = new Intl.DateTimeFormat('en-US', {
            timeZone: 'Asia/Manila',
            hour: 'numeric',
            minute: '2-digit',
            second: '2-digit',
            hour12: true
          }).format(now);
          clockEl.textContent = `${datePart} \u2022 ${timePart}`;
        }
      };

      updateClock();
      setInterval(updateClock, 1000);
    })();

    window.toggleDashboardChartCard = function toggleDashboardChartCard(btn) {
      if (!btn) return;
      const card = btn.closest('.ba-card');
      if (!card) return;

      const isCollapsed = card.classList.toggle('is-collapsed');
      btn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');

      if (!isCollapsed) {
        const collapsible = card.querySelector('.ba-card-collapsible');
        const resizeNestedCharts = () => {
          const canvases = card.querySelectorAll('canvas');
          canvases.forEach((canvas) => {
            if (window.Chart && typeof window.Chart.getChart === 'function') {
              const chart = window.Chart.getChart(canvas);
              if (chart && typeof chart.resize === 'function') {
                chart.resize();
              }
            }
          });
        };

        if (collapsible) {
          const onEnd = (e) => {
            if (e.target === collapsible && e.propertyName === 'grid-template-rows') {
              collapsible.removeEventListener('transitionend', onEnd);
              resizeNestedCharts();
            }
          };
          collapsible.addEventListener('transitionend', onEnd);
        }

        requestAnimationFrame(() => {
          resizeNestedCharts();
          setTimeout(resizeNestedCharts, 340);
        });
      }
    };

    (function initMobileSidebarCloseButton() {
      const injectCloseBtn = () => {
        const header = document.querySelector('#appSidebar .sidebar-top-header');
        if (!header || document.getElementById('mobileSidebarCloseBtn')) return;

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.id = 'mobileSidebarCloseBtn';
        closeBtn.className = 'mobile-sidebar-close-btn';
        closeBtn.setAttribute('aria-label', 'Close Navigation Menu');
        closeBtn.setAttribute('title', 'Close Menu');
        closeBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="pointer-events: none;"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';
        closeBtn.addEventListener('click', function (e) {
          e.preventDefault();
          e.stopPropagation();
          if (typeof window.closeSidebarMobile === 'function') {
            window.closeSidebarMobile();
          } else {
            const sb = document.getElementById('appSidebar');
            const overlay = document.querySelector('.sidebar-overlay');
            if (sb) sb.classList.remove('mobile-open');
            if (overlay) {
              overlay.classList.remove('active');
              overlay.style.display = 'none';
              overlay.style.pointerEvents = 'none';
            }
          }
        });
        header.appendChild(closeBtn);
      };

      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', injectCloseBtn);
      } else {
        injectCloseBtn();
      }
    })();
  </script>
  <?php require_once __DIR__ . '/includes/session_guard.php'; ?>
</body>
</html>
