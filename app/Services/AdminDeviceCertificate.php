<?php

namespace App\Services;

use App\Core\Logger;

/**
 * Per-device public-key registry for admin security requests.
 */
class AdminDeviceCertificate
{
    private string $storageDir;

    public function __construct(?string $storageDir = null)
    {
        $this->storageDir = $storageDir ?: __DIR__ . '/../../storage/device_certs';
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0700, true);
        }
    }

    public function register(int $userId, array $cert): bool
    {
        $deviceId = $this->sanitizeDeviceId((string)($cert['device_id'] ?? ''));
        $publicKey = (string)($cert['public_key'] ?? '');
        $algorithm = (string)($cert['algorithm'] ?? 'ECDSA-P256-SHA256');

        if ($userId <= 0 || $deviceId === '' || !$this->isValidPublicKey($publicKey)) {
            return false;
        }

        $record = [
            'user_id' => $userId,
            'device_id' => $deviceId,
            'public_key' => $publicKey,
            'algorithm' => $algorithm,
            'created_at' => time(),
            'updated_at' => time(),
        ];

        $file = $this->filePath($userId, $deviceId);
        $result = @file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        if ($result === false) {
            Logger::error('Register admin device certificate failed: ' . $file);
            return false;
        }
        @chmod($file, 0600);
        return true;
    }

    public function verify(int $userId, string $deviceId, string $message, string $signatureB64): bool
    {
        $deviceId = $this->sanitizeDeviceId($deviceId);
        if ($userId <= 0 || $deviceId === '' || $signatureB64 === '') {
            return false;
        }

        $record = $this->load($userId, $deviceId);
        if ($record === null) {
            return false;
        }

        $signature = base64_decode($signatureB64, true);
        if ($signature === false) {
            return false;
        }

        $derSignature = $this->rawEcdsaToDer($signature);
        $publicKey = openssl_pkey_get_public((string)$record['public_key']);
        if ($publicKey === false) {
            return false;
        }

        return openssl_verify($message, $derSignature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    public function load(int $userId, string $deviceId): ?array
    {
        $file = $this->filePath($userId, $this->sanitizeDeviceId($deviceId));
        if (!file_exists($file)) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    private function isValidPublicKey(string $publicKey): bool
    {
        if (strlen($publicKey) > 2048 || strpos($publicKey, 'BEGIN PUBLIC KEY') === false) {
            return false;
        }
        return openssl_pkey_get_public($publicKey) !== false;
    }

    private function filePath(int $userId, string $deviceId): string
    {
        return $this->storageDir . '/' . $userId . '_' . $deviceId . '.json';
    }

    private function sanitizeDeviceId(string $deviceId): string
    {
        return preg_match('/^[a-f0-9]{64}$/i', $deviceId) ? strtolower($deviceId) : '';
    }

    private function rawEcdsaToDer(string $signature): string
    {
        if (strlen($signature) !== 64) {
            return $signature;
        }

        $r = $this->derInteger(substr($signature, 0, 32));
        $s = $this->derInteger(substr($signature, 32, 32));
        $seq = $r . $s;

        return "\x30" . $this->derLength(strlen($seq)) . $seq;
    }

    private function derInteger(string $value): string
    {
        $value = ltrim($value, "\x00");
        if ($value === '') {
            $value = "\x00";
        }
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }
        return "\x02" . $this->derLength(strlen($value)) . $value;
    }

    private function derLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xff) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
