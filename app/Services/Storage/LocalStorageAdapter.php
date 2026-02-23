<?php

namespace App\Services\Storage;

class LocalStorageAdapter implements StorageInterface
{
    private $root;
    private $publicUrl;

    public function __construct(string $root = null, string $publicUrl = null)
    {
        // Default to public directory
        $this->root = $root ?? realpath(__DIR__ . '/../../../public');
        $this->publicUrl = $publicUrl ?? '';
    }

    public function put(string $path, string $content): string
    {
        // Prevent path traversal
        if (strpos($path, '..') !== false) {
            throw new \RuntimeException("Invalid path: Directory traversal detected");
        }

        $fullPath = $this->root . '/' . ltrim($path, '/');
        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        
        // Final safety check using realpath on the directory
        $realDir = realpath($dir);
        $realRoot = realpath($this->root);
        
        if ($realDir === false || $realRoot === false || !str_starts_with($realDir, $realRoot)) {
             throw new \RuntimeException("Invalid path: Target directory outside storage root");
        }
        
        if (file_put_contents($fullPath, $content) === false) {
            throw new \RuntimeException("Failed to write file to storage: $path");
        }
        
        return $this->url($path);
    }

    public function delete(string $path): bool
    {
        $fullPath = $this->root . '/' . ltrim($path, '/');
        if (file_exists($fullPath)) {
            $realPath = realpath($fullPath);
            $realRoot = realpath($this->root);
            
            if ($realPath === false || $realRoot === false || !str_starts_with($realPath, $realRoot)) {
                return false;
            }
            return unlink($fullPath);
        }
        return true;
    }

    public function url(string $path): string
    {
        return rtrim($this->publicUrl, '/') . '/' . ltrim($path, '/');
    }
}
