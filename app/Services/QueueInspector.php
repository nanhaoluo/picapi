<?php

namespace App\Services;

use App\Core\Logger;

class QueueInspector
{
    private const DEFAULT_QUEUES = [
        'tasks' => '通用任务',
        'thumbs' => '缩略图',
        'compression' => '压缩任务',
    ];

    private string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $this->baseDir = $baseDir ?: dirname(__DIR__, 2) . '/storage/queue';
    }

    public function getStats(array $queueNames = []): array
    {
        $stats = $this->emptyStats();
        $stats['queues'] = [];

        foreach ($this->resolveQueues($queueNames) as $queueName => $label) {
            $queueStats = $this->getQueueStats($queueName);
            $stats['queues'][$queueName] = array_merge(['name' => $queueName, 'label' => $label], $queueStats);

            foreach (['queued', 'processing', 'done', 'failed', 'unknown', 'total'] as $key) {
                $stats[$key] += $queueStats[$key];
            }
        }

        $stats['active'] = $stats['queued'] + $stats['processing'];
        return $stats;
    }

    public function listTasks(int $limit = 50, ?string $status = null, array $queueNames = []): array
    {
        $limit = max(1, min(200, $limit));
        $status = $status !== null && $status !== '' ? self::normalizeStatus($status) : null;
        $items = [];

        foreach ($this->resolveQueues($queueNames) as $queueName => $label) {
            foreach ($this->iterateQueueFiles($queueName) as $file) {
                $job = $this->readJob($file);
                if ($job === null) {
                    continue;
                }

                $normalizedStatus = self::normalizeStatus($job['status'] ?? '');
                if ($status !== null && $normalizedStatus !== $status) {
                    continue;
                }

                $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
                $item = [
                    'id' => (string)($job['id'] ?? $file->getBasename('.json')),
                    'queue' => $queueName,
                    'queue_label' => $label,
                    'status' => $normalizedStatus,
                    'raw_status' => (string)($job['status'] ?? ''),
                    'type' => $payload['type'] ?? ($payload['action'] ?? ($job['type'] ?? null)),
                    'payload' => $payload,
                    'attempts' => (int)($job['attempts'] ?? 0),
                    'created_at' => (int)($job['created_at'] ?? $file->getMTime()),
                    'updated_at' => (int)($job['updated_at'] ?? $file->getMTime()),
                    'available_at' => isset($job['available_at']) ? (int)$job['available_at'] : null,
                    'error' => $job['error'] ?? ($job['last_error'] ?? null),
                    'result' => $job['result'] ?? null,
                ];

                $this->pushRecentItem($items, $item, $limit);
            }
        }

        usort($items, static function (array $a, array $b): int {
            $aTime = max((int)($a['updated_at'] ?? 0), (int)($a['created_at'] ?? 0));
            $bTime = max((int)($b['updated_at'] ?? 0), (int)($b['created_at'] ?? 0));
            if ($aTime === $bTime) {
                return strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? ''));
            }
            return $bTime <=> $aTime;
        });

        return $items;
    }

    public static function normalizeStatus(?string $status): string
    {
        $status = strtolower(trim((string)$status));
        return match ($status) {
            'queued', 'pending', 'ready', 'retry' => 'queued',
            'processing', 'running', 'claimed' => 'processing',
            'done', 'completed', 'complete', 'success' => 'done',
            'failed', 'error' => 'failed',
            default => 'unknown',
        };
    }

    private function getQueueStats(string $queueName): array
    {
        $stats = $this->emptyStats();
        unset($stats['queues'], $stats['active']);

        foreach ($this->iterateQueueFiles($queueName) as $file) {
            $job = $this->readJob($file);
            if ($job === null) {
                continue;
            }

            $status = self::normalizeStatus($job['status'] ?? '');
            $stats[$status]++;
            $stats['total']++;
        }

        return $stats;
    }

    private function emptyStats(): array
    {
        return [
            'queued' => 0,
            'processing' => 0,
            'done' => 0,
            'failed' => 0,
            'unknown' => 0,
            'total' => 0,
            'active' => 0,
            'queues' => [],
        ];
    }

    /**
     * @return array<string,string>
     */
    private function resolveQueues(array $queueNames): array
    {
        if ($queueNames === []) {
            return self::DEFAULT_QUEUES;
        }

        $queues = [];
        foreach ($queueNames as $name) {
            $name = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$name);
            if ($name === '') {
                continue;
            }
            $queues[$name] = self::DEFAULT_QUEUES[$name] ?? $name;
        }
        return $queues;
    }

    /**
     * @return \Generator<int,\SplFileInfo>
     */
    private function iterateQueueFiles(string $queueName): \Generator
    {
        $dir = $this->baseDir . DIRECTORY_SEPARATOR . $queueName;
        if (!is_dir($dir)) {
            return;
        }

        try {
            $iterator = new \DirectoryIterator($dir);
            foreach ($iterator as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'json') {
                    continue;
                }
                yield $file;
            }
        } catch (\Throwable $e) {
            Logger::warning("遍历队列目录失败: {$dir}, " . $e->getMessage());
        }
    }

    private function readJob(\SplFileInfo $file): ?array
    {
        $content = @file_get_contents($file->getPathname());
        if ($content === false || $content === '') {
            return null;
        }

        $job = json_decode($content, true);
        return is_array($job) ? $job : null;
    }

    private function pushRecentItem(array &$items, array $item, int $limit): void
    {
        if (count($items) < $limit) {
            $items[] = $item;
            return;
        }

        $itemTime = max((int)($item['updated_at'] ?? 0), (int)($item['created_at'] ?? 0));
        $oldestIndex = 0;
        $oldestTime = PHP_INT_MAX;

        foreach ($items as $index => $existing) {
            $existingTime = max((int)($existing['updated_at'] ?? 0), (int)($existing['created_at'] ?? 0));
            if ($existingTime < $oldestTime) {
                $oldestTime = $existingTime;
                $oldestIndex = $index;
            }
        }

        if ($itemTime > $oldestTime) {
            $items[$oldestIndex] = $item;
        }
    }
}
