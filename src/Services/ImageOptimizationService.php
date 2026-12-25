<?php

namespace App\Services;

/**
 * Generates lightweight WebP card thumbnails (*_thumb.webp) alongside full-size
 * recipe images in /public/images/ so recipe listings and profile grids load fast
 * while single-recipe heroes, zoom lightboxes, and OG shares keep full resolution.
 */
class ImageOptimizationService {
    public const DEFAULT_MAX_WIDTH = 640;
    public const DEFAULT_QUALITY = 78;

    /**
     * Derives the relative thumbnail URL (e.g. /images/foo_thumb.webp) from a stored image URL.
     * Returns null for external URLs, placeholders, OG cache files, or already-thumbnailed paths.
     */
    public static function getThumbUrl(?string $imageUrl): ?string {
        $raw = trim((string)($imageUrl ?? ''));
        if ($raw === '' || str_starts_with($raw, 'data:')) {
            return null;
        }

        // Strip query string / fragment if present
        $pathOnly = parse_url($raw, PHP_URL_PATH);
        if (!is_string($pathOnly) || $pathOnly === '') {
            return null;
        }

        // Only handle local /images/ assets
        if (!str_starts_with($pathOnly, '/images/') && !str_starts_with($pathOnly, 'images/')) {
            return null;
        }

        $filename = basename($pathOnly);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return null;
        }

        if (
            str_contains($filename, 'default-veggie-vault-placeholder') ||
            str_ends_with(strtolower($filename), '_thumb.webp') ||
            str_starts_with(strtolower($filename), 'og_')
        ) {
            return null;
        }

        $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return null;
        }

        $stem = pathinfo($filename, PATHINFO_FILENAME);
        if ($stem === '') {
            return null;
        }

        return '/images/' . $stem . '_thumb.webp';
    }

    /**
     * Resolves a local /images/<file> URL safely to an absolute filesystem path.
     */
    public static function resolveLocalImagePath(?string $imageUrl): ?string {
        $raw = trim((string)($imageUrl ?? ''));
        if ($raw === '') {
            return null;
        }

        $pathOnly = parse_url($raw, PHP_URL_PATH);
        if (!is_string($pathOnly) || $pathOnly === '') {
            return null;
        }

        if (!str_starts_with($pathOnly, '/images/') && !str_starts_with($pathOnly, 'images/')) {
            return null;
        }

        $publicRoot = realpath(__DIR__ . '/../../public');
        if (!$publicRoot) {
            return null;
        }

        $imagesDir = $publicRoot . DIRECTORY_SEPARATOR . 'images';
        $filename = basename($pathOnly);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return null;
        }

        return $imagesDir . DIRECTORY_SEPARATOR . $filename;
    }

    /**
     * Ensures a *_thumb.webp thumbnail exists next to the given recipe image.
     *
     * @return array{
     *   status: string,
     *   thumb_url: ?string,
     *   orig_bytes: int,
     *   thumb_bytes: int,
     *   saved_bytes: int,
     *   message: string
     * }
     */
    public static function ensureThumbnail(
        ?string $imageUrl,
        bool $force = false,
        int $maxWidth = self::DEFAULT_MAX_WIDTH,
        int $quality = self::DEFAULT_QUALITY
    ): array {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            return [
                'status' => 'unsupported',
                'thumb_url' => null,
                'orig_bytes' => 0,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Server PHP GD WebP support is unavailable.',
            ];
        }

        $thumbUrl = self::getThumbUrl($imageUrl);
        if ($thumbUrl === null) {
            return [
                'status' => 'skipped',
                'thumb_url' => null,
                'orig_bytes' => 0,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Image does not require a thumbnail.',
            ];
        }

        $srcPath = self::resolveLocalImagePath($imageUrl);
        $thumbPath = self::resolveLocalImagePath($thumbUrl);
        if (!$srcPath || !$thumbPath || !is_file($srcPath)) {
            return [
                'status' => 'missing',
                'thumb_url' => null,
                'orig_bytes' => 0,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Source image file not found on disk.',
            ];
        }

        $origBytes = (int)@filesize($srcPath);

        if (!$force && is_file($thumbPath)) {
            $existingSize = (int)@filesize($thumbPath);
            $srcMtime = (int)@filemtime($srcPath);
            $thumbMtime = (int)@filemtime($thumbPath);
            if ($existingSize > 0 && $thumbMtime >= $srcMtime) {
                return [
                    'status' => 'skipped',
                    'thumb_url' => $thumbUrl,
                    'orig_bytes' => $origBytes,
                    'thumb_bytes' => $existingSize,
                    'saved_bytes' => max(0, $origBytes - $existingSize),
                    'message' => 'Thumbnail already up to date.',
                ];
            }
        }

        $imgInfo = @getimagesize($srcPath);
        if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return [
                'status' => 'error',
                'thumb_url' => null,
                'orig_bytes' => $origBytes,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Unable to read source image dimensions.',
            ];
        }

        $mime = strtolower((string)($imgInfo['mime'] ?? ''));
        $srcImg = self::loadImageResource($srcPath, $mime);
        if (!$srcImg) {
            return [
                'status' => 'error',
                'thumb_url' => null,
                'orig_bytes' => $origBytes,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Unsupported or unreadable image format: ' . ($mime ?: 'unknown'),
            ];
        }

        // Apply EXIF orientation fix for phone-uploaded JPEGs
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($srcPath);
            $orientation = (int)($exif['Orientation'] ?? 1);
            if ($orientation === 3) {
                $rotated = @imagerotate($srcImg, 180, 0);
                if ($rotated) {
                    imagedestroy($srcImg);
                    $srcImg = $rotated;
                }
            } elseif ($orientation === 6) {
                $rotated = @imagerotate($srcImg, -90, 0);
                if ($rotated) {
                    imagedestroy($srcImg);
                    $srcImg = $rotated;
                }
            } elseif ($orientation === 8) {
                $rotated = @imagerotate($srcImg, 90, 0);
                if ($rotated) {
                    imagedestroy($srcImg);
                    $srcImg = $rotated;
                }
            }
        }

        $srcW = imagesx($srcImg);
        $srcH = imagesy($srcImg);
        $targetMaxW = max(120, min(1600, $maxWidth));
        $targetQuality = max(40, min(95, $quality));

        if ($srcW > $targetMaxW) {
            $dstW = $targetMaxW;
            $dstH = max(1, (int)round(($srcH / $srcW) * $dstW));
        } else {
            $dstW = $srcW;
            $dstH = $srcH;
        }

        $dstImg = imagecreatetruecolor($dstW, $dstH);
        if (!$dstImg) {
            imagedestroy($srcImg);
            return [
                'status' => 'error',
                'thumb_url' => null,
                'orig_bytes' => $origBytes,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Failed to allocate thumbnail canvas.',
            ];
        }

        imagealphablending($dstImg, false);
        imagesavealpha($dstImg, true);
        $transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
        imagefilledrectangle($dstImg, 0, 0, $dstW, $dstH, $transparent);

        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
        imagedestroy($srcImg);

        // Write atomically so concurrent requests never read a half-written WebP
        $tmpPath = $thumbPath . '.tmp.' . bin2hex(random_bytes(4));
        $ok = @imagewebp($dstImg, $tmpPath, $targetQuality);
        imagedestroy($dstImg);

        if (!$ok || !is_file($tmpPath) || (int)@filesize($tmpPath) === 0) {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
            return [
                'status' => 'error',
                'thumb_url' => null,
                'orig_bytes' => $origBytes,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Failed to write WebP thumbnail file.',
            ];
        }

        if (!@rename($tmpPath, $thumbPath)) {
            @unlink($tmpPath);
            return [
                'status' => 'error',
                'thumb_url' => null,
                'orig_bytes' => $origBytes,
                'thumb_bytes' => 0,
                'saved_bytes' => 0,
                'message' => 'Failed to move thumbnail into place.',
            ];
        }

        $thumbBytes = (int)@filesize($thumbPath);
        return [
            'status' => 'created',
            'thumb_url' => $thumbUrl,
            'orig_bytes' => $origBytes,
            'thumb_bytes' => $thumbBytes,
            'saved_bytes' => max(0, $origBytes - $thumbBytes),
            'message' => 'WebP thumbnail created.',
        ];
    }

    /**
     * Best-effort wrapper for save/upload flows so thumbnail issues never block the user.
     */
    public static function ensureThumbnailSafe(?string $imageUrl): ?string {
        try {
            $res = self::ensureThumbnail($imageUrl, false);
            return $res['thumb_url'] ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resizes and encodes raw avatar image bytes directly into a lightweight WebP file
     * (max 256x256, preserving aspect ratio and transparency).
     * Returns ['filename' => string, 'url' => string, 'orig_bytes' => int, 'new_bytes' => int] or null on failure.
     */
    public static function optimizeAvatarBytes(
        string $rawBytes,
        string $targetDir,
        string $baseName,
        int $maxSize = 256,
        int $quality = 82
    ): ?array {
        if (!extension_loaded('gd') || !function_exists('imagewebp') || $rawBytes === '') {
            return null;
        }

        $imgInfo = @getimagesizefromstring($rawBytes);
        if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return null;
        }

        $srcImg = @imagecreatefromstring($rawBytes);
        if (!$srcImg) {
            return null;
        }

        // Apply EXIF orientation fix for phone-uploaded JPEGs
        $mime = strtolower((string)($imgInfo['mime'] ?? ''));
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $tmpExif = @tempnam(sys_get_temp_dir(), 'vvexif_');
            if ($tmpExif) {
                @file_put_contents($tmpExif, $rawBytes);
                $exif = @exif_read_data($tmpExif);
                @unlink($tmpExif);
                $orientation = (int)($exif['Orientation'] ?? 1);
                if ($orientation === 3) {
                    $rotated = @imagerotate($srcImg, 180, 0);
                    if ($rotated) { imagedestroy($srcImg); $srcImg = $rotated; }
                } elseif ($orientation === 6) {
                    $rotated = @imagerotate($srcImg, -90, 0);
                    if ($rotated) { imagedestroy($srcImg); $srcImg = $rotated; }
                } elseif ($orientation === 8) {
                    $rotated = @imagerotate($srcImg, 90, 0);
                    if ($rotated) { imagedestroy($srcImg); $srcImg = $rotated; }
                }
            }
        }

        $srcW = imagesx($srcImg);
        $srcH = imagesy($srcImg);
        $limit = max(64, min(512, $maxSize));
        $scale = min(1.0, $limit / max($srcW, $srcH));
        $dstW = max(1, (int)round($srcW * $scale));
        $dstH = max(1, (int)round($srcH * $scale));

        $dstImg = imagecreatetruecolor($dstW, $dstH);
        if (!$dstImg) {
            imagedestroy($srcImg);
            return null;
        }

        imagealphablending($dstImg, false);
        imagesavealpha($dstImg, true);
        $transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
        imagefilledrectangle($dstImg, 0, 0, $dstW, $dstH, $transparent);

        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
        imagedestroy($srcImg);

        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        $filename = $baseName . '.webp';
        $destPath = rtrim($targetDir, "/\\") . DIRECTORY_SEPARATOR . $filename;
        $tmpPath = $destPath . '.tmp.' . bin2hex(random_bytes(4));
        $ok = @imagewebp($dstImg, $tmpPath, max(40, min(95, $quality)));
        imagedestroy($dstImg);

        if (!$ok || !is_file($tmpPath) || (int)@filesize($tmpPath) === 0) {
            if (is_file($tmpPath)) @unlink($tmpPath);
            return null;
        }

        if (!@rename($tmpPath, $destPath)) {
            @unlink($tmpPath);
            return null;
        }

        return [
            'filename' => $filename,
            'url' => '/images/avatars/' . $filename,
            'orig_bytes' => strlen($rawBytes),
            'new_bytes' => (int)@filesize($destPath),
        ];
    }

    /**
     * Optimizes an existing local /images/avatars/<file> image into a lightweight 256x256 WebP.
     */
    public static function optimizeAvatarFile(
        ?string $avatarUrl,
        int $maxSize = 256,
        int $quality = 82
    ): array {
        $raw = trim((string)($avatarUrl ?? ''));
        if ($raw === '' || str_starts_with($raw, 'data:')) {
            return ['status' => 'skipped', 'new_url' => null, 'orig_bytes' => 0, 'new_bytes' => 0, 'saved_bytes' => 0];
        }
        $pathOnly = parse_url($raw, PHP_URL_PATH);
        if (!is_string($pathOnly) || !str_contains($pathOnly, '/images/avatars/')) {
            return ['status' => 'skipped', 'new_url' => null, 'orig_bytes' => 0, 'new_bytes' => 0, 'saved_bytes' => 0];
        }

        $publicRoot = realpath(__DIR__ . '/../../public');
        if (!$publicRoot) {
            return ['status' => 'error', 'new_url' => null, 'orig_bytes' => 0, 'new_bytes' => 0, 'saved_bytes' => 0];
        }

        $avatarsDir = $publicRoot . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'avatars';
        $filename = basename($pathOnly);
        $srcPath = $avatarsDir . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($srcPath)) {
            return ['status' => 'missing', 'new_url' => null, 'orig_bytes' => 0, 'new_bytes' => 0, 'saved_bytes' => 0];
        }

        $origBytes = (int)@filesize($srcPath);
        $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
        $imgInfo = @getimagesize($srcPath);
        $maxDim = $imgInfo ? max((int)$imgInfo[0], (int)$imgInfo[1]) : 9999;

        // Already a compact WebP avatar — skip
        if ($ext === 'webp' && $maxDim <= $maxSize && $origBytes <= 50 * 1024) {
            return ['status' => 'skipped', 'new_url' => '/images/avatars/' . $filename, 'orig_bytes' => $origBytes, 'new_bytes' => $origBytes, 'saved_bytes' => 0];
        }

        $rawBytes = @file_get_contents($srcPath);
        if ($rawBytes === false || $rawBytes === '') {
            return ['status' => 'error', 'new_url' => null, 'orig_bytes' => $origBytes, 'new_bytes' => 0, 'saved_bytes' => 0];
        }

        $stem = pathinfo($filename, PATHINFO_FILENAME);
        $newBaseName = str_ends_with($stem, '_opt') ? $stem : ($stem . '_opt');
        $res = self::optimizeAvatarBytes($rawBytes, $avatarsDir, $newBaseName, $maxSize, $quality);
        if (!$res) {
            return ['status' => 'error', 'new_url' => null, 'orig_bytes' => $origBytes, 'new_bytes' => 0, 'saved_bytes' => 0];
        }

        return [
            'status' => 'optimized',
            'new_url' => $res['url'],
            'orig_bytes' => $origBytes,
            'new_bytes' => $res['new_bytes'],
            'saved_bytes' => max(0, $origBytes - $res['new_bytes']),
        ];
    }

    private static function loadImageResource(string $path, string $mime) {
        switch ($mime) {
            case 'image/jpeg':
            case 'image/jpg':
                return @imagecreatefromjpeg($path);
            case 'image/png':
                $img = @imagecreatefrompng($path);
                if ($img) {
                    imagepalettetotruecolor($img);
                    imagealphablending($img, true);
                    imagesavealpha($img, true);
                }
                return $img;
            case 'image/webp':
                return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false;
            case 'image/gif':
                $img = @imagecreatefromgif($path);
                if ($img) {
                    imagepalettetotruecolor($img);
                }
                return $img;
            default:
                return false;
        }
    }
}
