<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Widget\Provider;

class IncomingTasksProvider extends AbstractTaskqueueProvider
{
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
