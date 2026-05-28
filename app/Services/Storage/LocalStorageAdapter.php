<?php

namespace App\Services\Storage;

/**
 * 本地文件系统存储适配器
 * 
 * 实现 StorageInterface 全部方法，含路径穿越防护。
 */
class LocalStorageAdapter implements StorageInterface
{
    private string $root;
    private string $publicUrl;

    public function __construct(?string $root = null, ?string $publicUrl = null)
    {
        $this->root = $root ?? realpath(__DIR__ . '/../../../public');
        $this->publicUrl = $publicUrl ?? '';
    }

    public function put(string $path, string $content): string
    {
        $fullPath = $this->safePath($path, true);
        if (file_put_contents($fullPath, $content) === false) {
            throw new \RuntimeException("Failed to write file: $path");
        }
        return $this->url($path);
    }

    public function putStream(string $path, $stream): string
    {
        $fullPath = $this->safePath($path, true);
        $dest = fopen($fullPath, 'wb');
        if ($dest === false) {
            throw new \RuntimeException("Failed to open file for writing: $path");
        }
        stream_copy_to_stream($stream, $dest);
        fclose($dest);
        return $this->url($path);
    }

    public function putFile(string $path, string $sourcePath): string
    {
        $fullPath = $this->safePath($path, true);
        if (@rename($sourcePath, $fullPath)) {
            return $this->url($path);
        }
        if (!@copy($sourcePath, $fullPath)) {
            throw new \RuntimeException("Failed to write file: $path");
        }
        return $this->url($path);
    }

    public function get(string $path): string|false
    {
        $fullPath = $this->safePath($path);
        if (!file_exists($fullPath)) {
            return false;
        }
        return file_get_contents($fullPath);
    }

    public function delete(string $path): bool
    {
        try {
            $fullPath = $this->safePath($path);
        } catch (\RuntimeException) {
            return false;
        }
        if (file_exists($fullPath)) {
            return unlink($fullPath);
        }
        return true;
    }

    public function exists(string $path): bool
    {
        try {
            $fullPath = $this->safePath($path);
        } catch (\RuntimeException) {
            return false;
        }
        return file_exists($fullPath);
    }

    public function size(string $path): int|false
    {
        try {
            $fullPath = $this->safePath($path);
        } catch (\RuntimeException) {
            return false;
        }
        return file_exists($fullPath) ? filesize($fullPath) : false;
    }

    public function lastModified(string $path): int|false
    {
        try {
            $fullPath = $this->safePath($path);
        } catch (\RuntimeException) {
            return false;
        }
        return file_exists($fullPath) ? filemtime($fullPath) : false;
    }

    public function copy(string $from, string $to): bool
    {
        $srcPath = $this->safePath($from);
        $destPath = $this->safePath($to, true);
        if (!file_exists($srcPath)) {
            return false;
        }
        return copy($srcPath, $destPath);
    }

    public function move(string $from, string $to): bool
    {
        $srcPath = $this->safePath($from);
        $destPath = $this->safePath($to, true);
        if (!file_exists($srcPath)) {
            return false;
        }
        return rename($srcPath, $destPath);
    }

    public function url(string $path): string
    {
        return rtrim($this->publicUrl, '/') . '/' . ltrim($path, '/');
    }

    /**
     * 安全路径解析 — 防止路径穿越
     * 
     * @param bool $ensureDir 是否自动创建父目录
     */
    private function safePath(string $path, bool $ensureDir = false): string
    {
        if (strpos($path, '..') !== false) {
            throw new \RuntimeException("Invalid path: Directory traversal detected");
        }

        $fullPath = $this->root . '/' . ltrim($path, '/');

        if ($ensureDir) {
            $dir = dirname($fullPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }

        // realpath 校验（目录必须在 root 内）
        $checkPath = $ensureDir ? dirname($fullPath) : (file_exists($fullPath) ? $fullPath : dirname($fullPath));
        $realCheck = realpath($checkPath);
        $realRoot = realpath($this->root);

        if ($realCheck === false || $realRoot === false || !str_starts_with($realCheck, $realRoot)) {
            throw new \RuntimeException("Invalid path: Target outside storage root");
        }

        return $fullPath;
    }
}
