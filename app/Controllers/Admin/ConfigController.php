<?php

namespace App\Controllers\Admin;

use App\Core\Logger;
use App\Models\User;

class ConfigController extends BaseController
{
    public function getSiteConfig(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $configFile = __DIR__ . '/../../storage/config.php';
        $config = $this->loadSiteConfig($configFile);

        $this->json([
            'success' => true,
            'title' => $config['title'] ?? 'PicAPI',
            'force_secure' => (bool)($config['force_secure'] ?? false),
            'simple_mode' => (bool)($config['simple_mode'] ?? false),
        ]);
    }

    public function updateSiteConfig(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $data = json_decode(\App\Core\Request::getRawBody(), true);
        if (!is_array($data)) {
            $this->json(['error' => '无效的数据'], 400);
            return;
        }

        $title = $data['title'] ?? null;
        if ($title === null || !is_string($title)) {
            $this->json(['error' => '缺少站点标题'], 400);
            return;
        }

        $title = trim($title);
        $maxTitleLen = 100;
        if (mb_strlen($title) === 0 || mb_strlen($title) > $maxTitleLen) {
            $this->json(['error' => '标题长度需在1-100字符之间'], 400);
            return;
        }

        $title = strip_tags($title);

        $configFile = __DIR__ . '/../../storage/config.php';
        $config = $this->loadSiteConfig($configFile);
        $config['title'] = $title;
        
        if (isset($data['simple_mode'])) {
            $config['simple_mode'] = (bool)$data['simple_mode'];
        }

        if (!$this->saveSiteConfig($configFile, $config)) {
            $this->json(['error' => '配置保存失败'], 500);
            return;
        }

        Logger::info('站点标题已更新: ' . $title);
        $this->json(['success' => true, 'message' => '站点标题已更新']);
    }

    public function getLoadBalancerStatus(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $lb = new \App\Services\LoadBalancerService();
        $this->json(['success' => true, 'data' => $lb->getStatus()]);
    }

    public function refreshLoadBalancerHealth(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $lb = new \App\Services\LoadBalancerService();
        $this->json(['success' => true, 'data' => $lb->refreshHealth()]);
    }

    public function updateLoadBalancerConfig(): void
    {
        if (!User::isSessionAdmin()) {
            $this->json(['error' => '无权操作'], 403);
            return;
        }

        $raw = \App\Core\Request::getRawBody();
        if ($raw === false) {
            $this->json(['error' => '无法读取请求体'], 400);
            return;
        }

        $data = @json_decode($raw, true);
        if (!is_array($data)) {
            $this->json(['error' => '无效的JSON数据'], 400);
            return;
        }

        $enabled = isset($data['enabled']) ? (bool)$data['enabled'] : false;
        $strategy = $data['strategy'] ?? 'weighted-round-robin';
        $validStrategies = ['weighted-round-robin', 'random', 'ip-hash', 'cdn'];
        if (!in_array($strategy, $validStrategies, true)) {
            $this->json(['error' => '无效的策略: ' . $strategy], 400);
            return;
        }

        $nodes = $data['nodes'] ?? [];
        if (!is_array($nodes)) {
            $this->json(['error' => 'nodes 必须是数组'], 400);
            return;
        }

        $maxNodes = 20;
        if (count($nodes) > $maxNodes) {
            $this->json(['error' => '节点数量不能超过' . $maxNodes], 400);
            return;
        }

        $validatedNodes = [];
        $enabledNodes = 0;
        foreach ($nodes as $i => $node) {
            $result = $this->validateNode($node, $i);
            if ($result === null) return; // error already sent
            if ($result['enabled']) $enabledNodes++;
            $validatedNodes[] = $result;
        }

        if ($enabled && $enabledNodes === 0 && count($validatedNodes) > 0) {
            $this->json(['error' => '启用负载均衡需要至少启用一个节点'], 400);
            return;
        }

        $configFile = __DIR__ . '/../../storage/config.php';
        $config = $this->loadSiteConfig($configFile);
        $config['load_balancer'] = [
            'enabled'  => $enabled,
            'strategy' => $strategy,
            'nodes'    => $validatedNodes,
        ];

        $topology = $data['topology'] ?? null;
        if (is_array($topology)) {
            $topoResult = $this->validateTopology($topology);
            if ($topoResult === null) return; // error already sent
            $config['load_balancer']['topology'] = $topoResult;
        }

        if (array_key_exists('force_secure', $data)) {
            $config['force_secure'] = (bool)$data['force_secure'];
        }

        if (!$this->saveSiteConfig($configFile, $config)) {
            $this->json(['error' => '配置保存失败'], 500);
            return;
        }

        $forceSecure = (bool)($config['force_secure'] ?? false);
        Logger::info('负载均衡配置已更新: enabled=' . ($enabled ? 'true' : 'false') . ' strategy=' . $strategy . ' nodes=' . count($validatedNodes) . ' force_secure=' . ($forceSecure ? 'true' : 'false'));
        $this->json(['success' => true, 'message' => '负载均衡配置已更新']);
    }

    private function validateNode($node, int $index): ?array
    {
        if (!is_array($node)) {
            return $this->json(['error' => '节点 #' . ($index + 1) . ' 格式无效'], 400);
            return null;
        }
        $url = trim($node['url'] ?? '');
        if (empty($url) || !preg_match('#^https?://#i', $url)) {
            return $this->json(['error' => '节点 #' . ($index + 1) . ' URL 无效'], 400);
            return null;
        }
        $name = trim($node['name'] ?? '');
        if (empty($name)) $name = 'node-' . ($index + 1);
        if (mb_strlen($name) > 50) {
            return $this->json(['error' => '节点名称不能超过50字符'], 400);
            return null;
        }
        $weight = max(1, min(100, (int)($node['weight'] ?? 1)));
        $enabledFlag = isset($node['enabled']) ? (bool)$node['enabled'] : true;
        $group = trim((string)($node['group'] ?? ''));
        if ($group !== '' && mb_strlen($group) > 50) {
            return $this->json(['error' => '节点分组不能超过50字符'], 400);
            return null;
        }
        return [
            'name'    => strip_tags($name),
            'url'     => rtrim($url, '/'),
            'weight'  => $weight,
            'enabled' => $enabledFlag,
            'group'   => strip_tags($group),
        ];
    }

    private function validateTopology(array $topology): ?array
    {
        $mode = $topology['mode'] ?? 'flat';
        $validModes = ['flat', 'priority'];
        if (!in_array($mode, $validModes, true)) {
            return $this->json(['error' => '无效的拓扑模式'], 400);
            return null;
        }

        $sanitizeGroups = function (array $groups): ?array {
            $result = [];
            foreach ($groups as $g) {
                $g = trim((string)$g);
                if ($g === '') continue;
                if (mb_strlen($g) > 50) return null;
                $result[] = strip_tags($g);
            }
            return array_values(array_unique($result));
        };

        $primaryGroups = $sanitizeGroups($topology['primary_groups'] ?? []);
        if ($primaryGroups === null) {
            return $this->json(['error' => '优先分组名称过长'], 400);
            return null;
        }
        $backupGroups = $sanitizeGroups($topology['backup_groups'] ?? []);
        if ($backupGroups === null) {
            return $this->json(['error' => '备用分组名称过长'], 400);
            return null;
        }

        $attackMigration = (bool)($topology['attack_migration'] ?? false);
        $attackGroup = trim((string)($topology['attack_group'] ?? ''));
        if ($attackGroup !== '' && mb_strlen($attackGroup) > 50) {
            return $this->json(['error' => '攻击迁移分组名称过长'], 400);
            return null;
        }

        return [
            'mode' => $mode,
            'primary_groups' => $primaryGroups,
            'backup_groups' => $backupGroups,
            'attack_migration' => $attackMigration,
            'attack_group' => strip_tags($attackGroup),
            'attack_fail_threshold' => max(1, min(20, (int)($topology['attack_fail_threshold'] ?? 5))),
            'attack_window' => max(30, min(1800, (int)($topology['attack_window'] ?? 120))),
        ];
    }

    private function loadSiteConfig(string $path): array
    {
        if (!file_exists($path)) {
            return ['title' => 'PicAPI'];
        }
        $config = require $path;
        return is_array($config) ? $config : ['title' => 'PicAPI'];
    }

    private function saveSiteConfig(string $path, array $config): bool
    {
        $content = "<?php\nreturn " . var_export($config, true) . ";\n";
        $result = @file_put_contents($path, $content, LOCK_EX);
        if ($result === false) {
            Logger::error('保存站点配置失败: ' . $path);
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return true;
    }
}
