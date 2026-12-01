<?php
/**
 * RentConnect - Tenant Management & Automatic Archiving Service
 * Handles tenant move-out status, settlement auditing, and automatic archiving of fully-settled moved-out tenants.
 */

declare(strict_types=1);

class TenantService
{
    private static function normalizeDate(?string $dateStr): ?string
    {
        if ($dateStr === null) {
            return null;
        }
        $trimmed = trim($dateStr);
        if ($trimmed === '') {
            return null;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $trimmed);
        if ($dt && $dt->format('Y-m-d') === $trimmed) {
            return $trimmed;
        }
        return null;
    }

    /**
     * Audit whether a tenant has fully settled all financial obligations.
     * Conditions for full settlement:
     * 1. No unpaid bills remain (unpaid, overdue, pending_setup, rejected).
     * 2. No outstanding rental balances remain (amount_due > amount_paid).
     * 3. No pending payment verification requests remain (status = 'pending').
     *
     * @param PDO $pdo
     * @param int $tenantId
     * @return array Audit result including is_settled, pending_count, unpaid_count, unpaid_balance, unsettled_items, reasons
     */
    public static function checkTenantSettlement(PDO $pdo, int $tenantId): array
    {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) AS total_records,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('unpaid', 'overdue', 'pending_setup', 'rejected') AND LOWER(TRIM(COALESCE(payment_type, 'Rent'))) != 'advance payment' THEN 1 ELSE 0 END) AS unpaid_count,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(payment_type, 'Rent'))) != 'advance payment' AND LOWER(TRIM(COALESCE(status, ''))) != 'pending_setup' AND (COALESCE(amount_due, 0) - COALESCE(amount_paid, 0)) > 0.01 THEN (amount_due - amount_paid) ELSE 0 END) AS total_unpaid_balance,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(payment_type, 'Rent'))) != 'advance payment' AND LOWER(TRIM(COALESCE(status, ''))) != 'pending_setup' THEN COALESCE(amount_due, 0) ELSE 0 END) AS total_amount_due,
                SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('approved', 'verified', 'paid') THEN COALESCE(CASE WHEN COALESCE(amount_paid, 0) > 0 THEN amount_paid ELSE COALESCE(amount_due, 0) END, 0) ELSE 0 END) AS total_amount_paid
            FROM payments 
            WHERE tenant_id = :tid
        ");
        $stmt->execute([':tid' => $tenantId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);

        $totalRecords  = (int)($res['total_records'] ?? 0);
        $pendingCount  = (int)($res['pending_count'] ?? 0);
        $unpaidCount   = (int)($res['unpaid_count'] ?? 0);
        $totalDue      = round((float)($res['total_amount_due'] ?? 0.0), 2);
        $totalPaid     = round((float)($res['total_amount_paid'] ?? 0.0), 2);
        $netBalance    = round($totalDue - $totalPaid, 2);
        $actualOwed    = max(0.0, $netBalance);
        $advanceCredit = ($netBalance < -0.01) ? round(abs($netBalance), 2) : 0.0;
        $unpaidBalance = ($actualOwed > 0.01) ? $actualOwed : 0.0;
        if ($actualOwed <= 0.01) {
            $unpaidCount = 0;
            $unpaidBalance = 0.0;
        }

        $itemStmt = $pdo->prepare("
            SELECT id, payment_type, billing_cycle, due_date, amount_due, amount_paid, status, receipt_filename
            FROM payments
            WHERE tenant_id = :tid
              AND (LOWER(TRIM(COALESCE(status, ''))) NOT IN ('approved', 'verified', 'paid') OR (COALESCE(amount_due, 0) - COALESCE(amount_paid, 0)) > 0.01)
            ORDER BY billing_cycle DESC, id DESC
        ");
        $itemStmt->execute([':tid' => $tenantId]);
        $rawItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $statusLabels = [
            'pending'       => 'Pending Verification',
            'unpaid'        => 'Unpaid Bill',
            'overdue'       => 'Overdue Bill',
            'pending_setup' => 'Awaiting Setup',
            'rejected'      => 'Rejected Receipt',
            'approved'      => 'Balance Remaining',
        ];

        $unsettledItems = [];
        $maxOverdueDays = 0;
        $earliestOverdueDueDate = null;
        $earliestUnpaidDueDate = null;
        foreach ($rawItems as $item) {
            $pTypeLower = strtolower(trim((string)($item['payment_type'] ?? 'rent')));
            $st   = strtolower(trim((string)($item['status'] ?? 'unpaid')));
            // Skip non-pending items if net advance credit already settles all obligations
            if ($netBalance <= 0.01 && $st !== 'pending') {
                continue;
            }
            $due  = round((float)($item['amount_due'] ?? 0), 2);
            $paid = round((float)($item['amount_paid'] ?? 0), 2);
            $bal  = ($pTypeLower === 'advance payment') ? 0.0 : round(max(0.0, $due - $paid), 2);
            $bc   = $item['billing_cycle'] ?? null;
            $dd   = $item['due_date'] ?? null;
            $daysLate = self::computeDaysLate($dd);

            $isLateUnpaidItem = ($netBalance > 0.01) && ($pTypeLower !== 'advance payment') && (
                in_array($st, ['unpaid', 'overdue', 'rejected', 'pending_setup'], true)
                || ($st !== 'approved' && $st !== 'verified' && $st !== 'paid' && $st !== 'pending' && $bal > 0.01)
            );
            if ($isLateUnpaidItem && !empty($dd)) {
                $ddNorm = date('Y-m-d', strtotime((string)$dd));
                if ($earliestUnpaidDueDate === null || $ddNorm < $earliestUnpaidDueDate) {
                    $earliestUnpaidDueDate = $ddNorm;
                }
            }
            if ($isLateUnpaidItem && $daysLate !== null && $daysLate > 0) {
                if ($daysLate > $maxOverdueDays) {
                    $maxOverdueDays = $daysLate;
                }
                if (!empty($dd) && ($earliestOverdueDueDate === null || strtotime((string)$dd) < strtotime((string)$earliestOverdueDueDate))) {
                    $earliestOverdueDueDate = (string)$dd;
                }
            }

            $unsettledItems[] = [
                'id'                      => (int)$item['id'],
                'payment_type'            => $item['payment_type'] ?: 'Rent',
                'billing_cycle'           => $bc,
                'billing_cycle_formatted' => $bc ? date('F Y', strtotime($bc)) : '—',
                'due_date'                => $dd,
                'due_date_formatted'      => $dd ? date('M d, Y', strtotime($dd)) : '—',
                'amount_due'              => $due,
                'amount_due_formatted'    => '₱' . number_format($due, 2),
                'amount_paid'             => $paid,
                'amount_paid_formatted'   => '₱' . number_format($paid, 2),
                'balance'                 => $bal,
                'balance_formatted'       => '₱' . number_format($bal, 2),
                'status'                  => $st,
                'status_label'            => $statusLabels[$st] ?? ucfirst(str_replace('_', ' ', $st)),
                'has_receipt'             => !empty($item['receipt_filename']),
                'days_late'               => $daysLate,
            ];
        }

        $isSettled = ($pendingCount === 0 && $unpaidCount === 0 && $unpaidBalance <= 0.01);

        $reasons = [];
        if ($pendingCount > 0) {
            $reasons[] = "{$pendingCount} payment receipt" . ($pendingCount === 1 ? '' : 's') . " awaiting verification";
        }
        if ($unpaidCount > 0) {
            $reasons[] = "{$unpaidCount} unpaid or overdue bill" . ($unpaidCount === 1 ? '' : 's');
        }
        if ($unpaidBalance > 0.01) {
            $reasons[] = "outstanding balance of ₱" . number_format($unpaidBalance, 2);
        }

        return [
            'is_settled'                => $isSettled,
            'has_unpaid_balance'        => ($actualOwed > 0.01),
            'actual_owed'               => $actualOwed,
            'total_records'             => $totalRecords,
            'pending_count'             => $pendingCount,
            'unpaid_count'              => $unpaidCount,
            'unpaid_balance'            => $unpaidBalance,
            'unpaid_balance_formatted'  => '₱' . number_format($unpaidBalance, 2),
            'net_balance'               => $netBalance,
            'advance_credit'            => $advanceCredit,
            'advance_credit_formatted'  => $advanceCredit > 0.01 ? ('+₱' . number_format($advanceCredit, 2)) : '₱0.00',
            'is_credit_balance'         => $advanceCredit > 0.01,
            'total_amount_due'          => $totalDue,
            'total_amount_paid'         => $totalPaid,
            'overdue_days'              => $maxOverdueDays,
            'earliest_overdue_due_date' => $earliestOverdueDueDate,
            'earliest_unpaid_due_date'  => $earliestUnpaidDueDate,
            'unsettled_items'           => $unsettledItems,
            'reasons'                   => $reasons,
            'reason_text'               => !empty($reasons) ? implode(', ', $reasons) : 'All bills and charges are fully settled'
        ];
    }

    /**
     * Mark a tenant as Moved Out and automatically archive if all obligations are settled.
     * Runs inside a database transaction with row-level locking to guarantee consistency and
     * prevent double execution or bypassing unsettled payment obligations.
     *
     * @param PDO $pdo
     * @param int $tenantId
     * @param string|null $moveOutDate Optional official move-out date (YYYY-MM-DD)
     * @param bool $confirmSettlement Explicit owner/admin confirmation that bills were checked
     * @return array Action result
     */
    public static function markMovedOut(PDO $pdo, int $tenantId, ?string $moveOutDate = null, bool $confirmSettlement = true): array
    {
        if (!$confirmSettlement) {
            return [
                'status'  => 'error',
                'code'    => 'confirmation_required',
                'message' => 'Please confirm whether all outstanding bills and pending payments have been settled.'
            ];
        }

        $explicitDate = self::normalizeDate($moveOutDate);
        if ($moveOutDate !== null && trim($moveOutDate) !== '' && $explicitDate === null) {
            return [
                'status'  => 'error',
                'code'    => 'invalid_date',
                'message' => 'Invalid move-out date format. Expected YYYY-MM-DD.'
            ];
        }

        $startedTransaction = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTransaction = true;
        }

        try {
            // PostgreSQL: FOR UPDATE cannot be applied to the nullable side of a LEFT JOIN.
            // Lock the users row first, then fetch unit_number separately.
            $stmt = $pdo->prepare("
                SELECT u.*
                FROM users u
                WHERE u.id = :id AND u.role = 'tenant'
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([':id' => $tenantId]);
            $tenant = $stmt->fetch(PDO::FETCH_ASSOC);

            // Fetch unit_number separately if needed
            if ($tenant && !empty($tenant['unit_id'])) {
                $uStmt = $pdo->prepare("SELECT unit_number FROM units WHERE id = :uid LIMIT 1");
                $uStmt->execute([':uid' => $tenant['unit_id']]);
                $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                $tenant['unit_number'] = $uRow['unit_number'] ?? null;
            } else if ($tenant) {
                $tenant['unit_number'] = null;
            }

            if (!$tenant) {
                if ($startedTransaction) {
                    $pdo->rollBack();
                }
                return [
                    'status'  => 'error',
                    'code'    => 'not_found',
                    'message' => 'Tenant account not found.'
                ];
            }

            $isArchived = filter_var($tenant['is_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $isActive = filter_var($tenant['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isArchived || !$isActive || !empty($tenant['deleted_at'])) {
                if ($startedTransaction) {
                    $pdo->rollBack();
                }
                return [
                    'status'  => 'error',
                    'code'    => 'already_archived',
                    'message' => 'Tenant account has already been archived.'
                ];
            }

            $resolvedMoveOutDate = $explicitDate ?? (!empty($tenant['move_out_date']) ? (string)$tenant['move_out_date'] : date('Y-m-d'));

            // Lock tenant payment rows inside the transaction before auditing settlement
            $lockPaymentsStmt = $pdo->prepare("SELECT id FROM payments WHERE tenant_id = :tid FOR UPDATE");
            $lockPaymentsStmt->execute([':tid' => $tenantId]);
            $lockPaymentsStmt->fetchAll(PDO::FETCH_COLUMN);

            // Backend validation: audit all billing & verification records
            $settlement = self::checkTenantSettlement($pdo, $tenantId);

            $unitId = (int)($tenant['unit_id'] ?? 0);
            $unitNumber = $tenant['unit_number'] ?? ($tenant['archived_unit_number'] ?? 'Unit');
            $monthlyRent = (float)($tenant['monthly_rent'] ?? ($tenant['archived_monthly_rent'] ?? 0));

            // Capture assigned additional rental spaces for permanent record
            $spacesStmt = $pdo->prepare("
                SELECT space_number, space_name, monthly_fee 
                FROM additional_spaces 
                WHERE assigned_tenant_id = :tid 
                ORDER BY space_number ASC
            ");
            $spacesStmt->execute([':tid' => $tenantId]);
            $spacesRows = $spacesStmt->fetchAll(PDO::FETCH_ASSOC);
            $spacesParts = [];
            foreach ($spacesRows as $sr) {
                $spacesParts[] = "{$sr['space_name']} (₱" . number_format((float)$sr['monthly_fee'], 2) . "/mo)";
            }
            $archivedSpacesText = !empty($spacesParts) ? implode(', ', $spacesParts) : ($tenant['archived_spaces_text'] ?? null);

            // 1. Decoupled Unit Vacancy Logic: Immediately make the physical unit "Available" for new tenants
            if ($unitId > 0) {
                $pdo->prepare("
                    UPDATE units 
                    SET status = 'available', 
                        occupant_id = NULL 
                    WHERE id = :uid
                ")->execute([':uid' => $unitId]);
            }

            // Also release any rented additional spaces so they become available
            $pdo->prepare("
                UPDATE additional_spaces 
                SET status = 'available', 
                    assigned_tenant_id = NULL, 
                    assigned_unit_id = NULL, 
                    rented_at = NULL 
                WHERE assigned_tenant_id = :id
            ")->execute([':id' => $tenantId]);

            // Release apartment_settings active_tenant_id if set
            $pdo->prepare("UPDATE apartment_settings SET active_tenant_id = NULL WHERE active_tenant_id = :id")->execute([':id' => $tenantId]);

            // CASE 1: Tenant has an UNPAID balance (Outstanding bills or pending payment verification)
            // Decoupled Archival: Do NOT archive tenant. Their account must remain active in the system until balance is fully settled.
            if (!$settlement['is_settled']) {
                $pdo->prepare("
                    UPDATE users 
                    SET rental_status = 'moved_out', 
                        move_out_date = :move_out_date,
                        archived_unit_number = COALESCE(archived_unit_number, :a_unit_num),
                        archived_monthly_rent = COALESCE(archived_monthly_rent, :a_rent),
                        archived_spaces_text = COALESCE(archived_spaces_text, :a_spaces),
                        unit_id = NULL,
                        is_active = TRUE,
                        is_archived = FALSE,
                        updated_at = NOW() 
                    WHERE id = :id
                ")->execute([
                    ':move_out_date' => $resolvedMoveOutDate,
                    ':a_unit_num'    => $unitNumber,
                    ':a_rent'        => $monthlyRent,
                    ':a_spaces'      => $archivedSpacesText,
                    ':id'            => $tenantId
                ]);

                if ($startedTransaction) {
                    $pdo->commit();
                }

                $balanceFormatted = number_format((float)($settlement['actual_owed'] ?? ($settlement['unpaid_balance'] ?? 0)), 2);
                return [
                    'status'                   => 'success',
                    'archived'                 => false,
                    'is_unpaid'                => true,
                    'tenant_id'                => $tenantId,
                    'tenant_name'              => $tenant['name'],
                    'unit_id'                  => $unitId,
                    'unit_number'              => $unitNumber,
                    'unit_available'           => true,
                    'rental_status'            => 'moved_out',
                    'move_out_date'            => $resolvedMoveOutDate,
                    'move_out_date_formatted'  => date('M d, Y', strtotime($resolvedMoveOutDate)),
                    'settlement'               => $settlement,
                    'message'                  => "Tenant '{$tenant['name']}' has been marked as Moved Out. Unit {$unitNumber} is now Available for new occupants. Because an outstanding balance remains (₱{$balanceFormatted}), the account remains active with restricted access until all dues are paid."
                ];
            }

            // CASE 2: Fully settled tenant — transfer to Archived Tenants immediately
            $pdo->prepare("
                UPDATE users 
                SET rental_status = 'moved_out', 
                    move_out_date = :move_out_date,
                    updated_at = NOW() 
                WHERE id = :id
            ")->execute([
                ':move_out_date' => $resolvedMoveOutDate,
                ':id'            => $tenantId
            ]);
            $tenant['move_out_date'] = $resolvedMoveOutDate;
            $tenant['rental_status'] = 'moved_out';

            $archivedOk = self::archiveSettledTenant($pdo, $tenantId, $tenant, $resolvedMoveOutDate);
            if (!$archivedOk) {
                if ($startedTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return [
                    'status'  => 'error',
                    'code'    => 'archive_failed',
                    'message' => 'Unable to complete automatic archiving. Please refresh and try again.'
                ];
            }

            if ($startedTransaction) {
                $pdo->commit();
            }

            return [
                'status'                   => 'success',
                'archived'                 => true,
                'is_unpaid'                => false,
                'tenant_id'                => $tenantId,
                'tenant_name'              => $tenant['name'],
                'unit_id'                  => $unitId,
                'unit_number'              => $unitNumber,
                'unit_available'           => true,
                'rental_status'            => 'moved_out',
                'move_out_date'            => $resolvedMoveOutDate,
                'move_out_date_formatted'  => date('M d, Y', strtotime($resolvedMoveOutDate)),
                'deleted_at_formatted'     => date('M d, Y h:i A'),
                'settlement'               => $settlement,
                'message'                  => "Tenant '{$tenant['name']}' has officially moved out and all bills are fully settled. Unit {$unitNumber} is now Available, and the account has been transferred to Archived Tenants."
            ];
        } catch (Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[TenantService] markMovedOut failed: ' . $e->getMessage());
            return [
                'status'  => 'error',
                'code'    => 'transaction_error',
                'message' => 'Failed to process move-out and archiving. Please try again.'
            ];
        }
    }

    /**
     * Archive a fully settled tenant.
     * Safely preserves complete personal info, billing ledger, receipts, and maintenance tickets in MySQL.
     *
     * @param PDO $pdo
     * @param int $tenantId
     * @param array|null $target
     * @param string|null $moveOutDate
     * @return bool
     */
    public static function archiveSettledTenant(PDO $pdo, int $tenantId, ?array $target = null, ?string $moveOutDate = null): bool
    {
        $startedTransaction = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTransaction = true;
        }

        try {
            if (!$target) {
                $check = $pdo->prepare("SELECT * FROM users WHERE id = :id AND role = 'tenant' LIMIT 1 FOR UPDATE");
                $check->execute([':id' => $tenantId]);
                $target = $check->fetch(PDO::FETCH_ASSOC);
                if (!$target) {
                    if ($startedTransaction) $pdo->rollBack();
                    return false;
                }
            }

            $isArchived = filter_var($target['is_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $isActive = filter_var($target['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN);
            if ($isArchived || !$isActive || !empty($target['deleted_at'])) {
                if ($startedTransaction) $pdo->rollBack();
                return false;
            }

            $unitId = (int)($target['unit_id'] ?? 0);
            $explicitDate = self::normalizeDate($moveOutDate);

            // 1. Capture previous rental details for permanent historical audit
            $archivedUnitNum = $target['archived_unit_number'] ?? null;
            $archivedRent = (float)($target['archived_monthly_rent'] ?? 3000.00);
            if ($unitId > 0) {
                $uStmt = $pdo->prepare("SELECT unit_number, monthly_rent FROM units WHERE id = :uid LIMIT 1");
                $uStmt->execute([':uid' => $unitId]);
                $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($uRow) {
                    $archivedUnitNum = $uRow['unit_number'];
                    $archivedRent = (float)$uRow['monthly_rent'];
                }
            }

            // 2. Capture assigned additional rental spaces for permanent historical audit
            $spacesStmt = $pdo->prepare("
                SELECT space_number, space_name, monthly_fee 
                FROM additional_spaces 
                WHERE assigned_tenant_id = :tid 
                ORDER BY space_number ASC
            ");
            $spacesStmt->execute([':tid' => $tenantId]);
            $spacesRows = $spacesStmt->fetchAll(PDO::FETCH_ASSOC);
            $spacesParts = [];
            foreach ($spacesRows as $sr) {
                $spacesParts[] = "{$sr['space_name']} (₱" . number_format((float)$sr['monthly_fee'], 2) . "/mo)";
            }
            $archivedSpacesText = !empty($spacesParts) ? implode(', ', $spacesParts) : ($target['archived_spaces_text'] ?? null);

            // 3. Release any assigned additional rental spaces
            $pdo->prepare("
                UPDATE additional_spaces 
                SET status = 'available', 
                    assigned_tenant_id = NULL, 
                    assigned_unit_id = NULL, 
                    rented_at = NULL 
                WHERE assigned_tenant_id = :id
            ")->execute([':id' => $tenantId]);

            // 4. Archive Tenant Account (Soft-deletion with permanent record preservation, guarding against double execution)
            $upd = $pdo->prepare("
                UPDATE users 
                SET is_active = FALSE,
                    is_archived = TRUE,
                    rental_status = 'moved_out',
                    deleted_at = COALESCE(deleted_at, NOW()),
                    move_out_date = COALESCE(:move_out_date, move_out_date, CURRENT_DATE),
                    archived_unit_number = :a_unit_num,
                    archived_monthly_rent = :a_rent,
                    archived_spaces_text = :a_spaces,
                    unit_id = NULL,
                    updated_at = NOW()
                WHERE id = :id
                  AND is_active = TRUE
                  AND (is_archived = FALSE OR is_archived IS NULL)
            ");
            $upd->execute([
                ':move_out_date' => $explicitDate,
                ':a_unit_num'    => $archivedUnitNum,
                ':a_rent'        => $archivedRent,
                ':a_spaces'      => $archivedSpacesText,
                ':id'            => $tenantId
            ]);

            if ($upd->rowCount() === 0) {
                if ($startedTransaction) $pdo->rollBack();
                return false;
            }

            // 5. Release physical unit in units table so it is available
            if ($unitId > 0) {
                $pdo->prepare("UPDATE units SET status = 'available', occupant_id = NULL WHERE id = :uid")->execute([':uid' => $unitId]);
            }

            // 6. Release apartment_settings active_tenant_id if set
            $pdo->prepare("UPDATE apartment_settings SET active_tenant_id = NULL WHERE active_tenant_id = :id")->execute([':id' => $tenantId]);

            if ($startedTransaction) {
                $pdo->commit();
            }

            return true;
        } catch (Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[TenantService] Failed to archive tenant: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check all active tenants marked 'moved_out' and automatically archive any whose bills are fully settled.
     * Called upon payment verification, ledger updates, or dashboard sync.
     *
     * @param PDO $pdo
     * @return int Number of tenants automatically archived
     */
    public static function syncMovedOutSettlements(PDO $pdo): int
    {
        $stmt = $pdo->query("
            SELECT * FROM users 
            WHERE role = 'tenant' 
              AND is_active = TRUE 
              AND (is_archived = FALSE OR is_archived IS NULL)
              AND rental_status = 'moved_out'
        ");
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $archivedCount = 0;

        foreach ($candidates as $cand) {
            $settlement = self::checkTenantSettlement($pdo, (int)$cand['id']);
            if ($settlement['is_settled']) {
                if (self::archiveSettledTenant($pdo, (int)$cand['id'], $cand)) {
                    $archivedCount++;
                }
            }
        }

        return $archivedCount;
    }

    /**
     * Current DateTimeImmutable in Asia/Manila timezone.
     *
     * @return DateTimeImmutable
     */
    public static function getManilaNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    }

    /**
     * Resolve a tenant's monthly billing day (1..31) from move_in_date, existing Rent due dates, or current Manila date.
     *
     * @param string|null $moveInDate
     * @param array|null $payments
     * @param DateTimeImmutable|null $referenceNow
     * @return int
     */
    public static function resolveBillingDay(?string $moveInDate, ?array $payments = null, ?DateTimeImmutable $referenceNow = null): int
    {
        $tz = new DateTimeZone('Asia/Manila');
        $trimmedMoveIn = trim((string)($moveInDate ?? ''));
        if ($trimmedMoveIn !== '') {
            $ts = strtotime($trimmedMoveIn);
            if ($ts !== false) {
                return (int)date('j', $ts);
            }
        }

        if (is_array($payments)) {
            foreach ($payments as $p) {
                $pType = strtolower((string)($p['payment_type'] ?? 'rent'));
                if ($pType === 'rent' && !empty($p['due_date'])) {
                    $ts = strtotime((string)$p['due_date']);
                    if ($ts !== false) {
                        return (int)date('j', $ts);
                    }
                }
            }
        }

        $now = $referenceNow ?: new DateTimeImmutable('now', $tz);
        return (int)$now->format('j');
    }

    /**
     * Compute a valid calendar due date (YYYY-MM-DD) for a billing cycle month and billing day,
     * clamping the day to the month's length (e.g. day 31 in Feb -> Feb 28/29).
     *
     * @param string $billingCycle
     * @param int $billingDay
     * @return string
     */
    public static function computeDueDateForCycle(string $billingCycle, int $billingDay): string
    {
        $tz = new DateTimeZone('Asia/Manila');
        $ts = strtotime($billingCycle);
        $base = $ts !== false
            ? (new DateTimeImmutable('@' . $ts))->setTimezone($tz)
            : self::getManilaNow();

        $firstOfMonth = $base->modify('first day of this month');
        $daysInMonth = (int)$firstOfMonth->format('t');
        $clampedDay = max(1, min($billingDay, $daysInMonth));
        return $firstOfMonth->setDate(
            (int)$firstOfMonth->format('Y'),
            (int)$firstOfMonth->format('n'),
            $clampedDay
        )->format('Y-m-d');
    }

    /**
     * Compute the tenant's real-time billing cycle and Next Due Date in Asia/Manila.
     * Uses unpaid obligations first, and once paid & verified automatically advances
     * to the following month's billing cycle using the tenant's move-in/billing day.
     *
     * @param array $tenantUser
     * @param array $allPayments
     * @param DateTimeImmutable|null $referenceNow
     * @return array{
     *   next_due_date: string,
     *   next_billing_cycle: string,
     *   next_due_display: string,
     *   short_due_display: string,
     *   billing_day: int,
     *   is_paid_and_advanced: bool
     * }
     */
    public static function resolveTenantBillingState(
        array $tenantUser,
        array $allPayments,
        ?DateTimeImmutable $referenceNow = null
    ): array {
        $tz = new DateTimeZone('Asia/Manila');
        $now = $referenceNow ?: self::getManilaNow();
        $todayStr = $now->format('Y-m-d');
        $billingDay = self::resolveBillingDay($tenantUser['move_in_date'] ?? null, $allPayments, $now);

        $earliestDueDate = null;
        $earliestCycle = null;
        $latestSettledRentCycle = null;
        $latestBilledRentCycle = null;
        $latestRentAmountDue = 0.0;
        $totalBilledDue = 0.0;
        $totalVerifiedPaid = 0.0;

        foreach ($allPayments as $p) {
            $pType = strtolower(trim((string)($p['payment_type'] ?? 'rent')));
            $pStatus = strtolower(trim((string)($p['status'] ?? '')));
            $isApprovedStatus = in_array($pStatus, ['approved', 'verified', 'paid'], true);
            $amtDue = (float)($p['amount_due'] ?? 0.0);
            $amtPaid = (float)($p['amount_paid'] ?? 0.0);
            $effectivePaid = ($isApprovedStatus && $amtPaid <= 0.01) ? $amtDue : $amtPaid;
            $remaining = ($pType === 'advance payment') ? 0.0 : max(0.0, $amtDue - $effectivePaid);

            if ($pType === 'rent' && $amtDue > 0.01 && ($latestRentAmountDue <= 0.01)) {
                $latestRentAmountDue = $amtDue;
            }

            if ($pStatus !== 'pending_setup') {
                if ($pType !== 'advance payment') {
                    $totalBilledDue += $amtDue;
                    if ($pType === 'rent') {
                        $rawCyc = !empty($p['billing_cycle']) ? (string)$p['billing_cycle'] : (!empty($p['due_date']) ? (string)$p['due_date'] : '');
                        if ($rawCyc !== '') {
                            $cNorm = date('Y-m-01', strtotime($rawCyc));
                            if ($latestBilledRentCycle === null || $cNorm > $latestBilledRentCycle) {
                                $latestBilledRentCycle = $cNorm;
                            }
                        }
                    }
                }
                if ($isApprovedStatus) {
                    $totalVerifiedPaid += ($amtPaid > 0 ? $amtPaid : $amtDue);
                }
            }

            if ($pType === 'rent' && $isApprovedStatus && $remaining <= 0.01) {
                if (!empty($p['billing_cycle'])) {
                    $normCycle = date('Y-m-01', strtotime((string)$p['billing_cycle']));
                    if ($latestSettledRentCycle === null || $normCycle > $latestSettledRentCycle) {
                        $latestSettledRentCycle = $normCycle;
                    }
                } elseif (!empty($p['due_date'])) {
                    $normCycle = date('Y-m-01', strtotime((string)$p['due_date']));
                    if ($latestSettledRentCycle === null || $normCycle > $latestSettledRentCycle) {
                        $latestSettledRentCycle = $normCycle;
                    }
                }
            }

            if ($pType !== 'advance payment' && (in_array($pStatus, ['unpaid', 'overdue', 'rejected', 'pending_setup', 'pending'], true) || $remaining > 0.01)) {
                if (!empty($p['due_date'])) {
                    $dNorm = date('Y-m-d', strtotime((string)$p['due_date']));
                    if ($earliestDueDate === null || $dNorm < $earliestDueDate) {
                        $earliestDueDate = $dNorm;
                        $earliestCycle = !empty($p['billing_cycle'])
                            ? date('Y-m-01', strtotime((string)$p['billing_cycle']))
                            : date('Y-m-01', strtotime($dNorm));
                    }
                }
            }
        }

        $monthlyRate = (float)($tenantUser['total_monthly_rent'] ?? 0.0);
        if ($monthlyRate <= 0.01) {
            $monthlyRate = (float)($tenantUser['monthly_rent'] ?? 0.0) + (float)($tenantUser['additional_fee'] ?? 0.0);
        }
        if ($monthlyRate <= 0.01 && $latestRentAmountDue > 0.01) {
            $monthlyRate = $latestRentAmountDue;
        }
        if ($monthlyRate <= 0.01) {
            $monthlyRate = 3000.00;
        }
        $monthlyRate = round($monthlyRate, 2);

        $netBalance = round($totalBilledDue - $totalVerifiedPaid, 2);
        $advanceCredit = ($netBalance < -0.01) ? round(abs($netBalance), 2) : 0.0;
        $isCreditBalance = ($advanceCredit > 0.01);
        $monthsCoveredByCredit = ($isCreditBalance && $monthlyRate > 0.01)
            ? (int)floor(($advanceCredit + 0.005) / $monthlyRate)
            : 0;

        $isPaidAndAdvanced = false;
        $nextDueDate = null;
        $nextBillingCycle = null;

        // Only hold Next Due at an unpaid bill date if the tenant still genuinely owes money (netBalance > 0.01)
        if ($earliestDueDate !== null && $netBalance > 0.01) {
            $nextDueDate = $earliestDueDate;
            $nextBillingCycle = $earliestCycle ?: date('Y-m-01', strtotime($earliestDueDate));
            $monthsCoveredByCredit = 0;
        } else {
            // If all current obligations are settled or covered by advance credit:
            $anchorCycle = $latestSettledRentCycle;
            if ($anchorCycle === null || ($latestBilledRentCycle !== null && $latestBilledRentCycle > $anchorCycle && $netBalance <= 0.01)) {
                $anchorCycle = $latestBilledRentCycle;
            }

            if ($anchorCycle !== null) {
                // Current settled/covered cycle is paid: advance 1 month past the paid cycle
                $isPaidAndAdvanced = true;
                $cursor = DateTimeImmutable::createFromFormat('!Y-m-d', $anchorCycle, $tz) ?: $now->modify('first day of this month');
                $cursor = $cursor->modify('first day of next month');
                $candidateDue = self::computeDueDateForCycle($cursor->format('Y-m-d'), $billingDay);

                // Ensure base upcoming due cycle isn't stuck in an already-elapsed month before adding advance credit
                $guard = 0;
                while ($candidateDue < $todayStr && $guard < 36) {
                    $cursor = $cursor->modify('first day of next month');
                    $candidateDue = self::computeDueDateForCycle($cursor->format('Y-m-d'), $billingDay);
                    $guard++;
                }

                // Shift forward dynamically for every full month covered by verified advance credit
                if ($monthsCoveredByCredit > 0) {
                    $cursor = $cursor->modify('+' . $monthsCoveredByCredit . ' months');
                    $candidateDue = self::computeDueDateForCycle($cursor->format('Y-m-d'), $billingDay);
                }

                $nextBillingCycle = $cursor->format('Y-m-01');
                $nextDueDate = $candidateDue;
            } else {
                // Brand-new tenant with no Rent ledger bills yet: derive dynamically from move_in_date or today
                $moveInStr = trim((string)($tenantUser['move_in_date'] ?? ''));
                $anchor = ($moveInStr !== '' && strtotime($moveInStr) !== false)
                    ? (new DateTimeImmutable('@' . strtotime($moveInStr)))->setTimezone($tz)
                    : $now;
                $cursor = $anchor->modify('first day of this month');
                $candidateDue = self::computeDueDateForCycle($cursor->format('Y-m-d'), $billingDay);
                if ($candidateDue < $todayStr && $moveInStr === '') {
                    $cursor = $cursor->modify('first day of next month');
                    $candidateDue = self::computeDueDateForCycle($cursor->format('Y-m-d'), $billingDay);
                }
                if ($monthsCoveredByCredit > 0) {
                    $isPaidAndAdvanced = true;
                    $cursor = $cursor->modify('+' . $monthsCoveredByCredit . ' months');
                    $candidateDue = self::computeDueDateForCycle($cursor->format('Y-m-d'), $billingDay);
                }
                $nextBillingCycle = $cursor->format('Y-m-01');
                $nextDueDate = $candidateDue;
            }
        }

        $dueTs = strtotime($nextDueDate);
        $coveredUntilDisplay = null;
        if ($isPaidAndAdvanced && $nextBillingCycle !== null) {
            $covCursor = DateTimeImmutable::createFromFormat('!Y-m-d', $nextBillingCycle, $tz);
            if ($covCursor) {
                $coveredUntilDisplay = $covCursor->modify('-1 month')->format('M Y');
            }
        }

        return [
            'next_due_date'           => $nextDueDate,
            'next_billing_cycle'      => $nextBillingCycle,
            'next_due_display'        => date('M d, Y', $dueTs),
            'short_due_display'       => date('F j', $dueTs),
            'billing_day'             => $billingDay,
            'is_paid_and_advanced'    => $isPaidAndAdvanced,
            'monthly_rate'            => $monthlyRate,
            'net_balance'             => $netBalance,
            'advance_credit'          => $advanceCredit,
            'advance_credit_formatted'=> $isCreditBalance ? ('+₱' . number_format($advanceCredit, 2)) : '₱0.00',
            'is_credit_balance'       => $isCreditBalance,
            'months_covered_by_credit'=> $monthsCoveredByCredit,
            'covered_until_display'   => $coveredUntilDisplay,
        ];
    }

    /**
     * Compute calendar days late (Asia/Manila) comparing $referenceDate (defaults to today) against $dueDate.
     * Positive => days late, 0 => due today / on time, negative => days remaining before due date.
     */
    public static function computeDaysLate(?string $dueDate, ?string $referenceDate = null): ?int
    {
        $rawDue = trim((string)($dueDate ?? ''));
        if ($rawDue === '') {
            return null;
        }

        $tz = new DateTimeZone('Asia/Manila');
        $dueParsed = strtotime($rawDue);
        if ($dueParsed === false) {
            return null;
        }
        $dueDay = DateTimeImmutable::createFromFormat('!Y-m-d', date('Y-m-d', $dueParsed), $tz);
        if (!$dueDay) {
            return null;
        }

        $rawRef = trim((string)($referenceDate ?? ''));
        if ($rawRef !== '') {
            $refParsed = strtotime($rawRef);
            if ($refParsed === false) {
                return null;
            }
            $refDay = DateTimeImmutable::createFromFormat('!Y-m-d', date('Y-m-d', $refParsed), $tz);
        } else {
            $now = self::getManilaNow();
            $refDay = DateTimeImmutable::createFromFormat('!Y-m-d', $now->format('Y-m-d'), $tz);
        }

        if (!$refDay) {
            return null;
        }

        return (int) floor(($refDay->getTimestamp() - $dueDay->getTimestamp()) / 86400);
    }

    /**
     * Build a single unified billing summary for an active tenant strictly scoped to their tenant_id,
     * keeping Tenant Directory Unit Cards, list_active, get_tenant_billing, and Tenant Portal Payment Summary aligned.
     */
    public static function buildDirectoryBillingSummary(PDO $pdo, array $tenantUser, ?DateTimeImmutable $referenceNow = null): array
    {
        $tid = (int)($tenantUser['id'] ?? 0);
        $tz = new DateTimeZone('Asia/Manila');
        $now = $referenceNow ?: self::getManilaNow();
        $todayStr = $now->format('Y-m-d');

        $extraSpacesStmt = $pdo->prepare("SELECT COALESCE(SUM(monthly_fee), 0) FROM additional_spaces WHERE assigned_tenant_id = :tid AND status = 'occupied'");
        $extraSpacesStmt->execute([':tid' => $tid]);
        $extraSpacesFee = round((float)($extraSpacesStmt->fetchColumn() ?: 0.0), 2);

        $payStmt = $pdo->prepare("
            SELECT id, payment_type, billing_cycle, due_date, amount_due, amount_paid, payment_date, created_at, status, receipt_filename
            FROM payments
            WHERE tenant_id = :tid
            ORDER BY billing_cycle DESC NULLS LAST, id DESC
        ");
        $payStmt->execute([':tid' => $tid]);
        $allPayments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        $settlement = self::checkTenantSettlement($pdo, $tid);

        $baseRent = (float)($tenantUser['monthly_rent'] ?? 0.0);
        $billingInput = [
            'id'                 => $tid,
            'move_in_date'       => !empty($tenantUser['move_in_date']) ? $tenantUser['move_in_date'] : (!empty($tenantUser['created_at']) ? date('Y-m-d', strtotime((string)$tenantUser['created_at'])) : null),
            'monthly_rent'       => $baseRent,
            'additional_fee'     => $extraSpacesFee,
            'total_monthly_rent' => $baseRent + $extraSpacesFee,
        ];
        $billingState = self::resolveTenantBillingState($billingInput, $allPayments, $now);

        $actualOwed = round((float)($settlement['actual_owed'] ?? 0.0), 2);
        $totalPaid = round((float)($settlement['total_amount_paid'] ?? 0.0), 2);
        $totalDue = round((float)($settlement['total_amount_due'] ?? 0.0), 2);
        $advanceCredit = round((float)($billingState['advance_credit'] ?? 0.0), 2);
        $isCreditBalance = !empty($billingState['is_credit_balance']) && $advanceCredit > 0.01;
        $monthsCovered = ($actualOwed <= 0.01) ? (int)($billingState['months_covered_by_credit'] ?? 0) : 0;
        $coveredUntilDisplay = trim((string)($billingState['covered_until_display'] ?? ''));

        // Settled for directory standing whenever actualOwed <= 0.01 (even if optional future advance uploads are pending)
        $isPaidUp = ($actualOwed <= 0.01);
        $pendingCount = (int)($settlement['pending_count'] ?? 0);
        $unpaidCount = (int)($settlement['unpaid_count'] ?? 0);
        $overdueDays = $isPaidUp ? 0 : (int)($settlement['overdue_days'] ?? 0);

        if ($isPaidUp) {
            $paymentStatus = 'PAID';
        } elseif ($pendingCount > 0 && $unpaidCount === 0) {
            $paymentStatus = 'PENDING';
        } elseif ($overdueDays > 0) {
            $paymentStatus = 'OVERDUE';
        } else {
            $paymentStatus = 'UNPAID';
        }

        $earliestUnpaidDue = !empty($settlement['earliest_unpaid_due_date']) ? (string)$settlement['earliest_unpaid_due_date'] : '';
        if (!$isPaidUp && $overdueDays > 0) {
            $standingLabel = 'Overdue (' . $overdueDays . ' ' . ($overdueDays === 1 ? 'day' : 'days') . ' late)';
            $standingTone = 'danger';
        } elseif (!$isPaidUp) {
            if ($earliestUnpaidDue !== '' && $earliestUnpaidDue === $todayStr) {
                $standingLabel = 'Unpaid (Due Today)';
            } elseif ($pendingCount > 0 && $unpaidCount === 0) {
                $standingLabel = 'Pending Review';
            } else {
                $standingLabel = 'Unpaid Balance';
            }
            $standingTone = 'warning';
        } elseif ($monthsCovered > 0) {
            $standingLabel = $coveredUntilDisplay !== '' ? ('Paid until ' . $coveredUntilDisplay) : 'Paid in Advance';
            $standingTone = 'success';
        } else {
            $standingLabel = 'Up to Date';
            $standingTone = 'success';
        }

        $latestDeposit = null;
        $latestRent = null;
        $latestReceipt = null;
        $lastPaidRaw = null;
        $lastPaidTs = 0;

        foreach ($allPayments as $p) {
            $pTypeLower = strtolower(trim((string)($p['payment_type'] ?? 'rent')));
            $pStatus = strtolower(trim((string)($p['status'] ?? '')));

            if ($pTypeLower === 'advance deposit' && $latestDeposit === null) {
                $latestDeposit = $p;
            } elseif ($pTypeLower === 'rent' && $latestRent === null) {
                $latestRent = $p;
            }
            if ($latestReceipt === null && !empty($p['receipt_filename']) && trim((string)$p['receipt_filename']) !== '') {
                $latestReceipt = trim((string)$p['receipt_filename']);
            }
            if (in_array($pStatus, ['approved', 'verified', 'paid'], true)) {
                $rawDate = !empty($p['payment_date']) ? (string)$p['payment_date'] : (!empty($p['created_at']) ? (string)$p['created_at'] : '');
                if ($rawDate !== '' && ($ts = strtotime($rawDate)) !== false && $ts >= $lastPaidTs) {
                    $lastPaidTs = $ts;
                    $lastPaidRaw = date('Y-m-d', $ts);
                }
            }
        }

        $depositAmount = $billingState['monthly_rate'];
        $depositStatus = 'unpaid';
        $depositStatusLabel = 'UNPAID';
        if ($latestDeposit !== null) {
            $depDue = (float)($latestDeposit['amount_due'] ?? 0.0);
            $depPaid = (float)($latestDeposit['amount_paid'] ?? 0.0);
            if ($depDue > 0.01) {
                $depositAmount = $depDue;
            } elseif ($depPaid > 0.01) {
                $depositAmount = $depPaid;
            }
            $depSt = strtolower(trim((string)($latestDeposit['status'] ?? 'unpaid')));
            if (in_array($depSt, ['approved', 'verified', 'paid'], true) || ($depositAmount > 0.01 && $depPaid >= $depositAmount)) {
                $depositStatus = 'paid';
                $depositStatusLabel = 'PAID';
            } elseif ($depSt === 'pending') {
                $depositStatus = 'pending';
                $depositStatusLabel = 'PENDING';
            }
        }

        if ($isCreditBalance) {
            $currentBalanceFormatted = '+₱' . number_format($advanceCredit, 2);
            $currentBalanceValue = -$advanceCredit;
        } elseif ($actualOwed > 0.01) {
            $currentBalanceFormatted = '₱' . number_format($actualOwed, 2);
            $currentBalanceValue = $actualOwed;
        } else {
            $currentBalanceFormatted = '₱0.00';
            $currentBalanceValue = 0.0;
        }

        return [
            'settlement'                 => $settlement,
            'billing_state'              => $billingState,
            'additional_fee'             => $extraSpacesFee,
            'monthly_rate'               => $billingState['monthly_rate'],
            'monthly_rate_formatted'     => '₱' . number_format((float)$billingState['monthly_rate'], 2),
            'total_amount_due'           => $totalDue,
            'total_paid'                 => $totalPaid,
            'total_paid_formatted'       => '₱' . number_format($totalPaid, 2),
            'actual_owed'                => $actualOwed,
            'net_balance'                => $settlement['net_balance'],
            'current_balance'            => $currentBalanceValue,
            'current_balance_formatted'  => $currentBalanceFormatted,
            'advance_credit'             => $advanceCredit,
            'advance_credit_formatted'   => $billingState['advance_credit_formatted'],
            'is_credit_balance'          => $isCreditBalance,
            'months_covered_by_credit'   => $monthsCovered,
            'covered_until_display'      => $coveredUntilDisplay !== '' ? $coveredUntilDisplay : null,
            'is_paid_and_advanced'       => (bool)$billingState['is_paid_and_advanced'],
            'is_paid_up'                 => $isPaidUp,
            'overdue_days'               => $overdueDays,
            'payment_status'             => $paymentStatus,
            'standing_label'             => $standingLabel,
            'standing_tone'              => $standingTone,
            'next_due_date'              => $billingState['next_due_date'],
            'next_due_date_formatted'    => $billingState['next_due_display'],
            'deposit_amount'             => round($depositAmount, 2),
            'deposit_status'             => $depositStatus,
            'deposit_status_label'       => $depositStatusLabel,
            'last_paid_date'             => $lastPaidRaw,
            'last_paid_date_formatted'   => $lastPaidRaw ? date('M d, Y', strtotime($lastPaidRaw)) : '--/--/--',
            'latest_rent'                => $latestRent,
            'latest_deposit'             => $latestDeposit,
            'latest_receipt_filename'    => $latestReceipt,
        ];
    }

    /**
     * Resolve a stored uploaded media reference (URL, data URI, api/media.php endpoint, local file, or DB fallback).
     */
    public static function resolveMediaAssetUrl(?string $rawPath, string $defaultBucket = 'avatars', array $localPrefixes = ['uploads/avatars/', 'uploads/']): string
    {
        $raw = trim((string)($rawPath ?? ''));
        if ($raw === '') {
            return '';
        }
        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://') || str_starts_with($raw, 'data:image/') || str_starts_with($raw, 'api/media.php')) {
            return $raw;
        }

        $rootDir = dirname(__DIR__);
        $clean = ltrim(str_replace('\\', '/', $raw), '/');
        $clean = preg_replace('/^\.\//', '', $clean);
        $clean = preg_replace('/^RentConnect\//i', '', $clean);
        if (str_starts_with($clean, 'api/media.php')) {
            return $clean;
        }

        $pathOnly = (string)preg_replace('/[?#].*$/', '', $clean);
        $suffix = substr($clean, strlen($pathOnly));

        if ($pathOnly !== '' && is_file($rootDir . '/' . $pathOnly)) {
            return $clean;
        }
        $baseName = basename($pathOnly);
        foreach ($localPrefixes as $prefix) {
            $normPrefix = trim($prefix, '/') . '/';
            if ($pathOnly !== '' && is_file($rootDir . '/' . $normPrefix . $pathOnly)) {
                return $normPrefix . $clean;
            }
            if ($baseName !== '' && $baseName !== '.' && is_file($rootDir . '/' . $normPrefix . $baseName)) {
                return $normPrefix . $baseName . $suffix;
            }
        }

        if ($baseName !== '' && $baseName !== '.' && $baseName !== '..') {
            return 'api/media.php?path=' . rawurlencode($defaultBucket . '/' . $baseName);
        }
        return '';
    }

    public static function resolveAvatarUrl(?string $rawPic): string
    {
        return self::resolveMediaAssetUrl($rawPic, 'avatars', ['uploads/avatars/', 'uploads/']);
    }

    public static function resolveIdDocumentUrl(?string $rawId): string
    {
        return self::resolveMediaAssetUrl($rawId, 'id_verifications', ['uploads/id_verifications/', 'uploads/id_photos/', 'uploads/ids/', 'uploads/']);
    }

    /**
     * Synchronize settled moved-out tenants into Archive, then return moved-out tenants
     * who still owe an unpaid balance or have submitted payments awaiting owner verification.
     */
    public static function getMovedOutUnsettledTenants(PDO $pdo): array
    {
        self::syncMovedOutSettlements($pdo);

        $stmt = $pdo->query("
            SELECT u.id, u.id AS tenant_id, u.name, u.username, u.email, u.phone, u.birthday,
                   u.archived_unit_number, u.archived_monthly_rent, u.archived_spaces_text,
                   u.rental_status, u.move_in_date, u.move_out_date, u.deleted_at, u.created_at, u.updated_at, u.profile_picture,
                   un.unit_number AS current_unit_number
            FROM users u
            LEFT JOIN units un ON u.unit_id = un.id
            WHERE u.role = 'tenant'
              AND u.is_active = TRUE
              AND (u.is_archived = FALSE OR u.is_archived IS NULL)
              AND u.rental_status = 'moved_out'
            ORDER BY COALESCE(u.move_out_date, u.updated_at::date) DESC, u.id DESC
        ");
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $todayStr = self::getManilaNow()->format('Y-m-d');
        $result = [];

        foreach ($rows as $row) {
            $tid = (int)$row['id'];
            $settlement = self::checkTenantSettlement($pdo, $tid);
            if (!empty($settlement['is_settled'])) {
                continue;
            }

            $pendingCount = (int)($settlement['pending_count'] ?? 0);
            $actualOwed = round((float)($settlement['actual_owed'] ?? 0.0), 2);
            $items = is_array($settlement['unsettled_items'] ?? null) ? $settlement['unsettled_items'] : [];

            $earliestDue = !empty($settlement['earliest_overdue_due_date'])
                ? (string)$settlement['earliest_overdue_due_date']
                : (!empty($settlement['earliest_unpaid_due_date']) ? (string)$settlement['earliest_unpaid_due_date'] : '');

            if ($earliestDue === '') {
                foreach ($items as $it) {
                    if (!empty($it['due_date'])) {
                        $cand = date('Y-m-d', strtotime((string)$it['due_date']));
                        if ($earliestDue === '' || $cand < $earliestDue) {
                            $earliestDue = $cand;
                        }
                    }
                }
            }

            $daysOverdue = 0;
            if ($earliestDue !== '') {
                $computed = self::computeDaysLate($earliestDue, $todayStr);
                if ($computed !== null && $computed > 0) {
                    $daysOverdue = $computed;
                }
            }

            $isWaitingApproval = ($pendingCount > 0);
            $statusType = $isWaitingApproval ? 'waiting_approval' : 'unpaid';
            if ($isWaitingApproval) {
                $statusLabel = 'Waiting for Approval';
            } elseif ($actualOwed > 0.01) {
                $statusLabel = 'Not Paid Yet (₱' . number_format($actualOwed, 2) . ')';
            } else {
                $statusLabel = 'Not Paid Yet';
            }

            $unitLabel = !empty($row['archived_unit_number'])
                ? (string)$row['archived_unit_number']
                : (!empty($row['current_unit_number']) ? (string)$row['current_unit_number'] : 'Unit N/A');
            if ($unitLabel !== 'Unit N/A' && !preg_match('/^unit\b/i', trim($unitLabel))) {
                $unitLabel = 'Unit ' . trim($unitLabel);
            }

            $dueDateFmt = $earliestDue !== '' ? date('M d, Y', strtotime($earliestDue)) : '—';
            if ($earliestDue !== '') {
                $dueOverdueText = $daysOverdue > 0
                    ? ("Due {$dueDateFmt} • {$daysOverdue} " . ($daysOverdue === 1 ? 'day' : 'days') . ' overdue')
                    : ("Due {$dueDateFmt} • 0 days");
            } else {
                $dueOverdueText = '0 days';
            }

            $row['archived_unit_number'] = $unitLabel;
            $row['formatted_move_in'] = !empty($row['move_in_date']) ? date('M j, Y', strtotime((string)$row['move_in_date'])) : 'Not set';
            $row['formatted_move_out'] = !empty($row['move_out_date'])
                ? date('M j, Y', strtotime((string)$row['move_out_date']))
                : (!empty($row['deleted_at']) ? date('M j, Y', strtotime((string)$row['deleted_at'])) : 'Not set');
            $row['avatar_url'] = self::resolveAvatarUrl($row['profile_picture'] ?? null);
            $row['initial'] = strtoupper(mb_substr(trim((string)($row['name'] ?? 'T')), 0, 1, 'UTF-8')) ?: 'T';
            $row['actual_owed'] = $actualOwed;
            $row['actual_owed_formatted'] = '₱' . number_format($actualOwed, 2);
            $row['pending_count'] = $pendingCount;
            $row['unpaid_count'] = (int)($settlement['unpaid_count'] ?? 0);
            $row['due_date'] = $earliestDue !== '' ? $earliestDue : null;
            $row['due_date_formatted'] = $dueDateFmt;
            $row['days_overdue'] = $daysOverdue;
            $row['due_overdue_display'] = $dueOverdueText;
            $row['unsettled_status_type'] = $statusType;
            $row['unsettled_status_label'] = $statusLabel;
            $row['is_settled'] = false;

            $result[] = $row;
        }

        return $result;
    }
}
