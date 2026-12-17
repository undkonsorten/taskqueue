<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Service;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;
use Undkonsorten\Taskqueue\Domain\Repository\TaskStatisticsRepository;

/**
 * Collects everything the dashboard view of the taskqueue module needs.
 */
class DashboardService
{
    public const DEFAULT_RANGE = '24h';

    private const RANGES = [
        // range => [seconds covered, bucket size in seconds]
        '24h' => [86400, 3600],
        '7d' => [7 * 86400, 86400],
        '30d' => [30 * 86400, 86400],
    ];

    public function __construct(
        private readonly TaskStatisticsRepository $statistics,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    /**
     * @return array<string,mixed> view variables
     */
    public function build(string $range, ?int $now = null): array
    {
        if (!isset(self::RANGES[$range])) {
            $range = self::DEFAULT_RANGE;
        }
        $now ??= time();
        $settings = $this->getSettings();

        $counts = $this->statistics->countByStatus();
        $oldestWaiting = $this->statistics->oldestWaitingSince($now);
        $waitSeconds = $oldestWaiting !== null ? max(0, $now - $oldestWaiting) : 0;
        $stuck = $this->statistics->findStuckRunning($now);
        $byName = $this->statistics->statisticsByName($now - 86400, $now);
        foreach ($byName as &$row) {
            $done = $row['finishedSince'] + $row['failedSince'];
            $row['failureRate'] = $done > 0 ? round($row['failedSince'] / $done * 100, 1) . ' %' : '–';
            $row['waitLabel'] = $row['oldestWaiting'] !== null ? $this->formatDuration(max(0, $now - $row['oldestWaiting'])) : null;
            $row['waiting'] = $row['counts'][TaskInterface::WAITING] + $row['counts'][TaskInterface::RETRY] + $row['counts'][TaskInterface::DEFERRED];
        }
        unset($row);

        $finished24 = array_sum(array_column($byName, 'finishedSince'));
        $failed24 = array_sum(array_column($byName, 'failedSince'));
        $failedLastHour = $this->statistics->countByStatusSince(TaskInterface::FAILED, $now - 3600);
        $lastFinished = $this->statistics->lastFinishedAt();

        return [
            'health' => $this->evaluateHealth($failedLastHour, $waitSeconds, count($stuck), $settings),
            'counts' => $counts,
            'waitingTotal' => $counts[TaskInterface::WAITING] + $counts[TaskInterface::RETRY] + $counts[TaskInterface::DEFERRED],
            'finished24' => $finished24,
            'failed24' => $failed24,
            'failureRate24' => ($finished24 + $failed24) > 0 ? round($failed24 / ($finished24 + $failed24) * 100, 1) . ' %' : '–',
            'throughputPerHour' => round($finished24 / 24, 1),
            'waitLabel' => $oldestWaiting !== null ? $this->formatDuration($waitSeconds) : null,
            'lastFinishedLabel' => $lastFinished !== null ? $this->formatDuration(max(0, $now - $lastFinished)) : null,
            'chart' => $this->buildChart($range, $now),
            'range' => $range,
            'ranges' => array_keys(self::RANGES),
            'byName' => $byName,
            'failedTasks' => $this->decorate($this->statistics->findLatestByStatus(TaskInterface::FAILED, 10), $now),
            'stuckTasks' => $this->decorate($stuck, $now),
            'latestTasks' => $this->decorate($this->statistics->findLatest(10), $now),
            'cleanupCandidates' => $this->statistics->countCleanupCandidates($now - 90 * 86400),
            'refreshInterval' => $settings['refreshInterval'],
        ];
    }

    /**
     * @return array{waitThresholdMinutes: int, failureThreshold: int, refreshInterval: int}
     */
    private function getSettings(): array
    {
        try {
            $configuration = (array)$this->extensionConfiguration->get('taskqueue');
        } catch (\Throwable) {
            $configuration = [];
        }
        return [
            'waitThresholdMinutes' => max(1, (int)($configuration['dashboardWaitThresholdMinutes'] ?? 15)),
            'failureThreshold' => max(1, (int)($configuration['dashboardFailureThreshold'] ?? 10)),
            'refreshInterval' => max(0, (int)($configuration['dashboardRefreshInterval'] ?? 30)),
        ];
    }

    /**
     * @param array{waitThresholdMinutes: int, failureThreshold: int, refreshInterval: int} $settings
     * @return array{level: string, reasons: string[]}
     */
    private function evaluateHealth(int $failedLastHour, int $waitSeconds, int $stuckCount, array $settings): array
    {
        $level = 'success';
        $reasons = [];
        $waitLimit = $settings['waitThresholdMinutes'] * 60;

        if ($failedLastHour >= $settings['failureThreshold']) {
            $level = 'danger';
            $reasons[] = 'failedLastHourHigh';
        } elseif ($failedLastHour > 0) {
            $level = 'warning';
            $reasons[] = 'failedLastHour';
        }
        if ($waitSeconds >= $waitLimit) {
            $level = 'danger';
            $reasons[] = 'waitTooLong';
        } elseif ($waitSeconds >= $waitLimit / 2) {
            $level = $level === 'success' ? 'warning' : $level;
            $reasons[] = 'waitGrowing';
        }
        if ($stuckCount > 0) {
            $level = 'danger';
            $reasons[] = 'stuckRunning';
        }
        return ['level' => $level, 'reasons' => $reasons];
    }

    /**
     * @return array{labels: string[], bars: array<int, array<string,mixed>>, max: int}
     */
    private function buildChart(string $range, int $now): array
    {
        [$span, $bucketSize] = self::RANGES[$range];
        $offset = (int)date('Z');
        $end = intdiv($now + $offset, $bucketSize) * $bucketSize - $offset;
        $start = $end - ($span / $bucketSize - 1) * $bucketSize;

        $created = $this->statistics->countPerBucket('crdate', $start, $now, $bucketSize, [], $offset);
        $finished = $this->statistics->countPerBucket('tstamp', $start, $now, $bucketSize, [TaskInterface::FINISHED], $offset);
        $failed = $this->statistics->countPerBucket('tstamp', $start, $now, $bucketSize, [TaskInterface::FAILED], $offset);

        $max = max([1, ...array_values($created), ...array_values($finished), ...array_values($failed)]);
        $bars = [];
        for ($bucket = $start; $bucket <= $end; $bucket += $bucketSize) {
            $c = $created[$bucket] ?? 0;
            $f = $finished[$bucket] ?? 0;
            $x = $failed[$bucket] ?? 0;
            $bars[] = [
                'label' => date($bucketSize === 3600 ? 'H:i' : 'd.m.', $bucket + 60),
                'created' => $c,
                'finished' => $f,
                'failed' => $x,
                'createdPct' => (int)round($c / $max * 100),
                'finishedPct' => (int)round($f / $max * 100),
                'failedPct' => (int)round($x / $max * 100),
            ];
        }
        return ['labels' => array_column($bars, 'label'), 'bars' => $bars, 'max' => $max];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function decorate(array $rows, int $now): array
    {
        foreach ($rows as &$row) {
            $row['shortName'] = ($pos = strrpos((string)$row['name'], '\\')) !== false ? substr((string)$row['name'], $pos + 1) : $row['name'];
            $row['ageLabel'] = $this->formatDuration(max(0, $now - (int)$row['tstamp']));        }
        return $rows;
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' min';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' h ' . intdiv($seconds % 3600, 60) . ' min';
        }
        return intdiv($seconds, 86400) . ' d ' . intdiv($seconds % 86400, 3600) . ' h';
    }
}
