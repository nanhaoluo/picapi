<?php

namespace App\Core;

class Queue
{
    private $name;
    private $baseDir;

    public function __construct($name = 'default')
    {
        $this->name = preg_replace('/[^a-zA-Z0-9_\-]/', '', $name) ?: 'default';
        $this->baseDir = __DIR__ . '/../../storage/queue/' . $this->name;
        if (!is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0755, true);
        }
    }

    private function jobPath($id)
    {
        return $this->baseDir . DIRECTORY_SEPARATOR . $id . '.json';
    }

    // 已报告写入失败的文件（避免重复刷日志）
    private static array $writeFailedFiles = [];

    /**
     * 安全写入任务文件，写入失败只记录一次日志
     *
     * @param string $file 文件路径
     * @param string $json JSON 内容
     * @return bool 是否写入成功
     */
    private function safeWriteJob(string $file, string $json): bool
    {
        $result = @file_put_contents($file, $json, LOCK_EX);
        if ($result === false) {
            if (!isset(self::$writeFailedFiles[$file])) {
                self::$writeFailedFiles[$file] = true;
                Logger::error('队列任务文件写入失败（权限问题）: ' . $file);
            }
            return false;
        }
        return true;
    }

    private function newId()
    {
        return dechex(time()) . bin2hex(random_bytes(6));
    }

    /**
     * 推送任务到队列
     * 
     * @param mixed $payload 任务数据
     * @return string 任务ID
     */
    public function push($payload): string
    {
        $id = $this->newId();
        $job = [
            'id' => $id,
            'status' => 'queued',
            'created_at' => time(),
            'updated_at' => time(),
            'attempts' => 0,
            'payload' => $payload,
        ];
        
        $json = json_encode($job);
        if ($json === false) {
            Logger::error("Failed to encode job to JSON");
            return $id;
        }
        
        $result = @file_put_contents($this->jobPath($id), $json, LOCK_EX);
        if ($result === false) {
            Logger::error("Failed to write job file: " . $this->jobPath($id));
        }
        
        return $id;
    }

    /**
     * 获取任务信息
     * 
     * @param string $id 任务ID
     * @return array|null 任务数据
     */
    public function get(string $id): ?array
    {
        $p = $this->jobPath($id);
        if (!file_exists($p)) {
            return null;
        }
        
        $raw = @file_get_contents($p);
        if ($raw === false) {
            Logger::error("Failed to read job file: $p");
            return null;
        }
        
        $data = @json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * 更新任务信息
     * 
     * @param string $id 任务ID
     * @param array $data 更新数据
     * @return array 更新后的任务数据
     */
    public function update(string $id, array $data): array
    {
        $cur = $this->get($id) ?: [];
        $cur = array_merge($cur, $data);
        $cur['updated_at'] = time();
        
        $json = json_encode($cur);
        if ($json === false) {
            Logger::error("Failed to encode job update to JSON");
            return $cur;
        }
        
        $result = @file_put_contents($this->jobPath($id), $json, LOCK_EX);
        if ($result === false) {
            if (!isset(self::$writeFailedFiles[$this->jobPath($id)])) {
                self::$writeFailedFiles[$this->jobPath($id)] = true;
                Logger::error('Failed to write job update: ' . $this->jobPath($id));
            }
        }
        
        return $cur;
    }

    /**
     * 认领一个待处理任务
     * 
     * @param string|null $workerId 工作进程ID
     * @return array|null 任务数据
     */
    public function claim(?string $workerId = null): ?array
    {
        $list = @glob($this->baseDir . DIRECTORY_SEPARATOR . '*.json');
        if ($list === false) {
            Logger::warning("Failed to glob queue directory: {$this->baseDir}");
            return null;
        }
        
        sort($list);
        $now = time();
        $staleSeconds = 1800;
        
        foreach ($list as $file) {
            $raw = @file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            
            // 跳过不可写的文件，避免反复报错
            if (!is_writable($file)) {
                if (!isset(self::$writeFailedFiles[$file])) {
                    self::$writeFailedFiles[$file] = true;
                    Logger::warning('队列任务文件不可写，跳过: ' . $file);
                }
                continue;
            }
            
            $job = @json_decode($raw, true);
            if (!is_array($job)) {
                continue;
            }
            
            $status = $job['status'] ?? '';
            $availableAt = (int)($job['available_at'] ?? 0);
            
            if ($availableAt && $availableAt > $now) {
                continue;
            }
            
            $maxAttempts = (int)($job['max_attempts'] ?? 3);
            
            if ($status === 'queued' && $maxAttempts > 0 && ((int)($job['attempts'] ?? 0)) >= $maxAttempts) {
                $job['status'] = 'failed';
                $job['error'] = 'retries_exhausted';
                $job['failed_at'] = $now;
                $job['updated_at'] = $now;
                $this->safeWriteJob($file, json_encode($job));
                continue;
            }
            
            if ($status === 'processing') {
                $claimedAt = $job['claimed_at'] ?? 0;
                if (!$claimedAt || ($now - $claimedAt) > $staleSeconds) {
                    $attempts = (int)($job['attempts'] ?? 0);
                    if ($maxAttempts > 0 && $attempts >= $maxAttempts) {
                        $job['status'] = 'failed';
                        $job['error'] = 'timeout';
                        $job['failed_at'] = $now;
                        $job['updated_at'] = $now;
                        $this->safeWriteJob($file, json_encode($job));
                        continue;
                    }
                    $delay = min(300, (int)(pow(2, max(0, $attempts)) * 5));
                    $job['status'] = 'queued';
                    $job['available_at'] = $now + $delay;
                    $job['updated_at'] = $now;
                    $this->safeWriteJob($file, json_encode($job));
                    continue;
                }
            }
            
            if ($job['status'] !== 'queued') {
                continue;
            }
            
            $availableAt = (int)($job['available_at'] ?? 0);
            if ($availableAt && $availableAt > $now) {
                continue;
            }
            
            $job['status'] = 'processing';
            $job['worker_id'] = $workerId ?: ('w_' . dechex(time()));
            $job['claimed_at'] = $now;
            $job['attempts'] = ($job['attempts'] ?? 0) + 1;
            $job['updated_at'] = $now;
            $this->safeWriteJob($file, json_encode($job));
            
            return $job;
        }
        
        return null;
    }

    public function complete($id, $result = null)
    {
        return $this->update($id, ['status' => 'done', 'result' => $result, 'finished_at' => time()]);
    }

    public function fail($id, $error)
    {
        return $this->update($id, ['status' => 'failed', 'error' => $error, 'failed_at' => time()]);
    }
}
