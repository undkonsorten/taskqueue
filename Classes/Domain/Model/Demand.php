<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Domain\Model;

use TYPO3\CMS\Extbase\DomainObject\AbstractValueObject;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;

class Demand extends AbstractValueObject
{
    /**
     * @var int|null
     */
    protected ?int $status = null;

    protected ?string $orderBy = null;

    protected string $orderDirection = QueryInterface::ORDER_ASCENDING;

    /**
     * Task property the date range applies to, one of the DATE_FIELDS.
     */
    protected string $dateField = self::DATE_FIELD_CREATED;

    /**
     * Inclusive start day of the date range, formatted Y-m-d (as submitted by <input type="date">).
     */
    protected ?string $dateFrom = null;

    /**
     * Inclusive end day of the date range, formatted Y-m-d.
     */
    protected ?string $dateTill = null;

    public const DATE_FIELD_CREATED = 'crdate';
    public const DATE_FIELD_LAST_RUN = 'lastRun';
    public const DATE_FIELDS = [self::DATE_FIELD_CREATED, self::DATE_FIELD_LAST_RUN];

    /**
     * Sortable columns whose first click sorts descending (newest first).
     */
    public const DESCENDING_FIRST_PROPERTIES = ['crdate', 'lastRun'];

    /**
     * @return int|null
     */
    public function getStatus(): ?int
    {
        return $this->status;
    }

    /**
     * @param int|null $status
     */
    public function setStatus(?int $status): void
    {
        $this->status = $status;
    }

    public function getOrderBy(): ?string
    {
        return $this->orderBy;
    }

    public function setOrderBy(?string $orderBy): void
    {
        $this->orderBy = $orderBy;
    }

    public function getOrderDirection(): string
    {
        return $this->orderDirection;
    }

    public function setOrderDirection(string $orderDirection): void
    {
        $this->orderDirection = $orderDirection;
    }

    public function getDateField(): string
    {
        return $this->dateField;
    }

    public function setDateField(string $dateField): void
    {
        $this->dateField = in_array($dateField, self::DATE_FIELDS, true) ? $dateField : self::DATE_FIELD_CREATED;
    }

    public function getDateFrom(): ?string
    {
        return $this->dateFrom;
    }

    public function setDateFrom(?string $dateFrom): void
    {
        $this->dateFrom = self::normalizeDay($dateFrom);
    }

    public function getDateTill(): ?string
    {
        return $this->dateTill;
    }

    public function setDateTill(?string $dateTill): void
    {
        $this->dateTill = self::normalizeDay($dateTill);
    }

    /**
     * Returns a valid Y-m-d day or null for empty/invalid input.
     */
    protected static function normalizeDay(?string $day): ?string
    {
        if ($day === null || trim($day) === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($day));
        return $date !== false && $date->format('Y-m-d') === trim($day) ? $date->format('Y-m-d') : null;
    }

    /**
     * Whether any filter (status or date range) is active, i.e. there is something to reset.
     */
    public function hasFilter(): bool
    {
        return $this->status !== null || $this->dateFrom !== null || $this->dateTill !== null;
    }

    /**
     * Returns a clone of this demand with the sort order replaced, leaving the filters untouched.
     */
    public function withOrder(?string $property, string $direction): self
    {
        $clone = clone $this;
        $clone->orderBy = $property;
        $clone->orderDirection = $direction;
        return $clone;
    }

    /**
     * The direction a column header link should sort by next: flips the current direction when
     * the given property is already the active sort column. Otherwise a click starts descending
     * for the date columns (newest first) and ascending for all other columns.
     */
    public function getToggledDirectionFor(string $property): string
    {
        if ($this->orderBy === $property) {
            return $this->orderDirection === QueryInterface::ORDER_ASCENDING
                ? QueryInterface::ORDER_DESCENDING
                : QueryInterface::ORDER_ASCENDING;
        }
        return in_array($property, self::DESCENDING_FIRST_PROPERTIES, true)
            ? QueryInterface::ORDER_DESCENDING
            : QueryInterface::ORDER_ASCENDING;
    }
}
