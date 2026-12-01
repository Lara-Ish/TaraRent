<?php
/**
 * RentConnect - Centralized Notification Service
 * Manages event-driven and dynamic notifications for Landlord (Owner) and Tenant roles.
 * Bridges in-app notifications with PHPMailer email notifications seamlessly.
 */

declare(strict_types=1);

require_once __DIR__ . '/email_service.php';

class NotificationService
{
    /**
     * Create a notification record for a specific user and optionally trigger email dispatch
     */
    public static function create(
        PDO $pdo,
        int $userId,
        string $role,
        string $type,
        string $title,
        string $message,
        ?string $link = null,
        ?int $referenceId = null,
        ?string $referenceType = null,
        bool $sendEmail = true
    ): int {
        // Prevent duplicate notifications for the same reference event if still recent
        if ($referenceId !== null && $referenceType !== null) {
            $dupStmt = $pdo->prepare("
                SELECT id FROM notifications 
                WHERE user_id = :uid 
                  AND reference_id = :ref_id 
                  AND reference_type = :ref_type 
                  AND title = :title 
                LIMIT 1
            ");
            $dupStmt->execute([
                ':uid' => $userId,
                ':ref_id' => $referenceId,
                ':ref_type' => $referenceType,
                ':title' => $title
            ]);
            $existing = $dupStmt->fetchColumn();
            if ($existing) {
                return (int)$existing;
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO notifications 
                (user_id, role, type, title, message, link, reference_id, reference_type, is_read, created_at)
            VALUES 
                (:user_id, :role, :type, :title, :message, :link, :reference_id, :reference_type, FALSE, NOW())
        ");
        $stmt->execute([
            ':user_id' => $userId,
            ':role' => $role,
            ':type' => $type,
            ':title' => $title,
            ':message' => $message,
            ':link' => $link,
            ':reference_id' => $referenceId,
            ':reference_type' => $referenceType
        ]);

        $notificationId = (int)$pdo->lastInsertId();

        // Dispatch corresponding email via EmailService
        // Important: Email failure MUST NOT interrupt in-app notifications or calling operations
        if ($sendEmail) {
            try {
                self::dispatchEmail(
                    $pdo,
                    $userId,
                    $role,
                    $type,
                    $title,
                    $message,
                    $referenceId,
                    $referenceType
                );
            } catch (Throwable $e) {
                error_log("[TaraRent Notification] Email dispatch failed: " . $e->getMessage());
            }
        }

        return $notificationId;
    }

    /**
     * Dispatch corresponding email notification via EmailService
     */
    public static function dispatchEmail(
        PDO $pdo,
        int $userId,
        string $role,
        string $type,
        string $title,
        string $message,
        ?int $referenceId,
        ?string $referenceType
    ): void {
        // Fetch recipient account details dynamically from database
        $uStmt = $pdo->prepare("
            SELECT u.id, u.name, u.email, u.role, u.unit_id, un.unit_number
            FROM users u
            LEFT JOIN units un ON u.unit_id = un.id
            WHERE u.id = :uid AND u.is_active = TRUE
            LIMIT 1
        ");
        $uStmt->execute([':uid' => $userId]);
        $recipient = $uStmt->fetch(PDO::FETCH_ASSOC);

        if (!$recipient || empty($recipient['email'])) {
            if ($role === 'landlord') {
                $recipientEmail = 'rentconnect2026@gmail.com';
                $recipientName  = $recipient['name'] ?? 'Leah Dimaculangan';
                $userUnit       = 'Office';
            } else {
                return;
            }
        } else {
            $recipientEmail = $recipient['email'];
            $recipientName  = $recipient['name'] ?? 'User';
            $userUnit       = $recipient['unit_number'] ?: 'Unit';
        }

        // -------------------------------------------------------------
        // OWNER / LANDLORD NOTIFICATIONS
        // -------------------------------------------------------------
        if ($role === 'landlord') {
            if (empty($recipientEmail) || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) || str_contains($recipientEmail, 'lead.dimaculangan@rentconnect.ph')) {
                $recipientEmail = 'rentconnect2026@gmail.com';
            }
            // 1. Payment Proof Submitted / Verification Required
            if ($type === 'payment' && in_array($referenceType, ['payment_pending', 'payment_submitted', 'payment_verification'], true)) {
                $amountPaid = 0.0;
                $billingCycle = date('Y-m-d');
                $tenantName = 'Tenant';
                $unitNum = 'Unit';

                if ($referenceId) {
                    $pStmt = $pdo->prepare("
                        SELECT p.amount_paid, p.amount_due, p.billing_cycle, u.name as tenant_name, un.unit_number
                        FROM payments p
                        JOIN users u ON p.tenant_id = u.id
                        LEFT JOIN units un ON p.unit_id = un.id
                        WHERE p.id = :pid
                        LIMIT 1
                    ");
                    $pStmt->execute([':pid' => $referenceId]);
                    $pData = $pStmt->fetch(PDO::FETCH_ASSOC);
                    if ($pData) {
                        $amountPaid = (float)($pData['amount_paid'] > 0 ? $pData['amount_paid'] : $pData['amount_due']);
                        $billingCycle = $pData['billing_cycle'];
                        $tenantName = $pData['tenant_name'];
                        $unitNum = $pData['unit_number'] ?: 'Unit';
                    }
                }

                EmailService::notifyOwnerPaymentProofSubmitted(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $tenantName,
                    $unitNum,
                    $amountPaid,
                    $billingCycle,
                    $referenceId ?: 0,
                    $userId
                );
                return;
            }

            // 2. New Maintenance Ticket Created
            if ($type === 'maintenance' && in_array($referenceType, ['ticket_open', 'ticket_created'], true)) {
                $ticketTitle = 'Maintenance Request';
                $category = 'General';
                $priority = 'normal';
                $tenantName = 'Tenant';
                $unitNum = 'Unit';

                if ($referenceId) {
                    $tStmt = $pdo->prepare("
                        SELECT mt.title, mt.category, mt.priority, u.name as tenant_name, un.unit_number
                        FROM maintenance_tickets mt
                        JOIN users u ON mt.tenant_id = u.id
                        LEFT JOIN units un ON mt.unit_id = un.id
                        WHERE mt.id = :tid
                        LIMIT 1
                    ");
                    $tStmt->execute([':tid' => $referenceId]);
                    $tData = $tStmt->fetch(PDO::FETCH_ASSOC);
                    if ($tData) {
                        $ticketTitle = $tData['title'];
                        $category    = $tData['category'];
                        $priority    = $tData['priority'];
                        $tenantName  = $tData['tenant_name'];
                        $unitNum     = $tData['unit_number'] ?: 'Unit';
                    }
                }

                EmailService::notifyOwnerMaintenanceTicketCreated(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $tenantName,
                    $unitNum,
                    $ticketTitle,
                    $category,
                    $priority,
                    $referenceId ?: 0,
                    $userId
                );
                return;
            }

            // 3. New Tenant Assigned / Registered
            if ($referenceType === 'tenant_registered' || $title === 'New Tenant Assigned') {
                $newTenantName = 'Tenant';
                $newUnit = 'Unit';
                if ($referenceId) {
                    $tenStmt = $pdo->prepare("
                        SELECT u.name, un.unit_number 
                        FROM users u 
                        LEFT JOIN units un ON u.unit_id = un.id 
                        WHERE u.id = :uid 
                        LIMIT 1
                    ");
                    $tenStmt->execute([':uid' => $referenceId]);
                    $tenData = $tenStmt->fetch(PDO::FETCH_ASSOC);
                    if ($tenData) {
                        $newTenantName = $tenData['name'];
                        $newUnit = $tenData['unit_number'] ?: 'Unit';
                    }
                }

                EmailService::notifyOwnerTenantRegistered(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $newTenantName,
                    $newUnit,
                    $referenceId ?: 0,
                    $userId
                );
                return;
            }

            // 4. Tenant Account / Profile Updated
            if ($referenceType === 'tenant_profile_update' || str_contains(strtolower($title), 'profile updated')) {
                $tName = 'Tenant';
                $tUnit = 'Unit';
                if ($referenceId) {
                    $tenStmt = $pdo->prepare("
                        SELECT u.name, un.unit_number 
                        FROM users u 
                        LEFT JOIN units un ON u.unit_id = un.id 
                        WHERE u.id = :uid 
                        LIMIT 1
                    ");
                    $tenStmt->execute([':uid' => $referenceId]);
                    $tData = $tenStmt->fetch(PDO::FETCH_ASSOC);
                    if ($tData) {
                        $tName = $tData['name'];
                        $tUnit = $tData['unit_number'] ?: 'Unit';
                    }
                }

                EmailService::notifyOwnerTenantAccountUpdated(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $tName,
                    $tUnit,
                    $message,
                    $referenceId ?: 0,
                    $userId
                );
                return;
            }

            // Fallback: General Landlord Notification
            $config = MailConfig::get();
            EmailService::sendGeneralNotification(
                $pdo,
                $recipientEmail,
                $recipientName,
                $title,
                $message,
                $config['app_url'] . '/admin_dashboard.php',
                'Open Admin Dashboard',
                $userId
            );
            return;
        }

        // -------------------------------------------------------------
        // TENANT NOTIFICATIONS
        // -------------------------------------------------------------
        if ($role === 'tenant') {
            // 1. Payment Proof Verified
            if ($type === 'payment' && in_array($referenceType, ['payment_approved', 'payment_verified'], true)) {
                $amountPaid = 0.0;
                $billingCycle = date('Y-m-d');
                $unitNum = $userUnit;

                $refNum = null;
                if ($referenceId) {
                    $pStmt = $pdo->prepare("
                        SELECT p.id, p.amount_paid, p.amount_due, p.billing_cycle, p.payment_method, un.unit_number
                        FROM payments p
                        LEFT JOIN units un ON p.unit_id = un.id
                        WHERE p.id = :pid
                        LIMIT 1
                    ");
                    $pStmt->execute([':pid' => $referenceId]);
                    $pData = $pStmt->fetch(PDO::FETCH_ASSOC);
                    if ($pData) {
                        $amountPaid = (float)($pData['amount_paid'] > 0 ? $pData['amount_paid'] : $pData['amount_due']);
                        $billingCycle = $pData['billing_cycle'];
                        $unitNum = $pData['unit_number'] ?: $userUnit;
                        $refNum = EmailService::extractPaymentReference($pData);
                    }
                }

                EmailService::notifyTenantPaymentVerified(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $unitNum,
                    $amountPaid,
                    $billingCycle,
                    $referenceId ?: 0,
                    $userId,
                    $refNum
                );
                return;
            }

            // 2. Payment Proof Rejected
            if ($type === 'payment' && in_array($referenceType, ['payment_rejected', 'payment_correction'], true)) {
                $amountPaid = 0.0;
                $notes = '';
                $unitNum = $userUnit;
                $billingCycle = null;
                $refNum = null;

                if ($referenceId) {
                    $pStmt = $pdo->prepare("
                        SELECT p.id, p.amount_paid, p.amount_due, p.billing_cycle, p.payment_method, p.verification_notes, un.unit_number
                        FROM payments p
                        LEFT JOIN units un ON p.unit_id = un.id
                        WHERE p.id = :pid
                        LIMIT 1
                    ");
                    $pStmt->execute([':pid' => $referenceId]);
                    $pData = $pStmt->fetch(PDO::FETCH_ASSOC);
                    if ($pData) {
                        $amountPaid = (float)($pData['amount_paid'] > 0 ? $pData['amount_paid'] : $pData['amount_due']);
                        $notes = (string)($pData['verification_notes'] ?? '');
                        $unitNum = $pData['unit_number'] ?: $userUnit;
                        $billingCycle = $pData['billing_cycle'] ?? null;
                        $refNum = EmailService::extractPaymentReference($pData);
                    }
                }

                EmailService::notifyTenantPaymentRejected(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $unitNum,
                    $amountPaid,
                    $notes,
                    $referenceId ?: 0,
                    $userId,
                    $refNum,
                    $billingCycle
                );
                return;
            }

            // 3. Payment Reminders (Upcoming, Due Today, Overdue)
            if ($type === 'payment' && in_array($referenceType, ['payment_upcoming', 'payment_due_today', 'payment_overdue'], true)) {
                $remType = str_replace('payment_', '', $referenceType);
                $amountDue = 0.0;
                $dueDate = date('Y-m-d');
                $unitNum = $userUnit;

                if ($referenceId) {
                    $pStmt = $pdo->prepare("
                        SELECT p.amount_due, p.due_date, un.unit_number
                        FROM payments p
                        LEFT JOIN units un ON p.unit_id = un.id
                        WHERE p.id = :pid
                        LIMIT 1
                    ");
                    $pStmt->execute([':pid' => $referenceId]);
                    $pData = $pStmt->fetch(PDO::FETCH_ASSOC);
                    if ($pData) {
                        $amountDue = (float)$pData['amount_due'];
                        $dueDate   = (string)$pData['due_date'];
                        $unitNum   = $pData['unit_number'] ?: $userUnit;
                    }
                }

                EmailService::notifyTenantPaymentReminder(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $unitNum,
                    $amountDue,
                    $dueDate,
                    $remType,
                    $referenceId ?: 0,
                    $userId
                );
                return;
            }

            // 4. Maintenance Ticket Status Updated / Resolved
            if ($type === 'maintenance' && $referenceId) {
                $ticketTitle = 'Maintenance Request';
                $status = 'updated';
                $notes = '';
                $unitNum = $userUnit;

                $tStmt = $pdo->prepare("
                    SELECT mt.title, mt.status, mt.resolution_notes, un.unit_number
                    FROM maintenance_tickets mt
                    LEFT JOIN units un ON mt.unit_id = un.id
                    WHERE mt.id = :tid
                    LIMIT 1
                ");
                $tStmt->execute([':tid' => $referenceId]);
                $tData = $tStmt->fetch(PDO::FETCH_ASSOC);
                if ($tData) {
                    $ticketTitle = $tData['title'];
                    $status      = $tData['status'];
                    $notes       = (string)($tData['resolution_notes'] ?? '');
                    $unitNum     = $tData['unit_number'] ?: $userUnit;
                }

                EmailService::notifyTenantMaintenanceUpdated(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $unitNum,
                    $ticketTitle,
                    $status,
                    $notes,
                    $referenceId,
                    $userId
                );
                return;
            }

            // 5. Important Announcements from Owner
            if ($type === 'announcement' || str_contains((string)$referenceType, 'announcement')) {
                EmailService::notifyTenantAnnouncement(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $title,
                    $message,
                    $referenceId ?: 0,
                    $userId
                );
                return;
            }

            // 6. Welcome New Tenant
            if ($referenceType === 'tenant_welcome' || str_contains(strtolower($title), 'welcome')) {
                EmailService::notifyTenantWelcome(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $userUnit,
                    $userId,
                    $userId
                );
                return;
            }

            // 6b. Account Verified
            if ($referenceType === 'account_verified' || $referenceType === 'id_verification_verified') {
                EmailService::notifyTenantAccountVerified($pdo, $userId);
                return;
            }

            // 7. Password Reset Success
            if ($referenceType === 'password_reset' || str_contains(strtolower($title), 'password reset')) {
                EmailService::notifyPasswordResetSuccess(
                    $pdo,
                    $recipientEmail,
                    $recipientName,
                    $userId
                );
                return;
            }

            // Fallback: General Tenant Notification
            $config = MailConfig::get();
            EmailService::sendGeneralNotification(
                $pdo,
                $recipientEmail,
                $recipientName,
                $title,
                $message,
                $config['app_url'] . '/tenant_portal.php',
                'Open Tenant Portal',
                $userId
            );
            return;
        }
    }

    /**
     * Send notification to all active Landlords / Owners
     * Allows Owner events: Payment submissions, Maintenance tickets, and Tenant Reports.
     */
    public static function notifyLandlords(
        PDO $pdo,
        string $type,
        string $title,
        string $message,
        ?string $link = null,
        ?int $referenceId = null,
        ?string $referenceType = null,
        bool $sendEmail = true
    ): void {
        $allowedTypes = ['payment', 'maintenance', 'report'];
        if (!in_array($type, $allowedTypes, true)) {
            return;
        }

        $stmt = $pdo->query("SELECT id FROM users WHERE role = 'landlord' AND is_active = TRUE");
        $landlords = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($landlords)) {
            self::create($pdo, 1, 'landlord', $type, $title, $message, $link, $referenceId, $referenceType, $sendEmail);
            return;
        }

        foreach ($landlords as $lid) {
            self::create($pdo, (int)$lid, 'landlord', $type, $title, $message, $link, $referenceId, $referenceType, $sendEmail);
        }
    }

    /**
     * Send notification to a specific Tenant
     */
    public static function notifyTenant(
        PDO $pdo,
        int $tenantId,
        string $type,
        string $title,
        string $message,
        ?string $link = null,
        ?int $referenceId = null,
        ?string $referenceType = null,
        bool $sendEmail = true
    ): int {
        return self::create($pdo, $tenantId, 'tenant', $type, $title, $message, $link, $referenceId, $referenceType, $sendEmail);
    }

    /**
     * Helper for notifying the owner/landlords
     */
    public static function notifyOwner(
        string $referenceType,
        int $tenantId,
        string $message,
        string $title = 'Owner Notification'
    ): void {
        try {
            $pdo = Database::getConnection();
            self::notifyLandlords($pdo, 'account', $title, $message, 'sectionDirectory', $tenantId, $referenceType, false);
        } catch (Throwable $e) {
            error_log("[NotificationService] notifyOwner error: " . $e->getMessage());
        }
    }

    /**
     * Broadcast an important announcement to all active tenants
     */
    public static function broadcastAnnouncement(PDO $pdo, string $title, string $message): int
    {
        $stmt = $pdo->query("SELECT id, name, email FROM users WHERE role = 'tenant' AND is_active = TRUE");
        $tenants = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $count = 0;

        foreach ($tenants as $t) {
            self::notifyTenant(
                $pdo,
                (int)$t['id'],
                'announcement',
                $title,
                $message,
                'tenantProfile',
                null,
                'announcement_broadcast',
                true
            );
            $count++;
        }

        return $count;
    }

    /**
     * Fetch all notifications strictly scoped to a specific user, sorted newest first.
     */
    public static function getForUser(PDO $pdo, int $userId, int $limit = 50): array
    {
        $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = :uid LIMIT 1");
        $roleStmt->execute([':uid' => $userId]);
        $userRole = (string)$roleStmt->fetchColumn();

        if ($userRole === 'landlord') {
            $stmt = $pdo->prepare("
                SELECT id, user_id, role, type, title, message, link, reference_id, reference_type, is_read, created_at
                FROM notifications
                WHERE user_id = :uid
                  AND type IN ('payment', 'maintenance', 'report')
                ORDER BY created_at DESC, id DESC
                LIMIT :lim
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT id, user_id, role, type, title, message, link, reference_id, reference_type, is_read, created_at
                FROM notifications
                WHERE user_id = :uid
                ORDER BY created_at DESC, id DESC
                LIMIT :lim
            ");
        }

        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['time_ago'] = self::formatTimeAgo($r['created_at']);
            $r['is_read'] = filter_var($r['is_read'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            $r['formatted_date'] = date('M j, Y • g:i A', strtotime($r['created_at']));
        }

        return $rows;
    }

    /**
     * Count unread notifications strictly scoped to a user
     */
    public static function getUnreadCount(PDO $pdo, int $userId): int
    {
        $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = :uid LIMIT 1");
        $roleStmt->execute([':uid' => $userId]);
        $userRole = (string)$roleStmt->fetchColumn();

        if ($userRole === 'landlord') {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM notifications 
                WHERE user_id = :uid 
                  AND is_read = FALSE
                  AND type IN ('payment', 'maintenance', 'report')
            ");
        } else {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = FALSE");
        }

        $stmt->execute([':uid' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Mark an individual notification as read
     */
    public static function markAsRead(PDO $pdo, int $notificationId, int $userId): bool
    {
        $stmt = $pdo->prepare("
            UPDATE notifications 
            SET is_read = TRUE, read_at = NOW() 
            WHERE id = :id AND user_id = :uid
        ");
        return $stmt->execute([':id' => $notificationId, ':uid' => $userId]);
    }

    /**
     * Mark all notifications as read strictly for a user
     */
    public static function markAllAsRead(PDO $pdo, int $userId): bool
    {
        $roleStmt = $pdo->prepare("SELECT role FROM users WHERE id = :uid LIMIT 1");
        $roleStmt->execute([':uid' => $userId]);
        $userRole = (string)$roleStmt->fetchColumn();

        if ($userRole === 'landlord') {
            $stmt = $pdo->prepare("
                UPDATE notifications 
                SET is_read = TRUE, read_at = NOW() 
                WHERE user_id = :uid 
                  AND is_read = FALSE
                  AND type IN ('payment', 'maintenance', 'report')
            ");
        } else {
            $stmt = $pdo->prepare("
                UPDATE notifications 
                SET is_read = TRUE, read_at = NOW() 
                WHERE user_id = :uid AND is_read = FALSE
            ");
        }

        return $stmt->execute([':uid' => $userId]);
    }

    /**
     * Human-friendly relative time string
     */
    public static function formatTimeAgo(string $datetime): string
    {
        $timestamp = strtotime($datetime);
        $diff = time() - $timestamp;

        if ($diff < 60) {
            return 'Just now';
        }
        if ($diff < 3600) {
            $mins = (int)floor($diff / 60);
            return $mins . 'm ago';
        }
        if ($diff < 86400) {
            $hours = (int)floor($diff / 3600);
            return $hours . 'h ago';
        }
        if ($diff < 604800) {
            $days = (int)floor($diff / 86400);
            return $days . 'd ago';
        }
        return date('M j', $timestamp);
    }

    /**
     * Synchronize and backfill system-event notifications for in-app badge display
     * Note: Passes sendEmail = false to prevent sending emails on simple page load/dashboard syncs.
     */
    public static function syncSystemNotifications(PDO $pdo, array $user): void
    {
        $userId = (int)($user['id'] ?? 0);
        $role = $user['role'] ?? 'tenant';
        if ($userId <= 0) return;

        $today = date('Y-m-d');

        if ($role === 'landlord') {
            // Remove any stray non-owner notification categories
            $cleanStmt = $pdo->prepare("
                DELETE FROM notifications 
                WHERE user_id = :uid 
                  AND type NOT IN ('payment', 'maintenance', 'report')
            ");
            $cleanStmt->execute([':uid' => $userId]);

            // 1. Sync pending payments needing verification
            $pendingPaymentsStmt = $pdo->query("
                SELECT p.id, p.billing_cycle, p.amount_paid, p.payment_date, p.created_at, 
                       u.name as tenant_name, un.unit_number
                FROM payments p
                JOIN users u ON p.tenant_id = u.id
                LEFT JOIN units un ON p.unit_id = un.id
                WHERE p.status = 'pending'
                  AND (u.is_archived = FALSE OR u.is_archived IS NULL)
                  AND u.deleted_at IS NULL
            ");
            while ($p = $pendingPaymentsStmt->fetch(PDO::FETCH_ASSOC)) {
                $tenantName = $p['tenant_name'] ?? 'Tenant';
                $unitNum = $p['unit_number'] ?: 'Unit';
                $amountPaidStr = '₱' . number_format((float)$p['amount_paid'], 2);
                $subDateRaw = !empty($p['payment_date']) ? $p['payment_date'] : (!empty($p['created_at']) ? $p['created_at'] : 'now');
                $subDate = date('M j, Y', strtotime($subDateRaw));

                self::create(
                    $pdo,
                    $userId,
                    'landlord',
                    'payment',
                    'Tenant Rent Payment Submission',
                    "Tenant: {$tenantName} • Unit: {$unitNum} • Amount Paid: {$amountPaidStr} • Submitted: {$subDate}",
                    'sectionPayments',
                    (int)$p['id'],
                    'payment_submitted',
                    false
                );
            }

            // 2. Sync open/pending maintenance tickets
            $openTicketsStmt = $pdo->query("
                SELECT mt.id, mt.title, mt.created_at, u.name as tenant_name, un.unit_number
                FROM maintenance_tickets mt
                JOIN users u ON mt.tenant_id = u.id
                LEFT JOIN units un ON mt.unit_id = un.id
                WHERE LOWER(TRIM(mt.status)) IN ('open', 'pending')
                  AND (u.is_archived = FALSE OR u.is_archived IS NULL)
                  AND u.deleted_at IS NULL
            ");
            while ($t = $openTicketsStmt->fetch(PDO::FETCH_ASSOC)) {
                $tenantName = $t['tenant_name'] ?? 'Tenant';
                $unitNum = $t['unit_number'] ?: 'Unit';
                $ticketSubject = $t['title'] ?? 'Maintenance Request';
                $subDateRaw = !empty($t['created_at']) ? $t['created_at'] : 'now';
                $subDate = date('M j, Y', strtotime($subDateRaw));

                self::create(
                    $pdo,
                    $userId,
                    'landlord',
                    'maintenance',
                    'Tenant Maintenance Ticket Submission',
                    "Tenant: {$tenantName} • Unit: {$unitNum} • Ticket Subject: {$ticketSubject} • Submitted: {$subDate}",
                    'sectionTickets',
                    (int)$t['id'],
                    'ticket_open',
                    false
                );
            }

            // 3. Sync pending tenant reports
            try {
                $openReportsStmt = $pdo->query("
                    SELECT tr.id, tr.category, tr.subject, tr.created_at, u.name as tenant_name, un.unit_number
                    FROM tenant_reports tr
                    JOIN users u ON tr.tenant_id = u.id
                    LEFT JOIN units un ON tr.unit_id = un.id
                    WHERE LOWER(TRIM(tr.status)) = 'pending'
                      AND (u.is_archived = FALSE OR u.is_archived IS NULL)
                      AND u.deleted_at IS NULL
                ");
                while ($rep = $openReportsStmt->fetch(PDO::FETCH_ASSOC)) {
                    $tenantName = $rep['tenant_name'] ?? 'Tenant';
                    $unitNum = $rep['unit_number'] ?: 'Unit';
                    $category = $rep['category'] ?? 'General Report';
                    $subject = $rep['subject'] ?? 'Tenant Report';
                    $subDateRaw = !empty($rep['created_at']) ? $rep['created_at'] : 'now';
                    $subDate = date('M j, Y', strtotime($subDateRaw));

                    self::create(
                        $pdo,
                        $userId,
                        'landlord',
                        'report',
                        'New Tenant General Report',
                        "Tenant: {$tenantName} • Unit: {$unitNum} • Category: {$category} • Subject: {$subject} • Submitted: {$subDate}",
                        'sectionReports',
                        (int)$rep['id'],
                        'report_submitted',
                        false
                    );
                }
            } catch (Throwable $repSyncEx) {}
        } elseif ($role === 'tenant') {
            // 1. Check unit assignment welcome
            if (!empty($user['unit_id'])) {
                $unitStmt = $pdo->prepare("SELECT unit_number, monthly_rent FROM units WHERE id = :uid LIMIT 1");
                $unitStmt->execute([':uid' => $user['unit_id']]);
                $unitRow = $unitStmt->fetch(PDO::FETCH_ASSOC);
                if ($unitRow) {
                    self::create(
                        $pdo,
                        $userId,
                        'tenant',
                        'account',
                        'Unit Assignment Confirmed',
                        "You are assigned to {$unitRow['unit_number']} with a monthly rent of ₱" . number_format((float)$unitRow['monthly_rent'], 2) . ".",
                        'tenantOverview',
                        (int)$user['unit_id'],
                        'unit_assignment',
                        false
                    );
                }
            }

            // 2. Check tenant payment records & due dates strictly for this tenant
            $paymentsStmt = $pdo->prepare("
                SELECT id, payment_type, billing_cycle, due_date, amount_due, amount_paid, status, verification_notes
                FROM payments
                WHERE tenant_id = :tid
                ORDER BY billing_cycle DESC, id DESC
            ");
            $paymentsStmt->execute([':tid' => $userId]);
            $tenantPays = $paymentsStmt->fetchAll(PDO::FETCH_ASSOC);

            $totDue = 0.0;
            $totPaid = 0.0;
            foreach ($tenantPays as $tp) {
                $tpStatus = strtolower(trim((string)($tp['status'] ?? '')));
                $tpType = strtolower(trim((string)($tp['payment_type'] ?? 'rent')));
                if ($tpStatus !== 'pending_setup') {
                    if ($tpType !== 'advance payment') $totDue += (float)($tp['amount_due'] ?? 0);
                    if ($tpStatus === 'approved') {
                        $totPaid += ((float)($tp['amount_paid'] ?? 0) > 0 ? (float)$tp['amount_paid'] : (float)($tp['amount_due'] ?? 0));
                    }
                }
            }
            $netBal = round($totDue - $totPaid, 2);

            foreach ($tenantPays as $p) {
                $pTypeRaw = (string)($p['payment_type'] ?? 'Rent');
                $pTypeLower = strtolower(trim($pTypeRaw));
                $month = !empty($p['billing_cycle']) ? date('F Y', strtotime((string)$p['billing_cycle'])) : 'Current Cycle';
                $dueDate = !empty($p['due_date']) ? date('Y-m-d', strtotime((string)$p['due_date'])) : '';
                $pStatus = strtolower(trim((string)($p['status'] ?? '')));
                $amtDue = (float)($p['amount_due'] ?? 0);
                $amtPaid = (float)($p['amount_paid'] ?? 0);

                if ($pStatus === 'approved') {
                    self::create(
                        $pdo,
                        $userId,
                        'tenant',
                        'payment',
                        'Payment Proof Verified',
                        "Your {$pTypeRaw} payment for {$month} has been verified and approved by the owner.",
                        'tenantPayments',
                        (int)$p['id'],
                        'payment_approved',
                        false
                    );
                } elseif ($pStatus === 'rejected') {
                    $notes = !empty($p['verification_notes']) ? ' (' . $p['verification_notes'] . ')' : '';
                    self::create(
                        $pdo,
                        $userId,
                        'tenant',
                        'payment',
                        'Payment Proof Rejected',
                        "Your {$pTypeRaw} payment for {$month} was rejected{$notes}. Please check payment details and re-submit.",
                        'tenantPayments',
                        (int)$p['id'],
                        'payment_rejected',
                        false
                    );
                } elseif ($netBal > 0.01 && $pTypeLower !== 'advance payment' && in_array($pStatus, ['unpaid', 'overdue'], true) && ($amtDue - $amtPaid) > 0.01 && $dueDate !== '') {
                    if ($today > $dueDate) {
                        self::create(
                            $pdo,
                            $userId,
                            'tenant',
                            'payment',
                            'Rental Payment Overdue',
                            "Your rental payment for {$month} is overdue. Please submit your payment receipt.",
                            'tenantPayments',
                            (int)$p['id'],
                            'payment_overdue',
                            false
                        );
                    } elseif ($today === $dueDate) {
                        self::create(
                            $pdo,
                            $userId,
                            'tenant',
                            'payment',
                            'Rental Payment Due Today',
                            "Your rental payment for {$month} (₱" . number_format($amtDue, 2) . ") is due today.",
                            'tenantPayments',
                            (int)$p['id'],
                            'payment_due_today',
                            false
                        );
                    } else {
                        self::create(
                            $pdo,
                            $userId,
                            'tenant',
                            'payment',
                            'Upcoming Rental Payment Due',
                            "Your rental payment for {$month} is due on " . date('F j, Y', strtotime($dueDate)) . ".",
                            'tenantPayments',
                            (int)$p['id'],
                            'payment_upcoming',
                            false
                        );
                    }
                }
            }

            // 3. Check maintenance tickets strictly for this tenant (all normalized DB statuses)
            $ticketsStmt = $pdo->prepare("
                SELECT id, title, status, resolution_notes
                FROM maintenance_tickets
                WHERE tenant_id = :tid
                ORDER BY id DESC
            ");
            $ticketsStmt->execute([':tid' => $userId]);
            while ($t = $ticketsStmt->fetch(PDO::FETCH_ASSOC)) {
                $tStatusLower = strtolower(trim((string)($t['status'] ?? '')));
                if (in_array($tStatusLower, ['done', 'resolved', 'closed', 'completed'], true)) {
                    self::create(
                        $pdo,
                        $userId,
                        'tenant',
                        'maintenance',
                        'Maintenance Request Resolved',
                        "Your maintenance request #{$t['id']} ('{$t['title']}') is now marked as Done.",
                        'tenantMaintenance',
                        (int)$t['id'],
                        'ticket_resolved',
                        false
                    );
                } elseif (in_array($tStatusLower, ['on-going', 'ongoing', 'in_progress'], true)) {
                    self::create(
                        $pdo,
                        $userId,
                        'tenant',
                        'maintenance',
                        'Maintenance In Progress',
                        "The owner has updated ticket #{$t['id']} ('{$t['title']}'). Work is currently On-Going.",
                        'tenantMaintenance',
                        (int)$t['id'],
                        'ticket_in_progress',
                        false
                    );
                }
            }

            // 4. Check reviewed tenant reports strictly for this tenant
            try {
                $repStmt = $pdo->prepare("
                    SELECT id, subject, status, owner_remarks
                    FROM tenant_reports
                    WHERE tenant_id = :tid
                      AND LOWER(TRIM(status)) != 'pending'
                    ORDER BY id DESC
                ");
                $repStmt->execute([':tid' => $userId]);
                while ($rep = $repStmt->fetch(PDO::FETCH_ASSOC)) {
                    $repStatus = trim((string)($rep['status'] ?? 'Reviewed'));
                    $repCode = '#GR-' . str_pad((string)$rep['id'], 4, '0', STR_PAD_LEFT);
                    $remSuffix = !empty($rep['owner_remarks']) ? ' Owner remarks: ' . $rep['owner_remarks'] : '';
                    self::create(
                        $pdo,
                        $userId,
                        'tenant',
                        'report',
                        "Report {$repCode} {$repStatus}",
                        "Your report {$repCode} ('{$rep['subject']}') has been marked as {$repStatus}.{$remSuffix}",
                        'tenantReport',
                        (int)$rep['id'],
                        'report_' . strtolower($repStatus),
                        false
                    );
                }
            } catch (Throwable $repTenantEx) {}
        }
    }
}
