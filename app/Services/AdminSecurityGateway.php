<?php

namespace App\Services;

use App\Core\Logger;
use App\Core\Request;
use App\Core\SecurityMiddleware;

/**
 * Reusable verifier for protected admin security-panel requests.
 */
class AdminSecurityGateway
{
    public function verifySignedRequest(bool $requireEncryptedPayload = true, bool $requireDeviceSignature = true): array
    {
        $errors = [];

        if (!SecurityMiddleware::validateTimestamp()) {
            $errors[] = 'timestamp_invalid';
        }

        if (!$this->validateHmacSignature()) {
            $errors[] = 'hmac_invalid';
        }

        if (!SecurityMiddleware::validateSessionFingerprint()) {
            $errors[] = 'fingerprint_invalid';
        }

        if ($requireEncryptedPayload && ($_SERVER['HTTP_X_CLIENT_ENCRYPTED'] ?? '0') !== '1') {
            $errors[] = 'payload_not_encrypted';
        }

        if ($requireDeviceSignature && !$this->validateDeviceSignature()) {
            $errors[] = 'device_signature_invalid';
        }

        if ($errors !== []) {
            Logger::security('admin_security_gateway_rejected', [
                'errors' => $errors,
                'uri' => $_SERVER['REQUEST_URI'] ?? '',
                'ip' => SecurityMiddleware::getClientIp(),
            ]);
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    public function clientFingerprintFromHeader(): string
    {
        $fingerprint = (string)($_SERVER['HTTP_X_SESSION_FINGERPRINT'] ?? '');
        return preg_match('/^[a-f0-9]{64}$/i', $fingerprint) ? strtolower($fingerprint) : '';
    }

    private function validateHmacSignature(): bool
    {
        $signature = (string)($_SERVER['HTTP_X_REQUEST_SIGNATURE'] ?? '');
        $timestamp = (string)($_SERVER['HTTP_X_REQUEST_TIMESTAMP'] ?? '');
        if ($signature === '' || $timestamp === '') {
            return false;
        }

        $hmacKeyB64 = (string)($_SESSION['hmac_key'] ?? '');
        $hmacKey = base64_decode($hmacKeyB64, true);
        if ($hmacKey === false || strlen($hmacKey) < 32) {
            return false;
        }

        $url = (string)($_SERVER['REQUEST_URI'] ?? '');
        $body = Request::getRawBody();
        $expected = hash_hmac('sha256', $url . $timestamp . $body, $hmacKey);

        return hash_equals($expected, $signature);
    }

    private function validateDeviceSignature(): bool
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $deviceId = (string)($_SERVER['HTTP_X_DEVICE_ID'] ?? '');
        $signature = (string)($_SERVER['HTTP_X_DEVICE_SIGNATURE'] ?? '');
        $timestamp = (string)($_SERVER['HTTP_X_REQUEST_TIMESTAMP'] ?? '');
        if ($userId <= 0 || $deviceId === '' || $signature === '' || $timestamp === '') {
            return false;
        }

        $message = $this->deviceSignatureMessage($deviceId, $timestamp, Request::getRawBody());
        return (new AdminDeviceCertificate())->verify($userId, $deviceId, $message, $signature);
    }

    public function deviceSignatureMessage(string $deviceId, string $timestamp, string $body): string
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'POST') . "\n"
            . ($_SERVER['REQUEST_URI'] ?? '') . "\n"
            . $timestamp . "\n"
            . $deviceId . "\n"
            . hash('sha256', $body);
    }
}
