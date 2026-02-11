<?php

namespace App\Models;

use App\Core\Model;
use App\Core\Logger;
use PDO;

class ApiAccessLog extends Model
{
	// 批量插入阈值
	const FLUSH_THRESHOLD = 1;

	// 表结构检查标志（每次请求只检查一次）
	private static bool $tableChecked = false;

	public function __construct()
	{
		parent::__construct();
		if (!self::$tableChecked) {
			self::$tableChecked = true;
			\App\Core\Database::getInstance()->ensureAccessLogsTable();
		}
	}

	/**
	 * 记录一次API访问
	 *
	 * @param int $userId 分类用户ID
	 * @param string $endpoint 访问端点(random/adaptive)
	 * @param string $ip 客户端IP
	 * @param string $ua User-Agent
	 * @param string $referer Referer
	 * @param string $imageType 图片类型(pc/mobile)
	 * @param string|null $imageHash 命中的图片哈希
	 * @return bool
	 */
	public function record(
		int $userId,
		string $endpoint,
		string $ip,
		string $ua,
		string $referer,
		string $imageType,
		?string $imageHash
	): bool {
		try {
			// 解析 UA 和 Referer
			$parsed = \App\Services\UserAgentParser::parse($ua);
			$browser = $parsed['browser'] ?? '未知';
			$deviceType = $parsed['device_type'] ?? 'unknown';
			$refererDomain = \App\Services\UserAgentParser::extractRefererDomain($referer);

			$sql = 'INSERT INTO api_access_logs
				(user_id, endpoint, ip, ua, referer, browser, device_type, referer_domain, image_type, image_hash, created_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())';
			$stmt = $this->db->prepare($sql);
			return $stmt->execute([
				$userId,
				$endpoint,
				$ip,
				mb_substr($ua, 0, 512),
				mb_substr($referer, 0, 1024),
				mb_substr($browser, 0, 64),
				mb_substr($deviceType, 0, 16),
				mb_substr($refererDomain, 0, 255),
				$imageType,
				$imageHash
			]);
		} catch (\PDOException $e) {
			Logger::error('记录访问日志失败: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * 获取访问统计摘要
	 *
	 * @param int|null $userId 用户ID(null=全部)
	 * @param string $period 时间范围(today/week/month/all)
	 * @return array
	 */
	public function getSummary(?int $userId = null, string $period = 'today'): array
	{
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT
				COUNT(*) AS total_requests,
				COUNT(DISTINCT ip) AS unique_ips,
				COUNT(DISTINCT image_hash) AS unique_images
				FROM api_access_logs WHERE 1=1 $where";

			$stmt = $this->db->prepare($sql);
			$stmt->execute($params);
			$row = $stmt->fetch();

			return [
				'total_requests' => (int)($row['total_requests'] ?? 0),
				'unique_ips' => (int)($row['unique_ips'] ?? 0),
				'unique_images' => (int)($row['unique_images'] ?? 0),
			];
		} catch (\PDOException $e) {
			Logger::error('获取访问摘要失败: ' . $e->getMessage());
			return ['total_requests' => 0, 'unique_ips' => 0, 'unique_images' => 0];
		}
	}

	/**
	 * 获取按端点分组的统计
	 *
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @return array
	 */
	public function getByEndpoint(?int $userId = null, string $period = 'today'): array
	{
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT endpoint, COUNT(*) AS cnt
				FROM api_access_logs WHERE 1=1 $where
				GROUP BY endpoint ORDER BY cnt DESC";

			$stmt = $this->db->prepare($sql);
			$stmt->execute($params);
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取端点统计失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 获取访问日志列表（分页）
	 *
	 * @param int $limit 每页数量
	 * @param int $offset 偏移
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @return array
	 */
	public function getList(
		int $limit = 50,
		int $offset = 0,
		?int $userId = null,
		string $period = 'today'
	): array {
		try {
			$where = $this->buildPeriodWhere($period, 'a');
			$params = [];

			if ($userId !== null) {
				$where .= ' AND a.user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT a.*, u.username
				FROM api_access_logs a
				LEFT JOIN users u ON a.user_id = u.id
				WHERE 1=1 $where
				ORDER BY a.created_at DESC
				LIMIT ? OFFSET ?";

			$stmt = $this->db->prepare($sql);
			$idx = 1;
			foreach ($params as $p) {
				$stmt->bindValue($idx++, $p);
			}
			$stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
			$stmt->bindValue($idx++, $offset, PDO::PARAM_INT);
			$stmt->execute();
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取访问日志列表失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 统计日志总数
	 *
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @return int
	 */
	public function countList(?int $userId = null, string $period = 'today'): int
	{
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT COUNT(*) FROM api_access_logs WHERE 1=1 $where";
			$stmt = $this->db->prepare($sql);
			$stmt->execute($params);
			return (int)$stmt->fetchColumn();
		} catch (\PDOException $e) {
			Logger::error('统计访问日志失败: ' . $e->getMessage());
			return 0;
		}
	}

	/**
	 * 获取每日趋势数据
	 *
	 * @param int|null $userId 用户ID
	 * @param int $days 天数
	 * @return array
	 */
	public function getDailyTrend(?int $userId = null, int $days = 7): array
	{
		try {
			$params = [];
			$userWhere = '';

			if ($userId !== null) {
				$userWhere = ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT DATE(created_at) AS date, COUNT(*) AS cnt
				FROM api_access_logs
				WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY) $userWhere
				GROUP BY DATE(created_at)
				ORDER BY date ASC";

			$stmt = $this->db->prepare($sql);
			$stmt->bindValue(1, $days, PDO::PARAM_INT);
			$idx = 2;
			foreach ($params as $p) {
				$stmt->bindValue($idx++, $p);
			}
			$stmt->execute();
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取每日趋势失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 获取热门IP列表
	 *
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @param int $limit 数量
	 * @return array
	 */
	public function getTopIPs(
		?int $userId = null,
		string $period = 'today',
		int $limit = 20
	): array {
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT ip, COUNT(*) AS cnt, MAX(ua) AS last_ua, MAX(browser) AS last_browser
				FROM api_access_logs WHERE 1=1 $where
				GROUP BY ip ORDER BY cnt DESC LIMIT ?";

			$stmt = $this->db->prepare($sql);
			$idx = 1;
			foreach ($params as $p) {
				$stmt->bindValue($idx++, $p);
			}
			$stmt->bindValue($idx, $limit, PDO::PARAM_INT);
			$stmt->execute();
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取热门IP失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 获取浏览器/客户端分布统计
	 *
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @param int $limit 数量
	 * @return array
	 */
	public function getTopBrowsers(
		?int $userId = null,
		string $period = 'today',
		int $limit = 20
	): array {
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT browser, COUNT(*) AS cnt
				FROM api_access_logs WHERE 1=1 AND browser != '' $where
				GROUP BY browser ORDER BY cnt DESC LIMIT ?";

			$stmt = $this->db->prepare($sql);
			$idx = 1;
			foreach ($params as $p) {
				$stmt->bindValue($idx++, $p);
			}
			$stmt->bindValue($idx, $limit, PDO::PARAM_INT);
			$stmt->execute();
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取浏览器统计失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 获取设备类型分布统计
	 *
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @return array
	 */
	public function getDeviceStats(
		?int $userId = null,
		string $period = 'today'
	): array {
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT device_type AS device, COUNT(*) AS cnt
				FROM api_access_logs WHERE 1=1 AND device_type != '' $where
				GROUP BY device_type ORDER BY cnt DESC";

			$stmt = $this->db->prepare($sql);
			$stmt->execute($params);
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取设备统计失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 获取来源域名分布统计
	 *
	 * @param int|null $userId 用户ID
	 * @param string $period 时间范围
	 * @param int $limit 数量
	 * @return array
	 */
	public function getTopReferers(
		?int $userId = null,
		string $period = 'today',
		int $limit = 20
	): array {
		try {
			$where = $this->buildPeriodWhere($period);
			$params = [];

			if ($userId !== null) {
				$where .= ' AND user_id = ?';
				$params[] = $userId;
			}

			$sql = "SELECT referer_domain AS referer, COUNT(*) AS cnt
				FROM api_access_logs WHERE 1=1 AND referer_domain != '' $where
				GROUP BY referer_domain ORDER BY cnt DESC LIMIT ?";

			$stmt = $this->db->prepare($sql);
			$idx = 1;
			foreach ($params as $p) {
				$stmt->bindValue($idx++, $p);
			}
			$stmt->bindValue($idx, $limit, PDO::PARAM_INT);
			$stmt->execute();
			return $stmt->fetchAll();
		} catch (\PDOException $e) {
			Logger::error('获取来源域名统计失败: ' . $e->getMessage());
			return [];
		}
	}

	/**
	 * 清理过期日志
	 *
	 * @param int $retainDays 保留天数
	 * @return int 删除行数
	 */
	public function cleanup(int $retainDays = 30): int
	{
		try {
			$sql = 'DELETE FROM api_access_logs
				WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)';
			$stmt = $this->db->prepare($sql);
			$stmt->bindValue(1, $retainDays, PDO::PARAM_INT);
			$stmt->execute();
			$count = $stmt->rowCount();
			if ($count > 0) {
				Logger::info("清理过期访问日志: {$count} 条");
			}
			return $count;
		} catch (\PDOException $e) {
			Logger::error('清理访问日志失败: ' . $e->getMessage());
			return 0;
		}
	}

	/**
	 * 构建时间范围WHERE子句
	 *
	 * @param string $period 时间范围
	 * @param string $tableAlias 表别名前缀（用于JOIN查询消除歧义）
	 * @return string SQL WHERE片段
	 */
	private function buildPeriodWhere(string $period, string $tableAlias = ''): string
	{
		$col = $tableAlias !== '' ? $tableAlias . '.created_at' : 'created_at';
		switch ($period) {
			case 'today':
				return " AND DATE($col) = CURDATE()";
			case 'yesterday':
				return " AND DATE($col) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
			case 'week':
				return " AND $col >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
			case 'month':
				return " AND $col >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
			case 'all':
				return '';
			default:
				return " AND DATE($col) = CURDATE()";
		}
	}
}
