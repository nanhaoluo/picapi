<?php

namespace App\Services\Storage;

class OSSStorageAdapter implements StorageInterface
{
    private $client;
    private $bucket;
    private $publicUrl;

    public function __construct(array $config)
    {
        $this->bucket = $config['bucket'];
        $this->publicUrl = $config['url'] ?? "https://{$this->bucket}.oss-cn-hangzhou.aliyuncs.com";
        
        if (class_exists('\OSS\OssClient')) {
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
        } else {
            throw new \RuntimeException("OSS SDK not found. Please install aliyuncs/oss-sdk-php.");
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

    public function delete(string $path): bool
    {
        try {
            $this->client->deleteObject($this->bucket, ltrim($path, '/'));
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function url(string $path): string
    {
        return rtrim($this->publicUrl, '/') . '/' . ltrim($path, '/');
    }
}
