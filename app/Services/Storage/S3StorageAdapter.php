<?php

namespace App\Services\Storage;

class S3StorageAdapter implements StorageInterface
{
    private $client;
    private $bucket;
    private $publicUrl;

    public function __construct(array $config)
    {
        $this->bucket = $config['bucket'];
        $this->publicUrl = $config['url'] ?? "https://{$this->bucket}.s3.amazonaws.com";
        
        // Assume AWS SDK is available or use a lightweight S3 client
        if (class_exists('\Aws\S3\S3Client')) {
            $className = '\Aws\S3\S3Client';
            $this->client = new $className([
                'version' => 'latest',
                'region'  => $config['region'],
                'credentials' => [
                    'key'    => $config['key'],
                    'secret' => $config['secret'],
                ],
                'endpoint' => $config['endpoint'] ?? null,
            ]);
        } else {
            throw new \RuntimeException("AWS SDK not found. Please install aws/aws-sdk-php.");
        }
    }

    public function put(string $path, string $content): string
    {
        try {
            $this->client->putObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
                'Body'   => $content,
                'ACL'    => 'public-read',
            ]);
            return $this->url($path);
        } catch (\Exception $e) {
            throw new \RuntimeException("S3 Upload Failed: " . $e->getMessage());
        }
    }

    public function delete(string $path): bool
    {
        try {
            $this->client->deleteObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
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
