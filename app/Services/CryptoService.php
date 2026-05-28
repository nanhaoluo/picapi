<?php

namespace App\Services;

use App\Core\Logger;

/**
 * Crypto Service - RSA key pair management and AES-256-GCM encryption
 * Requirements: 12.2, 12.3, 12.4
 */
class CryptoService
{
	const KEY_DIR = __DIR__ . '/../../storage/crypto';
	const PRIVATE_KEY_FILE = 'private.pem';
	const PUBLIC_KEY_FILE = 'public.pem';
	const KEY_BITS = 2048;
	const AES_CIPHER = 'aes-256-gcm';
	const IV_LENGTH = 12;
	const TAG_LENGTH = 16;

	/**
	 * Generate RSA key pair and store to disk
	 */
	public static function generateKeyPair(): bool
	{
		$dir = self::KEY_DIR;
		if (!is_dir($dir)) {
			if (!@mkdir($dir, 0700, true)) {
				Logger::error('加密服务: 创建密钥目录失败');
				return false;
			}
		}

		$config = [
			'private_key_bits' => self::KEY_BITS,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
			'digest_alg' => 'sha256',
		];

		$res = @openssl_pkey_new($config);
		if ($res === false) {
			Logger::error('加密服务: openssl_pkey_new失败: ' . openssl_error_string());
			return false;
		}

		// Export private key
		$privateKey = '';
		if (!openssl_pkey_export($res, $privateKey)) {
			Logger::error('加密服务: 导出私钥失败: ' . openssl_error_string());
			return false;
		}

		// Export public key
		$details = openssl_pkey_get_details($res);
		if ($details === false) {
			Logger::error('加密服务: 获取密钥详情失败');
			return false;
		}
		$publicKey = $details['key'] ?? '';

		// Write keys to files
		$privResult = @file_put_contents($dir . '/' . self::PRIVATE_KEY_FILE, $privateKey);
		if ($privResult === false) {
			Logger::error('加密服务: 写入私钥文件失败');
			return false;
		}
		@chmod($dir . '/' . self::PRIVATE_KEY_FILE, 0600);

		$pubResult = @file_put_contents($dir . '/' . self::PUBLIC_KEY_FILE, $publicKey);
		if ($pubResult === false) {
			Logger::error('加密服务: 写入公钥文件失败');
			return false;
		}

		Logger::info('加密服务: RSA密钥对已生成');
		return true;
	}

	/**
	 * Get RSA public key PEM string
	 * Auto-generates key pair if not exists
	 * @return string|false
	 */
	public static function getPublicKey()
	{
		$pubFile = self::KEY_DIR . '/' . self::PUBLIC_KEY_FILE;

		if (!file_exists($pubFile)) {
			Logger::info('加密服务: 未找到密钥对，正在生成');
			if (!self::generateKeyPair()) {
				return false;
			}
		}

		$key = @file_get_contents($pubFile);
		if ($key === false) {
			Logger::error('加密服务: 读取公钥文件失败');
			return false;
		}

		return $key;
	}

	/**
	 * Decrypt client-sent AES session key using RSA private key (OAEP padding)
	 * @param string $encryptedBase64 Base64-encoded encrypted AES key
	 * @return string|false Raw AES key bytes or false on failure
	 */
	public static function decryptSessionKey(string $encryptedBase64)
	{
		$privFile = self::KEY_DIR . '/' . self::PRIVATE_KEY_FILE;

		if (!file_exists($privFile)) {
			Logger::error('加密服务: 私钥文件不存在');
			return false;
		}

		$privKeyPem = @file_get_contents($privFile);
		if ($privKeyPem === false) {
			Logger::error('加密服务: 读取私钥失败');
			return false;
		}

		$privKey = @openssl_pkey_get_private($privKeyPem);
		if ($privKey === false) {
			Logger::error('加密服务: 私钥无效: ' . openssl_error_string());
			return false;
		}

		$encrypted = base64_decode($encryptedBase64, true);
		if ($encrypted === false) {
			Logger::error('加密服务: 加密会话密钥base64无效');
			return false;
		}

		$decrypted = '';
		$result = self::privateDecryptOaepSha256($encrypted, $decrypted, $privKey);
		if (!$result) {
			Logger::error('加密服务: RSA解密失败: ' . openssl_error_string());
			return false;
		}

		return $decrypted;
	}

	/**
	 * Encrypt response data using AES-256-GCM
	 * @param string $data Plaintext data
	 * @param string $aesKey Raw AES key bytes (32 bytes)
	 * @return array|false {iv, ciphertext, tag} base64-encoded, or false
	 */
	public static function encryptResponse(string $data, string $aesKey)
	{
		if (strlen($aesKey) !== 32) {
			Logger::error('加密服务: AES密钥长度无效: ' . strlen($aesKey));
			return false;
		}

		$iv = openssl_random_pseudo_bytes(self::IV_LENGTH);
		if ($iv === false) {
			Logger::error('加密服务: 生成IV失败');
			return false;
		}

		$tag = '';
		$ciphertext = openssl_encrypt(
			$data,
			self::AES_CIPHER,
			$aesKey,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			'',
			self::TAG_LENGTH
		);

		if ($ciphertext === false) {
			Logger::error('加密服务: AES加密失败: ' . openssl_error_string());
			return false;
		}

		return [
			'encrypted' => true,
			'iv' => base64_encode($iv),
			'ciphertext' => base64_encode($ciphertext),
			'tag' => base64_encode($tag),
		];
	}

	/**
	 * Decrypt request payload using AES-256-GCM
	 * @param array $payload {iv, ciphertext, tag} base64-encoded
	 * @param string $aesKey Raw AES key bytes (32 bytes)
	 * @return string|false Decrypted plaintext or false
	 */
	public static function decryptRequest(array $payload, string $aesKey)
	{
		if (strlen($aesKey) !== 32) {
			Logger::error('加密服务: 解密AES密钥长度无效');
			return false;
		}

		$iv = $payload['iv'] ?? null;
		$ciphertext = $payload['ciphertext'] ?? null;
		$tag = $payload['tag'] ?? null;

		if ($iv === null || $ciphertext === null || $tag === null) {
			Logger::error('加密服务: 载荷缺少加密字段');
			return false;
		}

		$ivRaw = base64_decode($iv, true);
		$ciphertextRaw = base64_decode($ciphertext, true);
		$tagRaw = base64_decode($tag, true);

		if ($ivRaw === false || $ciphertextRaw === false || $tagRaw === false) {
			Logger::error('加密服务: 加密载荷base64无效');
			return false;
		}

		$plaintext = openssl_decrypt(
			$ciphertextRaw,
			self::AES_CIPHER,
			$aesKey,
			OPENSSL_RAW_DATA,
			$ivRaw,
			$tagRaw
		);

		if ($plaintext === false) {
			Logger::error('加密服务: AES解密失败: ' . openssl_error_string());
			return false;
		}

		return $plaintext;
	}

	/**
	 * Rotate RSA key pair
	 * Generates a new key pair, replacing the old one
	 */
	public static function rotateKeys(): bool
	{
		Logger::info('加密服务: 正在轮换RSA密钥对');
		return self::generateKeyPair();
	}
	private static function privateDecryptOaepSha256(string $ciphertext, string &$plaintext, $privateKey): bool
	{
		if (defined('OPENSSL_ALGO_SHA256')) {
			try {
				if (@openssl_private_decrypt($ciphertext, $plaintext, $privateKey, OPENSSL_PKCS1_OAEP_PADDING, OPENSSL_ALGO_SHA256)) {
					return true;
				}
			} catch (\ArgumentCountError $e) {
				// Older PHP/OpenSSL exposes only the four-argument API.
			}
		}

		return @openssl_private_decrypt($ciphertext, $plaintext, $privateKey, OPENSSL_PKCS1_OAEP_PADDING);
	}
}
