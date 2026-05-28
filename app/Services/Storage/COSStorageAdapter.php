<?php

namespace App\Services\Storage;

/**
 * 腾讯云 COS 存储适配器
 */
class COSStorageAdapter implements StorageInterface
{
    private $client;
    private string $bucket;
    private string $region;
    private string $publicUrl;

    public function __construct(array $config)
    {
        $this->bucket = $config['bucket'];
        $this->region = $config['region'];
        $this->publicUrl = $config['url'] ?? "https://{$this->bucket}.cos.{$this->region}.myqcloud.com";

        if (!class_exists('\Qcloud\Cos\Client')) {
            throw new \RuntimeException("COS SDK not found. Please install qcloud/cos-sdk-v5.");
        }

        $className = '\Qcloud\Cos\Client';
        $this->client = new $className([
            'region' => $this->region,
            'schema' => 'https',
            'credentials' => [
                'secretId'  => $config['secretId'],
                'secretKey' => $config['secretKey'],
            ],
        ]);
    }

    public function put(string $path, string $content): string
    {
        try {
            $this->client->putObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
                'Body'   => $content,
            ]);
            return $this->url($path);
        } catch (\Exception $e) {
            throw new \RuntimeException("COS Upload Failed: " . $e->getMessage());
        }
    }

    public function putStream(string $path, $stream): string
    {
        try {
            $this->client->putObject([
                'Bucket' => $this->bucket,
                'Key'    => ltrim($path, '/'),
                'Body'   => $stream,
            ]);
            return $this->url($path);
        } catch (\Exception $e) {
            throw new \RuntimeException("COS Stream Upload Failed: " . $e->getMessage());
        }
    }

    public function putFile(string $path, string $sourcePath): string
    {
        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
            throw new \RuntimeException("COS File Upload Failed: cannot open source file");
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
            return $date ? strtotime($date) : false;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function copy(string $from, string $to): bool
    {
        try {
            $this->client->copy(
                $this->bucket,
                ltrim($to, '/'),
                ['Bucket' => $this->bucket, 'Key' => ltrim($from, '/'), 'Region' => $this->region]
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
