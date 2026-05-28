<?php

declare(strict_types=1);

namespace Tests\Property;

use App\Services\QueueInspector;
use App\Core\Queue;
use PHPUnit\Framework\TestCase;

class QueueInspectorStatsTest extends TestCase
{
    private string $queueRoot;

    protected function setUp(): void
    {
        $this->queueRoot = sys_get_temp_dir() . '/picapi_queue_inspector_' . bin2hex(random_bytes(6));
        mkdir($this->queueRoot . '/tasks', 0777, true);
        mkdir($this->queueRoot . '/thumbs', 0777, true);
        mkdir($this->queueRoot . '/compression', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->queueRoot);
    }

    public function testStatsAggregateAllQueueTypesAndNormalizeLegacyStatuses(): void
    {
        $this->writeJob('tasks', 'task_pending', 'pending');
        $this->writeJob('tasks', 'task_processing', 'processing');
        $this->writeJob('thumbs', 'thumb_done', 'completed');
        $this->writeJob('compression', 'compress_failed', 'error');

        $stats = (new QueueInspector($this->queueRoot))->getStats();

        self::assertSame(1, $stats['queued']);
        self::assertSame(1, $stats['processing']);
        self::assertSame(1, $stats['done']);
        self::assertSame(1, $stats['failed']);
        self::assertSame(4, $stats['total']);
        self::assertSame(2, $stats['active']);
        self::assertArrayHasKey('tasks', $stats['queues']);
        self::assertArrayHasKey('thumbs', $stats['queues']);
        self::assertArrayHasKey('compression', $stats['queues']);
    }

    public function testListTasksIncludesQueueLabelsAndNormalizedStatus(): void
    {
        $this->writeJob('thumbs', 'thumb_pending', 'pending', ['type' => 'thumbnail', 'hash' => 'abc']);

        $items = (new QueueInspector($this->queueRoot))->listTasks(10);

        self::assertCount(1, $items);
        self::assertSame('thumbs', $items[0]['queue']);
        self::assertSame('缩略图', $items[0]['queue_label']);
        self::assertSame('queued', $items[0]['status']);
        self::assertSame('thumbnail', $items[0]['type']);
        self::assertSame('abc', $items[0]['payload']['hash']);
    }

    public function testQueueClaimAcceptsLegacyPendingStatus(): void
    {
        $queueName = 'test_claim_' . bin2hex(random_bytes(6));
        $queueDir = dirname(__DIR__, 2) . '/storage/queue/' . $queueName;
        mkdir($queueDir, 0777, true);

        try {
            $job = [
                'id' => 'legacy_pending',
                'status' => 'pending',
                'created_at' => time() - 60,
                'updated_at' => time() - 60,
                'attempts' => 0,
                'payload' => ['type' => 'compress'],
            ];
            file_put_contents($queueDir . '/legacy_pending.json', json_encode($job, JSON_THROW_ON_ERROR));

            $claimed = (new Queue($queueName))->claim('phpunit');

            self::assertIsArray($claimed);
            self::assertSame('legacy_pending', $claimed['id']);
            self::assertSame('processing', $claimed['status']);
            self::assertSame(1, $claimed['attempts']);
        } finally {
            $this->removeDir($queueDir);
        }
    }

    private function writeJob(string $queue, string $id, string $status, array $payload = []): void
    {
        $path = $this->queueRoot . '/' . $queue . '/' . $id . '.json';
        $job = [
            'id' => $id,
            'status' => $status,
            'created_at' => time(),
            'updated_at' => time(),
            'attempts' => 0,
            'payload' => $payload,
        ];

        file_put_contents($path, json_encode($job, JSON_THROW_ON_ERROR));
    }

    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
