<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;
use Undkonsorten\Taskqueue\Domain\Repository\TaskStatisticsRepository;
use Undkonsorten\Taskqueue\Service\DashboardService;

#[CoversClass(DashboardService::class)]
final class DashboardServiceTest extends UnitTestCase
{
    private const NOW = 1_800_000_000;

    private Stub&TaskStatisticsRepository $statistics;
    private Stub&ExtensionConfiguration $extensionConfiguration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statistics = $this->createStub(TaskStatisticsRepository::class);
        $this->statistics->method('countByStatus')->willReturn(array_fill_keys(range(TaskInterface::WAITING, TaskInterface::DEFERRED), 0));
        $this->statistics->method('statisticsByName')->willReturn([]);
        $this->statistics->method('findStuckRunning')->willReturn([]);
        $this->statistics->method('findLatest')->willReturn([]);
        $this->statistics->method('findLatestByStatus')->willReturn([]);
        $this->statistics->method('countPerBucket')->willReturn([]);
        $this->extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $this->extensionConfiguration->method('get')->willReturn([]);
    }

    private function subject(): DashboardService
    {
        return new DashboardService($this->statistics, $this->extensionConfiguration);
    }

    /**
     * @return array<string,mixed>
     */
    private function build(string $range = '24h'): array
    {
        return $this->subject()->build($range, self::NOW);
    }

    #[Test]
    public function emptyQueueIsHealthy(): void
    {
        $result = $this->build();

        self::assertSame('success', $result['health']['level']);
        self::assertSame([], $result['health']['reasons']);
        self::assertSame(0, $result['waitingTotal']);
        self::assertNull($result['waitLabel']);
        self::assertNull($result['lastFinishedLabel']);
        self::assertSame('–', $result['failureRate24']);
    }

    #[Test]
    public function fewRecentFailuresGiveWarning(): void
    {
        $this->statistics->method('countByStatusSince')->willReturn(3);

        $health = $this->build()['health'];

        self::assertSame('warning', $health['level']);
        self::assertSame(['failedLastHour'], $health['reasons']);
    }

    #[Test]
    public function failuresAtTheThresholdGiveDanger(): void
    {
        $this->statistics->method('countByStatusSince')->willReturn(10);

        $health = $this->build()['health'];

        self::assertSame('danger', $health['level']);
        self::assertSame(['failedLastHourHigh'], $health['reasons']);
    }

    #[Test]
    public function waitingHalfOfTheThresholdGivesWarning(): void
    {
        $this->statistics->method('oldestWaitingSince')->willReturn(self::NOW - 8 * 60);

        $health = $this->build()['health'];

        self::assertSame('warning', $health['level']);
        self::assertSame(['waitGrowing'], $health['reasons']);
    }

    #[Test]
    public function waitingLongerThanTheThresholdGivesDanger(): void
    {
        $this->statistics->method('oldestWaitingSince')->willReturn(self::NOW - 20 * 60);

        $health = $this->build()['health'];

        self::assertSame('danger', $health['level']);
        self::assertSame(['waitTooLong'], $health['reasons']);
    }

    #[Test]
    public function stuckRunningTaskGivesDangerAndIsListed(): void
    {
        $stuck = $this->createStub(TaskStatisticsRepository::class);
        $stuck->method('countByStatus')->willReturn(array_fill_keys(range(0, 6), 0));
        $stuck->method('statisticsByName')->willReturn([]);
        $stuck->method('findStuckRunning')->willReturn([
            ['uid' => 7, 'name' => 'Vendor\\Ext\\SomeTask', 'status' => 1, 'retries' => 2, 'tstamp' => self::NOW - 7200],
        ]);
        $stuck->method('findLatest')->willReturn([]);
        $stuck->method('findLatestByStatus')->willReturn([]);
        $stuck->method('countPerBucket')->willReturn([]);

        $result = (new DashboardService($stuck, $this->extensionConfiguration))->build('24h', self::NOW);

        self::assertSame('danger', $result['health']['level']);
        self::assertContains('stuckRunning', $result['health']['reasons']);
        self::assertSame('SomeTask', $result['stuckTasks'][0]['shortName']);
        self::assertSame('2 h 0 min', $result['stuckTasks'][0]['ageLabel']);
    }

    #[Test]
    public function reasonsAccumulateAndDangerWinsOverWarning(): void
    {
        $this->statistics->method('countByStatusSince')->willReturn(2);
        $this->statistics->method('oldestWaitingSince')->willReturn(self::NOW - 3600);

        $health = $this->build()['health'];

        self::assertSame('danger', $health['level']);
        self::assertSame(['failedLastHour', 'waitTooLong'], $health['reasons']);
    }

    #[Test]
    public function thresholdsComeFromTheExtensionConfiguration(): void
    {
        $configuration = $this->createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn([
            'dashboardWaitThresholdMinutes' => '5',
            'dashboardFailureThreshold' => '2',
            'dashboardRefreshInterval' => '0',
        ]);
        $this->statistics->method('countByStatusSince')->willReturn(2);

        $result = (new DashboardService($this->statistics, $configuration))->build('24h', self::NOW);

        self::assertSame('danger', $result['health']['level']);
        self::assertSame(0, $result['refreshInterval']);
    }

    #[Test]
    public function missingExtensionConfigurationFallsBackToDefaults(): void
    {
        $configuration = $this->createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willThrowException(new \RuntimeException('not configured'));

        $result = (new DashboardService($this->statistics, $configuration))->build('24h', self::NOW);

        self::assertSame(30, $result['refreshInterval']);
        self::assertSame('success', $result['health']['level']);
    }

    #[Test]
    public function countersAreAggregatedFromStatusCounts(): void
    {
        $statistics = $this->createStub(TaskStatisticsRepository::class);
        $statistics->method('countByStatus')->willReturn([
            TaskInterface::WAITING => 5,
            TaskInterface::RUNNING => 2,
            TaskInterface::FINISHED => 100,
            TaskInterface::FAILED => 4,
            TaskInterface::RETRY => 3,
            TaskInterface::TERMINATED => 1,
            TaskInterface::DEFERRED => 2,
        ]);
        $statistics->method('statisticsByName')->willReturn([]);
        $statistics->method('findStuckRunning')->willReturn([]);
        $statistics->method('findLatest')->willReturn([]);
        $statistics->method('findLatestByStatus')->willReturn([]);
        $statistics->method('countPerBucket')->willReturn([]);

        $result = (new DashboardService($statistics, $this->extensionConfiguration))->build('24h', self::NOW);

        // waiting + retry + deferred
        self::assertSame(10, $result['waitingTotal']);
        self::assertSame(2, $result['counts'][TaskInterface::RUNNING]);
    }

    #[Test]
    public function failureRateAndThroughputAreDerivedFromTheLast24Hours(): void
    {
        $this->statistics = $this->createStub(TaskStatisticsRepository::class);
        $this->statistics->method('countByStatus')->willReturn(array_fill_keys(range(0, 6), 0));
        $this->statistics->method('statisticsByName')->willReturn([
            'A\\Task' => $this->nameRow('A\\Task', finished: 27, failed: 3, waiting: 2),
            'B\\Task' => $this->nameRow('B\\Task', finished: 21, failed: 0),
            'C\\Task' => $this->nameRow('C\\Task', finished: 0, failed: 0),
        ]);
        $this->statistics->method('findStuckRunning')->willReturn([]);
        $this->statistics->method('findLatest')->willReturn([]);
        $this->statistics->method('findLatestByStatus')->willReturn([]);
        $this->statistics->method('countPerBucket')->willReturn([]);

        $result = $this->build();

        self::assertSame(48, $result['finished24']);
        self::assertSame(3, $result['failed24']);
        self::assertSame(2.0, $result['throughputPerHour']);
        self::assertSame('5.9 %', $result['failureRate24']);
        self::assertSame('10 %', $result['byName']['A\\Task']['failureRate']);
        self::assertSame('0 %', $result['byName']['B\\Task']['failureRate']);
        self::assertSame('–', $result['byName']['C\\Task']['failureRate']);
        self::assertSame(2, $result['byName']['A\\Task']['waiting']);
    }

    #[Test]
    #[DataProvider('durationProvider')]
    public function waitTimeIsFormattedHumanReadable(int $secondsAgo, string $expected): void
    {
        $this->statistics->method('oldestWaitingSince')->willReturn(self::NOW - $secondsAgo);

        self::assertSame($expected, $this->build()['waitLabel']);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function durationProvider(): array
    {
        return [
            'seconds' => [45, '45 s'],
            'minutes' => [600, '10 min'],
            'hours and minutes' => [3 * 3600 + 5 * 60, '3 h 5 min'],
            'days and hours' => [2 * 86400 + 3 * 3600, '2 d 3 h'],
        ];
    }

    #[Test]
    #[DataProvider('rangeProvider')]
    public function chartHasOneBarPerBucketAndSurvivesEmptyData(string $range, int $expectedBars): void
    {
        $chart = $this->build($range)['chart'];

        self::assertCount($expectedBars, $chart['bars']);
        self::assertSame(1, $chart['max']);
        self::assertSame(0, $chart['bars'][0]['createdPct']);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function rangeProvider(): array
    {
        return [
            '24 hours' => ['24h', 24],
            '7 days' => ['7d', 7],
            '30 days' => ['30d', 30],
        ];
    }

    #[Test]
    public function unknownRangeFallsBackToTheDefault(): void
    {
        $result = $this->build('1y');

        self::assertSame(DashboardService::DEFAULT_RANGE, $result['range']);
        self::assertSame(['24h', '7d', '30d'], $result['ranges']);
        self::assertCount(24, $result['chart']['bars']);
    }

    #[Test]
    public function chartBarsAreScaledRelativeToTheLargestValue(): void
    {
        $statistics = $this->createStub(TaskStatisticsRepository::class);
        $statistics->method('countByStatus')->willReturn(array_fill_keys(range(0, 6), 0));
        $statistics->method('statisticsByName')->willReturn([]);
        $statistics->method('findStuckRunning')->willReturn([]);
        $statistics->method('findLatest')->willReturn([]);
        $statistics->method('findLatestByStatus')->willReturn([]);
        // the first bucket starts at $from: 10 created, 5 finished, 1 failed
        $statistics->method('countPerBucket')->willReturnCallback(
            static fn (string $field, int $from, int $to, int $size, array $statuses): array => match (true) {
                $field === 'crdate' => [$from => 10],
                $statuses === [TaskInterface::FINISHED] => [$from => 5],
                $statuses === [TaskInterface::FAILED] => [$from => 1],
                default => [],
            }
        );

        $chart = (new DashboardService($statistics, $this->extensionConfiguration))->build('7d', self::NOW)['chart'];

        self::assertSame(10, $chart['max']);
        self::assertSame(100, $chart['bars'][0]['createdPct']);
        self::assertSame(50, $chart['bars'][0]['finishedPct']);
        self::assertSame(10, $chart['bars'][0]['failedPct']);
        self::assertSame(0, $chart['bars'][1]['createdPct']);
    }

    #[Test]
    public function taskRowsGetShortNameAndAgeLabel(): void
    {
        $statistics = $this->createStub(TaskStatisticsRepository::class);
        $statistics->method('countByStatus')->willReturn(array_fill_keys(range(0, 6), 0));
        $statistics->method('statisticsByName')->willReturn([]);
        $statistics->method('findStuckRunning')->willReturn([]);
        $statistics->method('countPerBucket')->willReturn([]);
        $statistics->method('findLatestByStatus')->willReturn([
            ['uid' => 1, 'name' => 'Vendor\\Ext\\Domain\\Model\\Task\\MailTask', 'tstamp' => self::NOW - 300],
        ]);
        $statistics->method('findLatest')->willReturn([
            ['uid' => 2, 'name' => 'PlainName', 'tstamp' => self::NOW - 30],
        ]);

        $result = (new DashboardService($statistics, $this->extensionConfiguration))->build('24h', self::NOW);

        self::assertSame('MailTask', $result['failedTasks'][0]['shortName']);
        self::assertSame('5 min', $result['failedTasks'][0]['ageLabel']);
        self::assertSame('PlainName', $result['latestTasks'][0]['shortName']);
        self::assertSame('30 s', $result['latestTasks'][0]['ageLabel']);
    }

    /**
     * @return array<string,mixed>
     */
    private function nameRow(string $name, int $finished, int $failed, int $waiting = 0): array
    {
        $counts = array_fill_keys(range(TaskInterface::WAITING, TaskInterface::DEFERRED), 0);
        $counts[TaskInterface::WAITING] = $waiting;
        return [
            'name' => $name,
            'counts' => $counts,
            'finishedSince' => $finished,
            'failedSince' => $failed,
            'oldestWaiting' => null,
        ];
    }
}
