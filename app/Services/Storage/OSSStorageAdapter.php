<?php

namespace App\Services\Storage;

/**
 * 阿里云 OSS 存储适配器
 */
class OSSStorageAdapter implements StorageInterface
{
    private $client;
    private string $bucket;
    private string $publicUrl;

    public function __construct(array $config)
    {
        $this->bucket = $config['bucket'];
        $this->publicUrl = $config['url'] ?? "https://{$this->bucket}.oss-cn-hangzhou.aliyuncs.com";

        if (!class_exists('\OSS\OssClient')) {
            throw new \RuntimeException("OSS SDK not found. Please install aliyuncs/oss-sdk-php.");
        }

        try {
            $className = '\OSS\OssClient';
            $this->client = new $className(
                $config['key'],
                $config['secret'],
                $config['endpoint']
            );
        } catch (\Exception $e) {
            throw new \RuntimeException("OSS Init Failed: " . $e->getMessage());
        }
    }

    public function put(string $path, string $content): string
    {
        try {
            $this->client->putObject($this->bucket, ltrim($path, '/'), $content);
            return $this->url($path);
        } catch (\Exception $e) {
            throw new \RuntimeException("OSS Upload Failed: " . $e->getMessage());
        }
    }

    public function putStream(string $path, $stream): string
    {
        $content = stream_get_contents($stream);
        return $this->put($path, $content);
    }

    public function get(string $path): string|false
    {
        try {
            return $this->client->getObject($this->bucket, ltrim($path, '/'));
        } catch (\Exception $e) {
            return false;
        }
    }

    public function delete(string $path): bool
    {
        try {
            $this->client->deleteObject($this->bucket, ltrim($path, '/'));
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function exists(string $path): bool
    {
        try {
            return $this->client->doesObjectExist($this->bucket, ltrim($path, '/'));
        } catch (\Exception $e) {
            return false;
        }
    }

    public function size(string $path): int|false
    {
        try {
            $meta = $this->client->getObjectMeta($this->bucket, ltrim($path, '/'));
            return (int) ($meta['content-length'] ?? 0);
        } catch (\Exception $e) {
            return false;
        }
    }

    public function lastModified(string $path): int|false
    {
        try {
            $meta = $this->client->getObjectMeta($this->bucket, ltrim($path, '/'));
            $date = $meta['last-modified'] ?? null;
            return $date ? strtotime($date) : false;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function copy(string $from, string $to): bool
    {
        try {
            $this->client->copyObject(
                $this->bucket, ltrim($from, '/'),
                $this->bucket, ltrim($to, '/')
            );
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function move(string $from, string $to): bool
    {
        if ($this->copy($from, $to)) {
            return $this->delete($from);
        }
        return false;
    }

    public function url(string $path): string
    {
        return rtrim($this->publicUrl, '/') . '/' . ltrim($path, '/');
    }
}
