<?php

namespace App\Core;

/**
 * 路由分发器
 *
 * 性能优化（借鉴 FastRoute 思路）：
 * - 静态路由使用哈希表直接匹配（O(1)）
 * - 动态路由按前缀分组，减少无效匹配
 * - 按 HTTP 方法分组，dispatch 时只检查当前方法的路由
 * - 支持 GET / POST / DELETE / PUT / PATCH
 */
class Router
{
	/** 静态路由: method -> path -> callback (O(1) lookup) */
	private array $staticRoutes = [];

	/** 动态路由: method -> prefix -> [{pattern, callback}, ...] */
	private array $dynamicRoutes = [];

	public function get(string $path, $callback): void
	{
		$this->addRoute('GET', $path, $callback);
	}

	public function post(string $path, $callback): void
	{
		$this->addRoute('POST', $path, $callback);
	}

	public function delete(string $path, $callback): void
	{
		$this->addRoute('DELETE', $path, $callback);
	}

	public function put(string $path, $callback): void
	{
		$this->addRoute('PUT', $path, $callback);
	}

	public function patch(string $path, $callback): void
	{
		$this->addRoute('PATCH', $path, $callback);
	}

	private function addRoute(string $method, string $path, $callback): void
	{
		// 静态路由 — 哈希表直接查找
		if (strpos($path, '{') === false) {
			$this->staticRoutes[$method][$path] = $callback;
			return;
		}

		// 动态路由 — 编译正则 + 按前缀分组
		$pattern = '#^' . preg_replace('/\{[a-zA-Z0-9_]+\}/', '([^/]+)', $path) . '$#';

		// 提取静态前缀用于快速过滤（取第一个 { 之前的部分）
		$bracePos = strpos($path, '{');
		$prefix = substr($path, 0, $bracePos);
		// 取前缀的第一段作为分组 key（如 /api/admin → /api）
		$groupKey = $this->extractGroupKey($prefix);

		$this->dynamicRoutes[$method][$groupKey][] = [
			'pattern' => $pattern,
			'callback' => $callback,
			'prefix' => $prefix,
		];
	}

	/**
	 * 提取路由前缀的分组 key
	 * /api/admin/users/ → /api/admin
	 * /u/ → /u
	 * / → /
	 */
	private function extractGroupKey(string $prefix): string
	{
		$prefix = rtrim($prefix, '/');
		if ($prefix === '') return '/';

		// 取前两段路径作为分组 key
		$parts = explode('/', ltrim($prefix, '/'), 3);
		if (count($parts) >= 2) {
			return '/' . $parts[0] . '/' . $parts[1];
		}
		return '/' . $parts[0];
	}

	public function dispatch(): void
	{
		$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
		$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

		if ($uri === false || $uri === null) {
			$uri = '/';
		}

		// 1. 静态路由 O(1) 查找
		$callback = $this->staticRoutes[$method][$uri] ?? null;
		if ($callback !== null) {
			$this->invoke($callback, []);
			return;
		}

		// 2. 动态路由 — 按前缀分组匹配
		$groups = $this->dynamicRoutes[$method] ?? [];

		// 先尝试精确分组匹配
		$groupKey = $this->extractGroupKey($uri);
		if (isset($groups[$groupKey])) {
			$result = $this->matchRoutes($groups[$groupKey], $uri);
			if ($result !== null) {
				$this->invoke($result['callback'], $result['params']);
				return;
			}
		}

		// 再遍历所有分组（处理通配路由如 /{username}）
		foreach ($groups as $key => $routes) {
			if ($key === $groupKey) continue; // 已尝试过
			$result = $this->matchRoutes($routes, $uri);
			if ($result !== null) {
				$this->invoke($result['callback'], $result['params']);
				return;
			}
		}

		Logger::info('404 未找到: ' . $method . ' ' . $uri);
		http_response_code(404);

		if ($this->isJsonRequest()) {
			header('Content-Type: application/json');
			echo json_encode(['status' => 'error', 'message' => '未找到页面']);
		} else {
			$this->renderError(404, '未找到页面');
		}
	}

	/**
	 * 在一组路由中匹配 URI
	 */
	private function matchRoutes(array $routes, string $uri): ?array
	{
		foreach ($routes as $route) {
			// 前缀快速过滤
			if ($route['prefix'] !== '' && strpos($uri, $route['prefix']) !== 0) {
				continue;
			}
			if (preg_match($route['pattern'], $uri, $matches)) {
				array_shift($matches);
				return ['callback' => $route['callback'], 'params' => $matches];
			}
		}
		return null;
	}

	private function isJsonRequest(): bool
	{
		$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
		return strpos($accept, 'application/json') !== false ||
			   strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === 0;
	}

	private function renderError(int $code, string $message): void
	{
		$viewPath = __DIR__ . '/../../app/Views/errors/html/error_general.php';
		if (file_exists($viewPath)) {
			include $viewPath;
		} else {
			echo "Error $code: $message";
		}
	}

	private $container;

	public function __construct(?Container $container = null)
	{
		$this->container = $container;
	}

	/**
	 * Invoke route callback
	 */
	private function invoke($callback, array $params): void
	{
		if (is_array($callback)) {
			$controllerClass = $callback[0];
			$action = $callback[1] ?? null;

			if ($action === null) {
				Logger::error('路由回调缺少 action 方法');
				http_response_code(500);
				return;
			}

			// 使用容器解析控制器
			if ($this->container) {
				try {
					$controller = $this->container->make($controllerClass);
				} catch (\Throwable $e) {
					Logger::error("容器解析控制器失败 $controllerClass: " . $e->getMessage());
					// 回退到手动实例化
					$controller = new $controllerClass();
				}
			} else {
				$controller = new $controllerClass();
			}

			call_user_func_array([$controller, $action], $params);
		} else {
			call_user_func_array($callback, $params);
		}
	}
}
