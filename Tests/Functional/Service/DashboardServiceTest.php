<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;
use Undkonsorten\Taskqueue\Service\DashboardService;

/**
 * Runs the dashboard service against a real database, so the statistics queries and the
 * service logic are verified together (the unit test mocks the repository).
 */
#[CoversClass(DashboardService::class)]
final class DashboardServiceTest extends FunctionalTestCase
{
    private const TABLE = 'tx_taskqueue_domain_model_task';

    protected array $testExtensionsToLoad = [
        'undkonsorten/taskqueue',
        'undkonsorten/taskqueue-test',
    ];

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
    }

    #[Test]
    public function dashboardIsAvailableInTheContainer(): void
    {
        self::assertTrue($this->has(DashboardService::class));
    }

    #[Test]
    public function emptyTableBuildsAHealthyDashboard(): void
    {
        $result = $this->get(DashboardService::class)->build('24h');

        self::assertSame('success', $result['health']['level']);
        self::assertSame(0, $result['waitingTotal']);
        self::assertSame([], $result['byName']);
        self::assertCount(24, $result['chart']['bars']);
        self::assertSame(0, $result['cleanupCandidates']);
    }

    #[Test]
    public function buildsDashboardFromStoredTasks(): void
    {
        $this->insert('A\\Task', TaskInterface::WAITING, crdate: $this->now - 20 * 60);
        $this->insert('A\\Task', TaskInterface::WAITING, crdate: $this->now - 60);
        $this->insert('A\\Task', TaskInterface::FINISHED, crdate: $this->now - 3600, tstamp: $this->now - 1800);
        $this->insert('A\\Task', TaskInterface::FINISHED, crdate: $this->now - 3600, tstamp: $this->now - 900);
        $this->insert('B\\Task', TaskInterface::FAILED, crdate: $this->now - 3600, tstamp: $this->now - 600, message: 'boom');
        $this->insert('B\\Task', TaskInterface::FINISHED, crdate: 100, tstamp: 100);

        $result = $this->get(DashboardService::class)->build('24h');

        self::assertSame(2, $result['waitingTotal']);
        self::assertSame(1, $result['counts'][TaskInterface::FAILED]);
        // the task that finished in 1970 does not count for the last 24 hours
        self::assertSame(2, $result['finished24']);
        self::assertSame(1, $result['failed24']);
        self::assertSame('33.3 %', $result['failureRate24']);
        self::assertSame('20 min', $result['waitLabel']);
        self::assertSame('danger', $result['health']['level']);
        self::assertContains('waitTooLong', $result['health']['reasons']);
        self::assertSame(['A\\Task', 'B\\Task'], array_keys($result['byName']));
        self::assertSame(2, $result['byName']['A\\Task']['waiting']);
        self::assertSame('boom', $result['failedTasks'][0]['message']);
        self::assertSame('Task', $result['failedTasks'][0]['shortName']);
        // the old finished task is a cleanup candidate
        self::assertSame(1, $result['cleanupCandidates']);
        self::assertSame(array_sum(array_column($result['chart']['bars'], 'created')), 5);
    }

    private function insert(string $name, int $status, int $crdate, int $tstamp = 0, string $message = ''): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)->insert(self::TABLE, [
            'pid' => 0,
            'name' => $name,
            'data' => '{}',
            'status' => $status,
            'crdate' => $crdate,
            'tstamp' => $tstamp ?: $crdate,
            'start_date' => 0,
            'ttl' => 900,
            'last_run' => '1970-01-01 00:00:00',
            'retries' => 3,
            'message' => $message,
        ]);
    }
}
