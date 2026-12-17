<?php

namespace Undkonsorten\Taskqueue\Widget\Provider;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Undkonsorten\Taskqueue\Domain\Repository\TaskStatisticsRepository;
use TYPO3\CMS\Dashboard\Widgets\ChartDataProviderInterface;

abstract class AbstractTaskqueueProvider implements ChartDataProviderInterface
{
    /**
     * @var mixed[]
     */
    public $chartData;
    /**
     * @var string
     */
    protected $title = 'Failed by tasks by entry date';

    /**
     * Bar colour, a mid-tone that is readable on light and dark backgrounds
     */
    protected string $color = '#2f7fd1';

    /**
     * @var int
     */
    protected $width = 4;

    /**
     * @var int
     */
    protected $height = 4;

    /**
     * @var string
     */
    protected $datefield;

    /**
     * Number of days to gather information for.
     *
     * @var int
     */
    protected $days = 31;

    /**
     * @var int
     */
    protected $status = 0;

    private ?TaskStatisticsRepository $statistics;

    public function __construct(int $days = 31, ?TaskStatisticsRepository $statistics = null)
    {
        $this->days = $days;
        $this->statistics = $statistics;
    }

    protected function getStatistics(): TaskStatisticsRepository
    {
        // makeInstance() does not inject constructor arguments for private services, so build it by hand when not injected
        return $this->statistics ??= new TaskStatisticsRepository(GeneralUtility::makeInstance(ConnectionPool::class));
    }

    public function prepareData(): void {}

    protected function prepareChartData(): void
    {
        $this->chartData = $this->getChartData();
    }

    /**
     * @return array
     */
    public function getChartData(): array
    {
        $labels = [];
        $dayStarts = [];
        for ($daysBefore = 30; $daysBefore >= 0; $daysBefore--) {
            $dayStart = strtotime('-' . $daysBefore . ' day 0:00:00');
            $dayStarts[] = $dayStart;
            $labels[] = date('d-m-Y', $dayStart);
        }

        // one grouped query for the whole period instead of one query per day
        $perDay = $this->getNumberOfTasksPerDay($dayStarts[0], strtotime('tomorrow 0:00:00') - 1);
        $data = [];
        foreach ($dayStarts as $dayStart) {
            $data[] = $perDay[date('Y-m-d', $dayStart)] ?? 0;
        }

        return [
            'labels' => $labels,
            'datasets' => [
                [
                    'label' => 'Number of tasks',
                    'backgroundColor' => $this->color,
                    'borderColor' => $this->color,
                    'fill' => false,
                    'data' => $data,
                ],
            ],
        ];
    }

    /**
     * @return array<string,int> 'Y-m-d' (server time zone) => number of tasks
     */
    protected function getNumberOfTasksPerDay(int $start, int $end): array
    {
        return $this->countPerDay($start, $end, [$this->status]);
    }

    /**
     * @param int[] $statuses empty = all statuses
     * @return array<string,int>
     */
    protected function countPerDay(int $start, int $end, array $statuses): array
    {
        $statistics = $this->getStatistics();
        // shift buckets by the current UTC offset so they line up with local midnight
        $offset = (int)date('Z');
        $buckets = $statistics->countPerBucket($this->datefield, $start, $end, 86400, $statuses, $offset);
        $perDay = [];
        foreach ($buckets as $bucketStart => $count) {
            // $bucketStart is the UTC-shifted bucket start, i.e. local midnight
            $perDay[date('Y-m-d', $bucketStart + 3600)] = $count;
        }
        return $perDay;
    }

}
