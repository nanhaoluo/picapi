<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Logger;
use App\Core\SecurityMiddleware;
use App\Services\CryptoService;

/**
 * Crypto API Controller
 * Handles RSA key exchange and AES session key establishment
 */
class CryptoController extends Controller
{
	public function __construct()
	{
		@ini_set('display_errors', 0);

		if (session_status() === PHP_SESSION_NONE) {
			session_set_cookie_params([
				'lifetime' => 0,
				'path' => '/',
				'domain' => '',
				'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
				'httponly' => true,
				'samesite' => 'Strict'
			]);
			session_start();
		}

		SecurityMiddleware::applySecurityHeaders();

		if (!SecurityMiddleware::validateSession()) {
			$this->json(['error' => '会话已过期，请重新登录'], 401);
			exit;
		}

		if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !SecurityMiddleware::validateCsrfToken()) {
			Logger::warning('CryptoController CSRF验证失败: ' . SecurityMiddleware::getClientIp());
			$this->json(['error' => 'CSRF验证失败'], 403);
			exit;
		}
	}

	/**
	 * Handshake - return server RSA public key
	 */
	public function handshake(): void
	{
		try {
			$publicKey = CryptoService::getPublicKey();
			if ($publicKey === false) {
				Logger::error('CryptoController: failed to get public key');
				$this->json(['error' => '无法获取服务器公钥'], 500);
				return;
			}

			Logger::info('Crypto handshake: ip=' . SecurityMiddleware::getClientIp());
			$this->json(['publicKey' => $publicKey]);
		} catch (\Throwable $e) {
			Logger::error('Crypto handshake failed: ' . $e->getMessage());
			$this->json(['error' => '握手失败'], 500);
		}
	}

	/**
	 * Session - receive encrypted AES key and HMAC key from client
	 */
	public function session(): void
	{
		try {
			$data = json_decode(file_get_contents('php://input'), true);
			if (!is_array($data)) {
				$this->json(['error' => '无效的请求数据'], 400);
				return;
			}

			$encryptedKey = $data['encryptedKey'] ?? '';
			$hmacKeyB64 = $data['hmacKey'] ?? '';

			if (empty($encryptedKey)) {
				$this->json(['error' => '缺少加密密钥'], 400);
				return;
			}

			// Decrypt AES session key using RSA private key
			$aesKey = CryptoService::decryptSessionKey($encryptedKey);
			if ($aesKey === false) {
				Logger::error('CryptoController: failed to decrypt session key');
				$this->json(['error' => '密钥解密失败'], 400);
				return;
			}

			// Store session key and HMAC key in session
			$_SESSION['aes_session_key'] = base64_encode($aesKey);

			if (!empty($hmacKeyB64)) {
				$hmacKeyRaw = base64_decode($hmacKeyB64, true);
				if ($hmacKeyRaw !== false) {
					$_SESSION['hmac_key'] = $hmacKeyB64;
				}
			}

			Logger::info('Crypto session established: ip=' . SecurityMiddleware::getClientIp());
			$this->json(['success' => true]);
		} catch (\Throwable $e) {
			Logger::error('Crypto session failed: ' . $e->getMessage());
			$this->json(['error' => '会话密钥建立失败'], 500);
		}
	}
}
