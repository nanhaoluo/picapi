<?php

namespace App\Services\Storage;

class COSStorageAdapter implements StorageInterface
{
    private $client;
    private $bucket;
    private $region;
    private $publicUrl;

    public function __construct(array $config)
    {
        $this->bucket = $config['bucket'];
        $this->region = $config['region'];
        $this->publicUrl = $config['url'] ?? "https://{$this->bucket}.cos.{$this->region}.myqcloud.com";
        
        if (class_exists('\Qcloud\Cos\Client')) {
            $className = '\Qcloud\Cos\Client';
            $this->client = new $className([
                'region' => $this->region,
                'schema' => 'https',
                'credentials'=> [
                    'secretId'  => $config['secretId'],
                    'secretKey' => $config['secretKey']
                ]
            ]);
        } else {
            throw new \RuntimeException("COS SDK not found. Please install qcloud/cos-sdk-v5.");
        }
    }

    public function put(string $path, string $content): string
    {
        try {
            $this->client->putObject([
                'Bucket' => $this->bucket,
                'Key' => ltrim($path, '/'),
                'Body' => $content
            ]);
            return $this->url($path);
        } catch (\Exception $e) {
            throw new \RuntimeException("COS Upload Failed: " . $e->getMessage());
        }
    }

    public function delete(string $path): bool
    {
        try {
            $this->client->deleteObject([
                'Bucket' => $this->bucket,
                'Key' => ltrim($path, '/')
            ]);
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
