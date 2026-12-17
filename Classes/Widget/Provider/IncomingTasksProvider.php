<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Widget\Provider;

class IncomingTasksProvider extends AbstractTaskqueueProvider
{
    protected string $color = '#2f7fd1';

    /**
     * @var string
     */
    protected $title = 'Tasks incoming';

    protected $datefield = 'crdate';

    #[\Override]
    protected function getNumberOfTasksPerDay(int $start, int $end): array
    {
        return $this->countPerDay($start, $end, []);
    }

}
