<?php

namespace App\Services;

/**
 * MIME type detection service
 * Provides robust MIME detection without hard dependency on fileinfo extension
 */
class MimeDetector
{
    /**
     * Detect MIME type of a file
     * 
     * Priority:
     * 1. Magic numbers (fastest, most reliable for images)
     * 2. Fileinfo extension (if available)
     * 3. getimagesize (PHP built-in for images)
     * 4. Provided fallback MIME (e.g. from HTTP headers)
     * 5. File extension mapping (fallback)
     * 
     * @param string $filePath Path to the file
     * @param string|null $originalName Original filename (optional, for extension fallback)
     * @param string|null $fallbackMime Fallback MIME type (optional, checked before extension)
     * @return string MIME type or application/octet-stream
     */
    public static function detect(string $filePath, ?string $originalName = null, ?string $fallbackMime = null): string
    {
        if (!file_exists($filePath)) {
            return 'application/octet-stream';
        }

        // 1. Try Magic Numbers (Fast & Reliable for common images)
        $magicMime = self::detectByMagicNumbers($filePath);
        if ($magicMime) {
            return $magicMime;
        }

        // 2. Try Fileinfo extension if available
        if (class_exists('finfo')) {
            try {
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($filePath);
                if ($mime && $mime !== 'application/octet-stream') {
                    return $mime;
                }
            } catch (\Throwable $e) {
                // Ignore errors
            }
        }

        // 3. Try getimagesize
        $info = @getimagesize($filePath);
        if ($info && isset($info['mime'])) {
            return $info['mime'];
        }

        // 4. Fallback MIME
        if ($fallbackMime) {
            return $fallbackMime;
        }

        // 5. Fallback to extension
        $nameToCheck = $originalName ?: $filePath;
        return self::detectByExtension($nameToCheck);
    }

    /**
     * Detect MIME type by file header (magic numbers)
     */
    private static function detectByMagicNumbers(string $filePath): ?string
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return null;
        }
        
        $header = @fread($handle, 16);
        fclose($handle);
        
        if ($header === false || strlen($header) < 4) {
            return null;
        }
        
        // JPEG: FF D8 FF
        if (substr($header, 0, 3) === "\xFF\xD8\xFF") {
            return 'image/jpeg';
        }
        
        // PNG: 89 50 4E 47
        if (substr($header, 0, 4) === "\x89PNG") {
            return 'image/png';
        }
        
        // GIF: GIF87a or GIF89a
        if (substr($header, 0, 3) === 'GIF') {
            return 'image/gif';
        }
        
        // WebP: RIFF....WEBP
        if (substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Detect MIME type by file extension
     */
    private static function detectByExtension(string $filePath): string
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $map = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            'ico' => 'image/x-icon',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }
}
