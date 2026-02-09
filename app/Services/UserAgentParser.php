<?php

namespace App\Services;

use App\Core\Logger;

/**
 * UA 解析服务
 * 从 User-Agent 字符串中提取浏览器、设备类型等信息
 * 覆盖国内外主流浏览器、App 内置浏览器、爬虫等
 */
class UserAgentParser
{
	// 设备类型常量
	const DEVICE_MOBILE = 'mobile';
	const DEVICE_TABLET = 'tablet';
	const DEVICE_DESKTOP = 'desktop';
	const DEVICE_BOT = 'bot';
	const DEVICE_UNKNOWN = 'unknown';

	/**
	 * 解析 User-Agent 字符串
	 *
	 * @param string $ua User-Agent 字符串
	 * @return array{browser: string, device_type: string}
	 */
	public static function parse(string $ua): array
	{
		if (empty($ua)) {
			return [
				'browser' => '未知',
				'device_type' => self::DEVICE_UNKNOWN,
			];
		}

		return [
			'browser' => self::detectBrowser($ua),
			'device_type' => self::detectDeviceType($ua),
		];
	}

	/**
	 * 从 Referer 提取来源域名
	 *
	 * @param string $referer Referer 字符串
	 * @return string 域名或空字符串
	 */
	public static function extractRefererDomain(string $referer): string
	{
		if (empty($referer)) {
			return '';
		}

		$host = @parse_url($referer, PHP_URL_HOST);
		if ($host === null || $host === false) {
			return '';
		}

		// 去掉 www. 前缀
		if (strpos($host, 'www.') === 0) {
			$host = substr($host, 4);
		}

		return strtolower($host);
	}

	/**
	 * 检测浏览器/客户端名称
	 * 优先匹配 App 内置浏览器，再匹配独立浏览器
	 *
	 * @param string $ua User-Agent 字符串
	 * @return string 浏览器名称
	 */
	private static function detectBrowser(string $ua): string
	{
		// 爬虫/机器人优先检测
		$bot = self::detectBot($ua);
		if ($bot !== null) {
			return $bot;
		}

		// App 内置浏览器（国内优先）
		$app = self::detectAppBrowser($ua);
		if ($app !== null) {
			return $app;
		}

		// 独立浏览器
		return self::detectStandaloneBrowser($ua);
	}

	/**
	 * 检测爬虫/机器人
	 *
	 * @param string $ua User-Agent 字符串
	 * @return string|null 爬虫名称或 null
	 */
	private static function detectBot(string $ua): ?string
	{
		// 按匹配关键词 => 显示名称
		$bots = [
			'Googlebot' => 'Googlebot',
			'bingbot' => 'Bingbot',
			'Baiduspider' => '百度蜘蛛',
			'YisouSpider' => '神马蜘蛛',
			'Sogou' => '搜狗蜘蛛',
			'360Spider' => '360蜘蛛',
			'Bytespider' => '字节蜘蛛',
			'DuckDuckBot' => 'DuckDuckBot',
			'Slurp' => 'Yahoo Slurp',
			'facebookexternalhit' => 'Facebook Bot',
			'Twitterbot' => 'Twitter Bot',
			'TelegramBot' => 'Telegram Bot',
			'curl/' => 'cURL',
			'Wget/' => 'Wget',
			'python-requests' => 'Python Requests',
			'Go-http-client' => 'Go HTTP',
			'Java/' => 'Java HTTP',
			'okhttp/' => 'OkHttp',
			'axios/' => 'Axios',
			'node-fetch' => 'Node Fetch',
			'PostmanRuntime' => 'Postman',
		];

		foreach ($bots as $keyword => $name) {
			if (stripos($ua, $keyword) !== false) {
				return $name;
			}
		}

		// 通用爬虫检测
		if (preg_match('/bot|crawler|spider|scraper|headless/i', $ua)) {
			return '爬虫';
		}

		return null;
	}

	/**
	 * 检测 App 内置浏览器
	 *
	 * @param string $ua User-Agent 字符串
	 * @return string|null App 名称或 null
	 */
	private static function detectAppBrowser(string $ua): ?string
	{
		// 顺序很重要：先匹配更具体的标识
		$apps = [
			// 微信生态
			'miniProgram' => '微信小程序',
			'MicroMessenger' => '微信',
			'WeChat' => '微信',
			// QQ 生态
			'QQ/' => 'QQ',
			'MQQBrowser' => 'QQ浏览器',
			// 抖音/TikTok
			'Douyin' => '抖音',
			'BytedanceWebview' => '字节跳动',
			'TikTok' => 'TikTok',
			// 支付宝
			'AlipayClient' => '支付宝',
			'AliApp' => '阿里App',
			// 微博
			'Weibo' => '微博',
			// 钉钉
			'DingTalk' => '钉钉',
			// 百度 App
			'baiduboxapp' => '百度App',
			'swan-baiduboxapp' => '百度小程序',
			// 小红书
			'discover' => '小红书',
			'Redbook' => '小红书',
			// 快手
			'kwai' => '快手',
			// 飞书
			'Lark/' => '飞书',
			'Feishu' => '飞书',
			// 企业微信
			'wxwork' => '企业微信',
			// 淘宝
			'TaobaoClient' => '淘宝',
			// 京东
			'JDApp' => '京东',
			// Telegram
			'Telegram' => 'Telegram',
			// Line
			'Line/' => 'LINE',
			// Instagram
			'Instagram' => 'Instagram',
			// Facebook App
			'FBAN/' => 'Facebook',
			'FBAV/' => 'Facebook',
			// Twitter/X App
			'Twitter' => 'Twitter',
		];

		foreach ($apps as $keyword => $name) {
			if (stripos($ua, $keyword) !== false) {
				return $name;
			}
		}

		return null;
	}

	/**
	 * 检测独立浏览器
	 *
	 * @param string $ua User-Agent 字符串
	 * @return string 浏览器名称
	 */
	private static function detectStandaloneBrowser(string $ua): string
	{
		// 顺序重要：先匹配基于 Chromium 的浏览器，最后匹配 Chrome/Safari
		$browsers = [
			// 国内浏览器
			'UCBrowser' => 'UC浏览器',
			'UBrowser' => 'UC浏览器',
			'HuaweiBrowser' => '华为浏览器',
			'MiuiBrowser' => '小米浏览器',
			'VivoBrowser' => 'vivo浏览器',
			'OppoBrowser' => 'OPPO浏览器',
			'HeyTapBrowser' => 'OPPO浏览器',
			'SamsungBrowser' => '三星浏览器',
			'Quark' => '夸克浏览器',
			'Maxthon' => '傲游浏览器',
			'2345Explorer' => '2345浏览器',
			'LBBROWSER' => '猎豹浏览器',
			'TheWorld' => '世界之窗',
			'Sogou' => '搜狗浏览器',
			'Liebao' => '猎豹浏览器',
			'360SE' => '360安全浏览器',
			'360EE' => '360极速浏览器',
			'QihooBrowser' => '360浏览器',
			// 国际浏览器
			'Edg/' => 'Edge',
			'EdgA/' => 'Edge',
			'EdgiOS/' => 'Edge',
			'OPR/' => 'Opera',
			'Opera' => 'Opera',
			'Vivaldi/' => 'Vivaldi',
			'Brave' => 'Brave',
			'YaBrowser' => 'Yandex',
			'Whale/' => 'Whale',
			'Focus/' => 'Firefox Focus',
			'FxiOS/' => 'Firefox',
			'Firefox/' => 'Firefox',
			'CriOS/' => 'Chrome',
			'Chrome/' => 'Chrome',
			'Safari/' => 'Safari',
		];

		foreach ($browsers as $keyword => $name) {
			if (stripos($ua, $keyword) !== false) {
				return $name;
			}
		}

		return '未知浏览器';
	}

	/**
	 * 检测设备类型
	 *
	 * @param string $ua User-Agent 字符串
	 * @return string 设备类型常量
	 */
	private static function detectDeviceType(string $ua): string
	{
		// 爬虫
		if (preg_match('/bot|crawler|spider|scraper|headless|curl|wget|python|Go-http|PostmanRuntime/i', $ua)) {
			return self::DEVICE_BOT;
		}

		// 平板（iPad 优先于 Mobile 检测）
		if (preg_match('/iPad|tablet|PlayBook|Silk|Kindle/i', $ua)) {
			return self::DEVICE_TABLET;
		}

		// 手机
		if (preg_match('/Mobile|Android|iPhone|iPod|Windows Phone|BlackBerry|Opera Mini|IEMobile/i', $ua)) {
			// Android 平板通常不含 Mobile
			if (stripos($ua, 'Android') !== false && stripos($ua, 'Mobile') === false) {
				return self::DEVICE_TABLET;
			}
			return self::DEVICE_MOBILE;
		}

		// 桌面
		if (preg_match('/Windows NT|Macintosh|Linux x86_64|X11/i', $ua)) {
			return self::DEVICE_DESKTOP;
		}

		return self::DEVICE_UNKNOWN;
	}
}
