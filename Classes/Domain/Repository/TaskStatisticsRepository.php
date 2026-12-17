<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Domain\Repository;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;

/**
 * Cheap aggregate queries for the dashboard and the dashboard widgets.
 *
 * Only COUNT / MIN / GROUP BY and explicit column lists are used, the (potentially large)
 * `data` column is never selected.
 */
class TaskStatisticsRepository
{
    private const TABLE = 'tx_taskqueue_domain_model_task';

    /** Columns that are safe to select for list views (no `data`). */
    private const LIST_COLUMNS = ['uid', 'name', 'status', 'retries', 'crdate', 'tstamp', 'last_run', 'start_date', 'message', 'ttl'];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @return array<int,int> status => number of tasks (all known statuses present, 0 if none)
     */
    public function countByStatus(): array
    {
        $qb = $this->queryBuilder();
        $rows = $qb->select('status')
            ->addSelectLiteral('COUNT(*) AS cnt')
            ->from(self::TABLE)
            ->groupBy('status')
            ->executeQuery()
            ->fetchAllAssociative();

        $result = array_fill_keys(range(TaskInterface::WAITING, TaskInterface::DEFERRED), 0);
        foreach ($rows as $row) {
            $result[(int)$row['status']] = (int)$row['cnt'];
        }
        return $result;
    }

    /**
     * Per task name: counts per status, tasks changed to FINISHED / FAILED since $since and the
     * oldest waiting task.
     *
     * @return array<string, array{name: string, counts: array<int,int>, finishedSince: int, failedSince: int, oldestWaiting: ?int}>
     */
    public function statisticsByName(int $since, int $now): array
    {
        $result = [];

        $qb = $this->queryBuilder();
        $rows = $qb->select('name', 'status')
            ->addSelectLiteral('COUNT(*) AS cnt')
            ->from(self::TABLE)
            ->groupBy('name', 'status')
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $name = (string)$row['name'];
            $result[$name] ??= $this->emptyNameRow($name);
            $result[$name]['counts'][(int)$row['status']] = (int)$row['cnt'];
        }

        foreach ([TaskInterface::FINISHED => 'finishedSince', TaskInterface::FAILED => 'failedSince'] as $status => $key) {
            $qb = $this->queryBuilder();
            $rows = $qb->select('name')
                ->addSelectLiteral('COUNT(*) AS cnt')
                ->from(self::TABLE)
                ->where(
                    $qb->expr()->eq('status', $qb->createNamedParameter($status, Connection::PARAM_INT)),
                    $qb->expr()->gte('tstamp', $qb->createNamedParameter($since, Connection::PARAM_INT))
                )
                ->groupBy('name')
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                $name = (string)$row['name'];
                $result[$name] ??= $this->emptyNameRow($name);
                $result[$name][$key] = (int)$row['cnt'];
            }
        }

        $qb = $this->queryBuilder();
        $rows = $qb->select('name')
            ->addSelectLiteral('MIN(CASE WHEN start_date > 0 THEN start_date ELSE crdate END) AS oldest')
            ->from(self::TABLE)
            ->where($this->runnableWaitingConstraint($qb, $now))
            ->groupBy('name')
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $name = (string)$row['name'];
            $result[$name] ??= $this->emptyNameRow($name);
            $result[$name]['oldestWaiting'] = $row['oldest'] !== null ? (int)$row['oldest'] : null;
        }

        ksort($result);
        return $result;
    }

    /**
     * Timestamp since which the oldest waiting (runnable now) task is waiting, null if nothing waits.
     */
    public function oldestWaitingSince(int $now): ?int
    {
        $qb = $this->queryBuilder();
        $value = $qb->addSelectLiteral('MIN(CASE WHEN start_date > 0 THEN start_date ELSE crdate END) AS oldest')
            ->from(self::TABLE)
            ->where($this->runnableWaitingConstraint($qb, $now))
            ->executeQuery()
            ->fetchOne();
        return $value === false || $value === null ? null : (int)$value;
    }

    /**
     * Number of tasks per time bucket. The time field must be `crdate` or `tstamp`.
     *
     * @param int[] $statuses limit to these statuses, empty = all
     * @return array<int,int> bucket start timestamp (UTC based, shifted by $offset) => count
     */
    public function countPerBucket(string $field, int $from, int $to, int $bucketSize, array $statuses = [], int $offset = 0): array
    {
        if (!in_array($field, ['crdate', 'tstamp'], true)) {
            throw new \InvalidArgumentException('Unsupported time field ' . $field, 1765000001);
        }
        $bucketSize = max(1, $bucketSize);
        $qb = $this->queryBuilder();
        $constraints = [
            $qb->expr()->gte($field, $qb->createNamedParameter($from, Connection::PARAM_INT)),
            $qb->expr()->lte($field, $qb->createNamedParameter($to, Connection::PARAM_INT)),
        ];
        if ($statuses !== []) {
            $constraints[] = $qb->expr()->in('status', $qb->createNamedParameter(array_map('intval', $statuses), Connection::PARAM_INT_ARRAY));
        }
        // integers only (cast), so it is safe to inline
        $bucketExpr = sprintf('FLOOR((%s + %d) / %d)', $qb->quoteIdentifier($field), $offset, $bucketSize);
        $rows = $qb->selectLiteral($bucketExpr . ' AS bucket')
            ->addSelectLiteral('COUNT(*) AS cnt')
            ->from(self::TABLE)
            ->where(...$constraints)
            ->groupBy('bucket')
            ->executeQuery()
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['bucket'] * $bucketSize - $offset] = (int)$row['cnt'];
        }
        return $result;
    }

    /**
     * Latest changed tasks with the given status (no `data` column).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findLatestByStatus(int $status, int $limit = 10): array
    {
        $qb = $this->queryBuilder();
        return $qb->select(...self::LIST_COLUMNS)
            ->from(self::TABLE)
            ->where($qb->expr()->eq('status', $qb->createNamedParameter($status, Connection::PARAM_INT)))
            ->orderBy('tstamp', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Tasks that are RUNNING but exceeded their ttl.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findStuckRunning(int $now, int $limit = 10): array
    {
        $qb = $this->queryBuilder();
        $rows = $qb->select(...self::LIST_COLUMNS)
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('status', $qb->createNamedParameter(TaskInterface::RUNNING, Connection::PARAM_INT)),
                $qb->expr()->gt('ttl', 0)
            )
            ->orderBy('uid', 'ASC')
            ->setMaxResults(500)
            ->executeQuery()
            ->fetchAllAssociative();
        // last_run is a SQL datetime, so the ttl comparison is done in PHP on the (few) running rows
        $stuck = [];
        foreach ($rows as $row) {
            $lastRun = $this->toTimestamp($row['last_run'] ?? null);
            if ($lastRun !== null && $lastRun + (int)$row['ttl'] < $now) {
                $stuck[] = $row;
                if (count($stuck) >= $limit) {
                    break;
                }
            }
        }
        return $stuck;
    }

    private function toTimestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false ? null : $ts;
    }

    /**
     * Latest created tasks (no `data` column).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findLatest(int $limit = 10): array
    {
        $qb = $this->queryBuilder();
        return $qb->select(...self::LIST_COLUMNS)
            ->from(self::TABLE)
            ->orderBy('crdate', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Number of finished / failed / terminated tasks last changed before $before, i.e. what
     * `taskqueue:delete-tasks` would remove.
     */
    public function countCleanupCandidates(int $before): int
    {
        $qb = $this->queryBuilder();
        return (int)$qb->addSelectLiteral('COUNT(*)')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->in('status', $qb->createNamedParameter([TaskInterface::FINISHED, TaskInterface::FAILED, TaskInterface::TERMINATED], Connection::PARAM_INT_ARRAY)),
                $qb->expr()->lt('tstamp', $qb->createNamedParameter($before, Connection::PARAM_INT))
            )
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Number of tasks with the given status whose tstamp is at or after $since.
     */
    public function countByStatusSince(int $status, int $since): int
    {
        $qb = $this->queryBuilder();
        return (int)$qb->addSelectLiteral('COUNT(*)')
            ->from(self::TABLE)
            ->where(
                $qb->expr()->eq('status', $qb->createNamedParameter($status, Connection::PARAM_INT)),
                $qb->expr()->gte('tstamp', $qb->createNamedParameter($since, Connection::PARAM_INT))
            )
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Timestamp of the last task that finished (tstamp is the only finish time available).
     */
    public function lastFinishedAt(): ?int
    {
        $qb = $this->queryBuilder();
        $value = $qb->addSelectLiteral('MAX(tstamp)')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('status', $qb->createNamedParameter(TaskInterface::FINISHED, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
        return $value === false || $value === null ? null : (int)$value;
    }

    /**
     * Removes all tasks with the given status using a single DELETE (no object hydration).
     */
    public function deleteByStatus(int $status): int
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE)->delete(self::TABLE, ['status' => $status]);
    }

    private function runnableWaitingConstraint(\TYPO3\CMS\Core\Database\Query\QueryBuilder $qb, int $now): \TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression
    {
        return $qb->expr()->and(
            $qb->expr()->in('status', $qb->createNamedParameter([TaskInterface::WAITING, TaskInterface::RETRY], Connection::PARAM_INT_ARRAY)),
            $qb->expr()->lte('start_date', $qb->createNamedParameter($now, Connection::PARAM_INT))
        );
    }

    private function emptyNameRow(string $name): array
    {
        return [
            'name' => $name,
            'counts' => array_fill_keys(range(TaskInterface::WAITING, TaskInterface::DEFERRED), 0),
            'finishedSince' => 0,
            'failedSince' => 0,
            'oldestWaiting' => null,
        ];
    }

    private function queryBuilder(): \TYPO3\CMS\Core\Database\Query\QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll()->add(new \TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction());
        return $qb;
    }
}
