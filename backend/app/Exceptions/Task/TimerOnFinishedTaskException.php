<?php

declare(strict_types=1);

namespace App\Exceptions\Task;

use App\Exceptions\BusinessException;

/**
 * As in Bitrix24, a completed task has no timer until it is reopened. Time
 * can still be added by hand.
 */
final class TimerOnFinishedTaskException extends BusinessException
{
    public function __construct()
    {
        parent::__construct('Reopen the task to start its timer.');
    }
}
