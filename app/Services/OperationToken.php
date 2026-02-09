<?php

namespace App\Services;

use App\Core\Logger;

/**
 * RSA 操作令牌服务
 * 为敏感管理员操作（删除/创建/重置密码）提供短期 RSA 密钥对
 * 实现双层加密：RSA公钥加密 + 访问控制SSL令牌加密
 */
class OperationToken
{
	private static ?OperationToken $instance = null;
	private string $storageDir;

	const TOKEN_VALIDITY_SECONDS = 60; // 1 minute
	const RSA_KEY_BITS = 2048;
	const STORAGE_SUBDIR = 'operation_tokens';

	public function __construct()
	{
		$this->storageDir = __DIR__ . '/../../storage/' . self::STORAGE_SUBDIR;
		if (!is_dir($this->storageDir)) {
			$result = @mkdir($this->storageDir, 0755, true);
			if (!$result) {
				Logger::error('Failed to create operation token directory: ' . $this->storageDir);
			}
		}
	}

	public static function getInstance(): self
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * 生成 RSA 操作令牌
	 * @param int $userId 当前操作用户ID
	 * @param string $operation 操作类型 (delete_admin|create_admin|reset_admin_password)
	 * @return array{success: bool, token_id?: string, public_key?: string, expires_at?: int, error?: string}
	 */
	public function generate(int $userId, string $operation): array
	{
		try {
			$this->cleanup();

			// Validate operation type
			$allowedOps = ['delete_admin', 'create_admin', 'reset_admin_password'];
			if (!in_array($operation, $allowedOps, true)) {
				Logger::warning('Invalid operation type for operation token: ' . $operation);
				return ['success' => false, 'error' => '无效的操作类型'];
			}

			// Generate RSA key pair
			$config = [
				'private_key_bits' => self::RSA_KEY_BITS,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			];
			$keyResource = openssl_pkey_new($config);
			if ($keyResource === false) {
				Logger::error('RSA key generation failed: ' . openssl_error_string());
				return ['success' => false, 'error' => 'RSA密钥生成失败'];
			}

			// Export private key
			$privateKeyPem = '';
			$exportResult = openssl_pkey_export($keyResource, $privateKeyPem);
			if (!$exportResult) {
				Logger::error('RSA private key export failed: ' . openssl_error_string());
				return ['success' => false, 'error' => '私钥导出失败'];
			}

			// Export public key
			$details = openssl_pkey_get_details($keyResource);
			if ($details === false) {
				Logger::error('RSA key details extraction failed');
				return ['success' => false, 'error' => '公钥提取失败'];
			}
			$publicKeyPem = $details['key'] ?? '';

			$tokenId = bin2hex(random_bytes(16));
			$now = time();
			$expiresAt = $now + self::TOKEN_VALIDITY_SECONDS;

			// Store private key + metadata server-side
			$tokenData = [
				'id' => $tokenId,
				'user_id' => $userId,
				'operation' => $operation,
				'private_key' => $privateKeyPem,
				'created_at' => $now,
				'expires_at' => $expiresAt,
				'consumed' => false,
			];

			$filePath = $this->tokenFilePath($tokenId);
			$result = @file_put_contents($filePath, json_encode($tokenData), LOCK_EX);
			if ($result === false) {
				Logger::error('Failed to store operation token: ' . $filePath);
				return ['success' => false, 'error' => '令牌存储失败'];
			}
			@chmod($filePath, 0600);

			Logger::info("Operation token generated: id=$tokenId, op=$operation, user=$userId");

			return [
				'success' => true,
				'token_id' => $tokenId,
				'public_key' => $publicKeyPem,
				'expires_at' => $expiresAt,
			];
		} catch (\Throwable $e) {
			Logger::error('Operation token generation error: ' . $e->getMessage());
			return ['success' => false, 'error' => '令牌生成异常'];
		}
	}

	/**
	 * 消费操作令牌并解密数据
	 * @param string $tokenId 令牌ID
	 * @param string $encryptedData Base64编码的RSA加密数据
	 * @param int $userId 当前用户ID（必须匹配）
	 * @param string $operation 操作类型（必须匹配）
	 * @return array{success: bool, data?: string, error?: string}
	 */
	public function consume(string $tokenId, string $encryptedData, int $userId, string $operation): array
	{
		try {
			$safeId = preg_replace('/[^a-f0-9]/i', '', $tokenId);
			if (strlen($safeId) !== 32) {
				return ['success' => false, 'error' => '无效的令牌ID'];
			}

			$filePath = $this->tokenFilePath($safeId);
			if (!file_exists($filePath)) {
				Logger::warning("Operation token not found: $safeId");
				return ['success' => false, 'error' => '操作令牌不存在或已过期'];
			}

			$content = @file_get_contents($filePath);
			if ($content === false) {
				Logger::error("Failed to read operation token: $filePath");
				return ['success' => false, 'error' => '令牌读取失败'];
			}

			$tokenData = json_decode($content, true);
			if (!is_array($tokenData)) {
				@unlink($filePath);
				return ['success' => false, 'error' => '令牌数据损坏'];
			}

			// One-time use: always delete after reading
			@unlink($filePath);

			// Validate expiry
			if (time() > ($tokenData['expires_at'] ?? 0)) {
				Logger::warning("Operation token expired: $safeId");
				return ['success' => false, 'error' => '操作令牌已过期'];
			}

			// Validate consumed flag
			if (!empty($tokenData['consumed'])) {
				Logger::security('operation_token_replay', ['token_id' => $safeId]);
				return ['success' => false, 'error' => '操作令牌已被使用'];
			}

			// Validate user
			if ((int)($tokenData['user_id'] ?? 0) !== $userId) {
				Logger::security('operation_token_user_mismatch', [
					'token_id' => $safeId,
					'expected' => $tokenData['user_id'] ?? 0,
					'actual' => $userId,
				]);
				return ['success' => false, 'error' => '令牌用户不匹配'];
			}

			// Validate operation type
			if (($tokenData['operation'] ?? '') !== $operation) {
				Logger::security('operation_token_op_mismatch', [
					'token_id' => $safeId,
					'expected' => $tokenData['operation'] ?? '',
					'actual' => $operation,
				]);
				return ['success' => false, 'error' => '令牌操作类型不匹配'];
			}

			// RSA decrypt
			$privateKey = $tokenData['private_key'] ?? '';
			if (empty($privateKey)) {
				return ['success' => false, 'error' => '私钥缺失'];
			}

			$ciphertext = base64_decode($encryptedData, true);
			if ($ciphertext === false) {
				return ['success' => false, 'error' => '密文格式无效'];
			}

			$decrypted = '';
			$decryptResult = openssl_private_decrypt($ciphertext, $decrypted, $privateKey, OPENSSL_PKCS1_OAEP_PADDING);
			if (!$decryptResult) {
				Logger::warning('RSA decryption failed: ' . openssl_error_string());
				return ['success' => false, 'error' => 'RSA解密失败'];
			}

			Logger::info("Operation token consumed: id=$safeId, op=$operation");

			return [
				'success' => true,
				'data' => $decrypted,
			];
		} catch (\Throwable $e) {
			Logger::error('Operation token consume error: ' . $e->getMessage());
			return ['success' => false, 'error' => '令牌消费异常'];
		}
	}

	/**
	 * 清理过期的操作令牌
	 */
	private function cleanup(): void
	{
		$files = @glob($this->storageDir . '/*.json');
		if ($files === false) {
			return;
		}
		$now = time();
		foreach ($files as $file) {
			$content = @file_get_contents($file);
			if ($content === false) {
				@unlink($file);
				continue;
			}
			$data = @json_decode($content, true);
			if (!is_array($data) || ($data['expires_at'] ?? 0) < $now) {
				@unlink($file);
			}
		}
	}

	/**
	 * Get token file path
	 */
	private function tokenFilePath(string $tokenId): string
	{
		$safeId = preg_replace('/[^a-f0-9]/i', '', $tokenId);
		return $this->storageDir . '/' . $safeId . '.json';
	}
}
