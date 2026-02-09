<?php

namespace App\Services;

use App\Core\Logger;

/**
 * 图片一次性令牌服务
 * 
 * 生成一次性 token 用于安全模式下的图片访问
 * token 使用后立即销毁，防止重放攻击和流量盗刷
 * 使用文件存储，轻量高效，支持自动过期清理
 */
class ImageTokenService
{
	// Token 有效期（秒）
	const TOKEN_TTL = 30;

	// Token 长度（字节，hex 后为双倍长度）
	const TOKEN_BYTES = 16;

	// 清理阈值：目录中文件数超过此值时触发清理
	const CLEANUP_THRESHOLD = 500;

	// 存储目录
	private string $storageDir;

	public function __construct()
	{
		$this->storageDir = __DIR__ . '/../../storage/tokens';
		if (!is_dir($this->storageDir)) {
			$created = @mkdir($this->storageDir, 0755, true);
			if (!$created) {
				Logger::error('无法创建 token 存储目录: ' . $this->storageDir);
			}
		}
	}

	/**
	 * 生成一次性 token 并存储目标 URL
	 *
	 * @param string $targetUrl 目标跳转 URL
	 * @return string|null token 字符串，失败返回 null
	 */
	public function generate(string $targetUrl): ?string
	{
		if (empty($targetUrl)) {
			Logger::error('ImageTokenService::generate 目标URL为空');
			return null;
		}

		try {
			$token = bin2hex(random_bytes(self::TOKEN_BYTES));
		} catch (\Throwable $e) {
			Logger::error('生成随机 token 失败: ' . $e->getMessage());
			return null;
		}

		$data = [
			'url' => $targetUrl,
			'exp' => time() + self::TOKEN_TTL,
			'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
		];

		$filePath = $this->getTokenPath($token);
		$result = @file_put_contents($filePath, json_encode($data));
		if ($result === false) {
			Logger::error('写入 token 文件失败: ' . $filePath);
			return null;
		}

		// 概率性清理过期 token（1% 概率）
		if (mt_rand(1, 100) === 1) {
			$this->cleanup();
		}

		return $token;
	}

	/**
	 * 消费 token：验证有效性，返回目标 URL，并立即销毁
	 *
	 * @param string $token token 字符串
	 * @return string|null 目标 URL，无效/过期/已使用返回 null
	 */
	public function consume(string $token): ?string
	{
		if (empty($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
			return null;
		}

		$filePath = $this->getTokenPath($token);

		if (!file_exists($filePath)) {
			return null;
		}

		// 读取并立即删除（原子性：先读后删）
		$raw = @file_get_contents($filePath);
		$deleted = @unlink($filePath);

		if ($raw === false) {
			Logger::error('读取 token 文件失败: ' . $filePath);
			if (!$deleted) {
				@unlink($filePath);
			}
			return null;
		}

		if (!$deleted) {
			Logger::warning('删除 token 文件失败（可能已被并发消费）: ' . $filePath);
		}

		$data = @json_decode($raw, true);
		if (!is_array($data)) {
			Logger::warning('token 数据格式无效: ' . $token);
			return null;
		}

		// 检查过期
		$exp = $data['exp'] ?? 0;
		if (time() > $exp) {
			return null;
		}

		$url = $data['url'] ?? '';
		if (empty($url)) {
			Logger::warning('token 目标URL为空: ' . $token);
			return null;
		}

		return $url;
	}

	/**
	 * 获取 token 文件路径
	 *
	 * @param string $token token 字符串
	 * @return string 文件路径
	 */
	private function getTokenPath(string $token): string
	{
		return $this->storageDir . '/' . $token . '.tkn';
	}

	/**
	 * 清理过期 token 文件
	 */
	public function cleanup(): void
	{
		$files = @glob($this->storageDir . '/*.tkn');
		if (!is_array($files)) {
			return;
		}

		$now = time();
		$cleaned = 0;

		foreach ($files as $file) {
			$mtime = @filemtime($file);
			if ($mtime === false) {
				continue;
			}

			// 文件修改时间超过 TTL 的两倍，直接删除
			if ($now - $mtime > self::TOKEN_TTL * 2) {
				@unlink($file);
				$cleaned++;
			}
		}

		if ($cleaned > 0) {
			Logger::info("清理过期 token: {$cleaned} 个");
		}
	}
}
