<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Widget\Provider;

use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;

class TaskThroughputProvider extends AbstractTaskqueueProvider
{
    protected string $color = '#8b6fd6';

    /**
     * @var string
     */
    protected $title = 'Tasks throughput';

    protected $datefield = 'tstamp';

    protected $status = TaskInterface::FINISHED;

}
