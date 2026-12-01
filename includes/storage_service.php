<?php
/**
 * TaraRent - Supabase Cloud Storage Service
 * Handles uploading binary assets directly to Supabase Storage Buckets via REST API.
 */

declare(strict_types=1);

// Ensure environment variables are loaded
if (!function_exists('loadEnvFile') && file_exists(dirname(__DIR__) . '/config/credentials.php')) {
    require_once dirname(__DIR__) . '/config/credentials.php';
} elseif (function_exists('loadEnvFile') && empty(getenv('SUPABASE_URL')) && empty($_ENV['SUPABASE_URL'])) {
    loadEnvFile(dirname(__DIR__) . '/.env');
}

if (!function_exists('optimizeUploadedMediaBinary')) {
    /**
     * Downscale oversized raster images (while keeping PNG transparency) so DB and cloud storage remain fast.
     */
    function optimizeUploadedMediaBinary(string $fileData, string $mimeType): array
    {
        $maxBytes = 750 * 1024;
        $maxDim = 1600;
        if (
            !function_exists('imagecreatefromstring') ||
            !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)
        ) {
            return [$fileData, $mimeType];
        }

        $imgInfo = @getimagesizefromstring($fileData);
        if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return [$fileData, $mimeType];
        }
        [$origW, $origH] = $imgInfo;
        if (strlen($fileData) <= $maxBytes && $origW <= $maxDim && $origH <= $maxDim) {
            return [$fileData, $mimeType];
        }

        $src = @imagecreatefromstring($fileData);
        if (!$src) {
            return [$fileData, $mimeType];
        }

        $scale = min(1.0, $maxDim / max($origW, $origH));
        $newW = max(1, (int)round($origW * $scale));
        $newH = max(1, (int)round($origH * $scale));

        $dst = $src;
        if ($newW !== $origW || $newH !== $origH) {
            $dst = imagecreatetruecolor($newW, $newH);
            if ($mimeType === 'image/png' || $mimeType === 'image/webp') {
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);
            }
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
        }

        ob_start();
        $outMime = $mimeType;
        if ($mimeType === 'image/png') {
            imagepng($dst, null, 6);
        } elseif ($mimeType === 'image/webp' && function_exists('imagewebp')) {
            imagewebp($dst, null, 82);
        } else {
            imagejpeg($dst, null, 82);
            $outMime = 'image/jpeg';
        }
        $compressed = ob_get_clean();

        if ($dst !== $src) {
            imagedestroy($dst);
        }
        imagedestroy($src);

        if (is_string($compressed) && $compressed !== '' && (strlen($compressed) < strlen($fileData) || $scale < 1.0)) {
            return [$compressed, $outMime];
        }
        return [$fileData, $mimeType];
    }
}

if (!function_exists('persistUploadedMediaToDatabase')) {
    /**
     * Persist uploaded media bytes into PostgreSQL media_files table so uploads survive ephemeral container restarts.
     */
    function persistUploadedMediaToDatabase(string $bucket, string $fileName, string $mimeType, string $fileData): bool
    {
        try {
            if (!class_exists('Database') && file_exists(dirname(__DIR__) . '/config/db.php')) {
                require_once dirname(__DIR__) . '/config/db.php';
            }
            if (!class_exists('Database')) {
                return false;
            }
            $pdo = Database::getConnection();
            $cleanBucket = trim(str_replace('\\', '/', $bucket), '/');
            $cleanName = basename(str_replace('\\', '/', $fileName));
            if ($cleanName === '') {
                return false;
            }
            $fileKey = ($cleanBucket !== '' ? ($cleanBucket . '/') : '') . $cleanName;
            $nowManila = date('Y-m-d H:i:s');

            $stmt = $pdo->prepare("
                INSERT INTO media_files (file_key, bucket, mime_type, data_base64, file_size, created_at)
                VALUES (:file_key, :bucket, :mime_type, :data_base64, :file_size, :created_at)
                ON CONFLICT (file_key) DO UPDATE
                SET bucket = EXCLUDED.bucket,
                    mime_type = EXCLUDED.mime_type,
                    data_base64 = EXCLUDED.data_base64,
                    file_size = EXCLUDED.file_size,
                    created_at = EXCLUDED.created_at
            ");
            $stmt->execute([
                ':file_key'    => $fileKey,
                ':bucket'      => $cleanBucket !== '' ? $cleanBucket : 'general',
                ':mime_type'   => $mimeType,
                ':data_base64' => base64_encode($fileData),
                ':file_size'   => strlen($fileData),
                ':created_at'  => $nowManila,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[Media DB Persistence] Failed to store ' . $fileName . ': ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('uploadToSupabaseStorage')) {
    /**
     * Upload a file directly to Supabase Storage via REST API, with durable DB + local fallback.
     *
     * @param string $fileTmpPath Absolute local path to temporary file (e.g. $_FILES['...']['tmp_name'])
     * @param string $fileName Target filename or path in the bucket (e.g. 'receipt_123.jpg')
     * @param string $bucketName Supabase Storage bucket name (e.g. 'receipts', 'maintenance', 'reports', 'avatars')
     * @return string|false Public URL or resilient api/media.php path on success, or false on failure
     */
    function uploadToSupabaseStorage(string $fileTmpPath, string $fileName, string $bucketName = 'tararent'): string|false
    {
        // 1. Resolve configuration from environment
        $supabaseUrl = getenv('SUPABASE_URL') ?: ($_ENV['SUPABASE_URL'] ?? ($_SERVER['SUPABASE_URL'] ?? ''));
        if (empty($supabaseUrl)) {
            $supabaseUrl = 'https://asqnfbhzgqdlqxnuuugu.supabase.co';
        }
        $supabaseUrl = rtrim($supabaseUrl, '/');

        $supabaseServiceKey = getenv('SUPABASE_SERVICE_KEY') ?: ($_ENV['SUPABASE_SERVICE_KEY'] ?? ($_SERVER['SUPABASE_SERVICE_KEY'] ?? ''));
        $cleanFileName = basename(str_replace('\\', '/', ltrim($fileName, '/')));
        $cleanBucket = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($bucketName)) ?: 'general';

        // Public URL that will be returned upon successful cloud upload
        $publicUrl = "{$supabaseUrl}/storage/v1/object/public/{$cleanBucket}/{$cleanFileName}";

        // 2. Validate input temporary file
        if (!file_exists($fileTmpPath)) {
            error_log("[Supabase Storage] File does not exist: {$fileTmpPath}");
            return false;
        }

        $fileData = file_get_contents($fileTmpPath);
        if ($fileData === false) {
            error_log("[Supabase Storage] Failed to read temporary file content: {$fileTmpPath}");
            return false;
        }

        // 3. Detect MIME type
        $mimeType = 'application/octet-stream';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected = finfo_file($finfo, $fileTmpPath);
                if (!empty($detected)) {
                    $mimeType = $detected;
                }
                finfo_close($finfo);
            }
        } elseif (function_exists('mime_content_type')) {
            $detected = @mime_content_type($fileTmpPath);
            if (!empty($detected)) {
                $mimeType = $detected;
            }
        }

        // Fallback MIME mapping by extension if needed
        if ($mimeType === 'application/octet-stream') {
            $ext = strtolower(pathinfo($cleanFileName, PATHINFO_EXTENSION));
            $extMimes = [
                'jpg'  => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png'  => 'image/png',
                'webp' => 'image/webp',
                'gif'  => 'image/gif',
                'pdf'  => 'application/pdf',
                'doc'  => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ];
            if (isset($extMimes[$ext])) {
                $mimeType = $extMimes[$ext];
            }
        }

        // Downscale oversized images before persisting to Supabase/DB/Disk
        [$fileData, $mimeType] = optimizeUploadedMediaBinary($fileData, $mimeType);

        // Persist durable copy to PostgreSQL media_files + local uploads directory
        $dbPersisted = persistUploadedMediaToDatabase($cleanBucket, $cleanFileName, $mimeType, $fileData);
        $localSaved = false;
        try {
            $localDir = dirname(__DIR__) . '/uploads/' . $cleanBucket;
            if (!is_dir($localDir)) {
                @mkdir($localDir, 0777, true);
            }
            $targetLocalPath = $localDir . '/' . $cleanFileName;
            if (@file_put_contents($targetLocalPath, $fileData) !== false) {
                $localSaved = true;
            }
        } catch (Throwable $fallbackEx) {
            error_log("[Local Storage Fallback] Failed saving locally: " . $fallbackEx->getMessage());
        }

        // 4. Construct Supabase Storage REST API Endpoint & upload when key is configured
        $httpCode = 0;
        $curlError = '';
        $response = '';
        if (!empty($supabaseServiceKey) && !str_contains((string)$supabaseServiceKey, 'your_supabase')) {
            $endpoint = "{$supabaseUrl}/storage/v1/object/{$cleanBucket}/{$cleanFileName}";

            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $fileData,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $supabaseServiceKey,
                    'apiKey: ' . $supabaseServiceKey,
                    'Content-Type: ' . $mimeType,
                    'x-upsert: true',
                    'User-Agent: TaraRent/1.0'
                ]
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
        }

        // 5. Return Supabase URL on cloud success; otherwise return durable DB/local media endpoint
        if ($httpCode >= 200 && $httpCode < 300) {
            error_log("[Supabase Storage] Successfully uploaded '{$cleanFileName}' to bucket '{$cleanBucket}'. Public URL: {$publicUrl}");
            return $publicUrl;
        }

        if (!empty($supabaseServiceKey) && !str_contains((string)$supabaseServiceKey, 'your_supabase')) {
            error_log("[Supabase Storage] Upload failed (HTTP {$httpCode}): {$response} | cURL error: {$curlError}");
        } else {
            error_log("[Storage Info] Using durable DB + local fallback for '{$cleanBucket}/{$cleanFileName}'.");
        }

        if ($dbPersisted || $localSaved) {
            return 'api/media.php?path=' . rawurlencode($cleanBucket . '/' . $cleanFileName);
        }

        return false;
    }
}
