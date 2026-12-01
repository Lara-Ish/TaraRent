<?php
/**
 * RentConnect - Durable Media Serving Endpoint
 * Serves uploaded payment receipts, maintenance photos, and tenant report attachments
 * from local uploads/ first and falls back cleanly to PostgreSQL media_files storage
 * so uploaded assets remain viewable after container restarts (e.g. Render ephemeral disks).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    http_response_code(405);
    exit('Method Not Allowed');
}

// Require active session for authenticated portal media access
if (!Auth::check()) {
    http_response_code(403);
    exit('Authentication required');
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$rawPath = trim((string)($_GET['path'] ?? ''));
$rawBucket = trim((string)($_GET['bucket'] ?? ''));
$rawFile = trim((string)($_GET['file'] ?? ''));

$normalized = str_replace('\\', '/', $rawPath !== '' ? $rawPath : ($rawBucket !== '' && $rawFile !== '' ? ($rawBucket . '/' . $rawFile) : $rawFile));
$normalized = preg_replace('/^(\.\/|\/)+/', '', $normalized);
$normalized = preg_replace('#/+#', '/', $normalized);

// Normalize singular /upload/ typo or leading uploads/ prefix
if (stripos($normalized, 'uploads/') === 0) {
    $normalized = substr($normalized, 8);
} elseif (stripos($normalized, 'upload/') === 0) {
    $normalized = substr($normalized, 7);
}

// Reject traversal attempts
if ($normalized === '' || str_contains($normalized, '..') || str_contains($normalized, "\0")) {
    http_response_code(400);
    exit('Invalid media path');
}

$segments = array_values(array_filter(explode('/', $normalized), static fn($s) => $s !== '' && $s !== '.'));
if (empty($segments)) {
    http_response_code(400);
    exit('Invalid media path');
}

$allowedBuckets = [
    'receipts', 'payments', 'proofs',
    'maintenance', 'tickets',
    'reports', 'requests',
    'avatars', 'id_verifications', 'id_photos', 'ids', 'live_captures', 'general'
];

$fileName = basename(end($segments));
if ($fileName === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $fileName)) {
    http_response_code(400);
    exit('Invalid media filename');
}

$bucket = 'general';
if (count($segments) >= 2) {
    $candBucket = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', $segments[count($segments) - 2]));
    if ($candBucket !== '') {
        $bucket = $candBucket;
    }
} elseif ($rawBucket !== '') {
    $candBucket = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', $rawBucket));
    if ($candBucket !== '') {
        $bucket = $candBucket;
    }
}

$extMimeMap = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
    'pdf'  => 'application/pdf',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];

$ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
$fallbackMime = $extMimeMap[$ext] ?? 'application/octet-stream';

// Candidate bucket aliases to search cleanly across legacy folder renames
$bucketAliases = [$bucket];
if ($bucket === 'receipts' || $bucket === 'payments' || $bucket === 'proofs') {
    $bucketAliases = array_values(array_unique([$bucket, 'receipts', 'payments', 'proofs']));
} elseif ($bucket === 'maintenance' || $bucket === 'tickets') {
    $bucketAliases = array_values(array_unique([$bucket, 'maintenance', 'tickets']));
} elseif ($bucket === 'reports' || $bucket === 'requests') {
    $bucketAliases = array_values(array_unique([$bucket, 'reports', 'requests']));
} else {
    $bucketAliases = array_values(array_unique([$bucket, 'receipts', 'maintenance', 'reports', 'avatars', 'id_verifications', 'id_photos', 'ids']));
}

// 1. Check local filesystem uploads/ directory first
$uploadsRoot = dirname(__DIR__) . '/uploads';
foreach ($bucketAliases as $bAlias) {
    if (!in_array($bAlias, $allowedBuckets, true)) {
        continue;
    }
    $localCandidate = $uploadsRoot . '/' . $bAlias . '/' . $fileName;
    if (is_file($localCandidate) && is_readable($localCandidate)) {
        $mime = function_exists('mime_content_type') ? (@mime_content_type($localCandidate) ?: $fallbackMime) : $fallbackMime;
        $bytes = @file_get_contents($localCandidate);
        if ($bytes !== false) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . strlen($bytes));
            header('Content-Disposition: inline; filename="' . $fileName . '"');
            header('Cache-Control: public, max-age=86400');
            if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
                exit;
            }
            echo $bytes;
            exit;
        }
    }
}

// 2. Fallback: Load durable copy from PostgreSQL media_files table
try {
    $pdo = Database::getConnection();
    $candidateKeys = [];
    foreach ($bucketAliases as $bAlias) {
        $candidateKeys[] = $bAlias . '/' . $fileName;
    }
    $candidateKeys[] = $fileName;

    $placeholders = implode(',', array_fill(0, count($candidateKeys), '?'));
    $stmt = $pdo->prepare("SELECT mime_type, data_base64 FROM media_files WHERE file_key IN ({$placeholders}) LIMIT 1");
    $stmt->execute($candidateKeys);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        // Secondary fallback match on trailing filename in case bucket differed
        $likeStmt = $pdo->prepare("SELECT mime_type, data_base64 FROM media_files WHERE file_key LIKE ? LIMIT 1");
        $likeStmt->execute(['%/' . $fileName]);
        $row = $likeStmt->fetch(PDO::FETCH_ASSOC);
    }

    if ($row && !empty($row['data_base64'])) {
        $binary = base64_decode((string)$row['data_base64'], true);
        if ($binary !== false) {
            $mime = !empty($row['mime_type']) ? (string)$row['mime_type'] : $fallbackMime;
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . strlen($binary));
            header('Content-Disposition: inline; filename="' . $fileName . '"');
            header('Cache-Control: public, max-age=86400');
            if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
                exit;
            }
            echo $binary;
            exit;
        }
    }
} catch (Throwable $e) {
    error_log('[media.php] Database media fetch error: ' . $e->getMessage());
}

http_response_code(404);
exit('Media file not found');
