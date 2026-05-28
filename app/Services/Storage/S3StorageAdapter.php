<?php

namespace App\Services\Storage;

/**
 * AWS S3 存储适配器（兼容 MinIO 等 S3 协议存储）
 */
class S3StorageAdapter implements StorageInterface
{
    private $client;
    private string $bucket;
    private string $publicUrl;

    public function __construct(array $config)
    {
        $this->bucket = $config['bucket'];
        $this->publicUrl = $config['url'] ?? "https://{$this->bucket}.s3.amazonaws.com";

        if (!class_exists('\Aws\S3\S3Client')) {
            throw new \RuntimeException("AWS SDK not found. Please install aws/aws-sdk-php.");
        }

        $className = '\Aws\S3\S3Client';
        $opts = [
            'version' => 'latest',
            'region'  => $config['region'],
            'credentials' => [
                'key'    => $config['key'],
                'secret' => $config['secret'],
            ],
        ];
        if (!empty($config['endpoint'])) {
            $opts['endpoint'] = $config['endpoint'];
        }
        $this->client = new $className($opts);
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

    public function putStream(string $path, $stream): string
    {
        try {
            $this->client->putObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
                'Body'   => $stream,
                'ACL'    => 'public-read',
            ]);
            return $this->url($path);
        } catch (\Exception $e) {
            throw new \RuntimeException("S3 Stream Upload Failed: " . $e->getMessage());
        }
    }

    public function putFile(string $path, string $sourcePath): string
    {
        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
            throw new \RuntimeException("S3 File Upload Failed: cannot open source file");
        }
        try {
            return $this->putStream($path, $stream);
        } finally {
            fclose($stream);
        }
    }

    public function get(string $path): string|false
    {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
            ]);
            return (string) $result['Body'];
        } catch (\Exception $e) {
            return false;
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
            $result = $this->client->headObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
            ]);
            return (int) ($result['ContentLength'] ?? 0);
        } catch (\Exception $e) {
            return false;
        }
    }

    public function lastModified(string $path): int|false
    {
        try {
            $result = $this->client->headObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
            ]);
            $date = $result['LastModified'] ?? null;
            return $date ? $date->getTimestamp() : false;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function copy(string $from, string $to): bool
    {
        try {
            $this->client->copyObject([
                'Bucket'     => $this->bucket,
                'Key'        => ltrim($to, '/'),
                'CopySource' => $this->bucket . '/' . ltrim($from, '/'),
                'ACL'        => 'public-read',
            ]);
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
