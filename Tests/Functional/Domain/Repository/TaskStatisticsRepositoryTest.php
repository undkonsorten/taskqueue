<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Tests\Functional\Domain\Repository;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;
use Undkonsorten\Taskqueue\Domain\Repository\TaskStatisticsRepository;

#[CoversClass(TaskStatisticsRepository::class)]
final class TaskStatisticsRepositoryTest extends FunctionalTestCase
{
    private const TABLE = 'tx_taskqueue_domain_model_task';

    protected array $testExtensionsToLoad = [
        'undkonsorten/taskqueue',
        'undkonsorten/taskqueue-test',
    ];

    private TaskStatisticsRepository $subject;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = $this->get(TaskStatisticsRepository::class);
        $this->insert('A\\Task', TaskInterface::WAITING, crdate: $this->now - 600, startDate: 0);
        $this->insert('A\\Task', TaskInterface::WAITING, crdate: $this->now - 100, startDate: 0);
        $this->insert('A\\Task', TaskInterface::FINISHED, crdate: $this->now - 500, tstamp: $this->now - 400);
        $this->insert('B\\Task', TaskInterface::FAILED, crdate: $this->now - 500, tstamp: $this->now - 300);
        $this->insert('B\\Task', TaskInterface::RUNNING, crdate: $this->now - 500, ttl: 900, lastRun: date('Y-m-d H:i:s', $this->now - 2000));
        // waiting in the future (not yet runnable)
        $this->insert('B\\Task', TaskInterface::WAITING, crdate: $this->now - 50, startDate: $this->now + 5000);
    }

    #[Test]
    public function countByStatusReturnsAllStatusesWithZeroDefault(): void
    {
        $counts = $this->subject->countByStatus();

        self::assertSame(3, $counts[TaskInterface::WAITING]);
        self::assertSame(1, $counts[TaskInterface::FINISHED]);
        self::assertSame(1, $counts[TaskInterface::FAILED]);
        self::assertSame(1, $counts[TaskInterface::RUNNING]);
        self::assertSame(0, $counts[TaskInterface::DEFERRED]);
    }

    #[Test]
    public function oldestWaitingIgnoresTasksNotYetRunnable(): void
    {
        self::assertSame($this->now - 600, $this->subject->oldestWaitingSince($this->now));
    }

    #[Test]
    public function statisticsByNameGroupsPerName(): void
    {
        $result = $this->subject->statisticsByName($this->now - 86400, $this->now);

        self::assertSame(2, $result['A\\Task']['counts'][TaskInterface::WAITING]);
        self::assertSame(1, $result['A\\Task']['finishedSince']);
        self::assertSame(1, $result['B\\Task']['failedSince']);
        self::assertSame($this->now - 600, $result['A\\Task']['oldestWaiting']);
        self::assertNull($result['B\\Task']['oldestWaiting']);
    }

    #[Test]
    public function countPerBucketGroupsByTime(): void
    {
        $result = $this->subject->countPerBucket('crdate', $this->now - 86400, $this->now, 86400);

        self::assertSame(6, array_sum($result));
    }

    #[Test]
    public function findStuckRunningReturnsTasksPastTtl(): void
    {
        $stuck = $this->subject->findStuckRunning($this->now);

        self::assertCount(1, $stuck);
        self::assertSame(TaskInterface::RUNNING, (int)$stuck[0]['status']);
    }

    #[Test]
    public function listQueriesDoNotExposeDataColumn(): void
    {
        self::assertArrayNotHasKey('data', $this->subject->findLatest(1)[0]);
    }

    #[Test]
    public function deleteByStatusRemovesOnlyThatStatus(): void
    {
        self::assertSame(1, $this->subject->deleteByStatus(TaskInterface::FAILED));
        self::assertSame(0, $this->subject->countByStatus()[TaskInterface::FAILED]);
        self::assertSame(3, $this->subject->countByStatus()[TaskInterface::WAITING]);
    }

    private function insert(string $name, int $status, int $crdate, int $tstamp = 0, int $startDate = 0, int $ttl = 900, string $lastRun = '1970-01-01 00:00:00'): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)->insert(self::TABLE, [
            'pid' => 0,
            'name' => $name,
            'data' => '{}',
            'status' => $status,
            'crdate' => $crdate,
            'tstamp' => $tstamp ?: $crdate,
            'start_date' => $startDate,
            'ttl' => $ttl,
            'last_run' => $lastRun,
            'retries' => 3,
        ]);
    }
}
