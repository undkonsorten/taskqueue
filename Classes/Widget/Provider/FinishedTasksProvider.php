<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Widget\Provider;

use Undkonsorten\Taskqueue\Domain\Model\TaskInterface;

class FinishedTasksProvider extends AbstractTaskqueueProvider
{
    protected string $color = '#3b9150';

    /**
     * @var string
     */
    protected $title = 'Finished tasks by entry date';

    protected $datefield = 'crdate';

    protected $status = TaskInterface::FINISHED;

}
