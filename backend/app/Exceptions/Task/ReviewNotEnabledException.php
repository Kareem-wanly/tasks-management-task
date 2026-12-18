<?php

declare(strict_types=1);

namespace App\Exceptions\Task;

use App\Exceptions\BusinessException;

/**
 * Bitrix24 has no review step on a task without TASK_CONTROL: "complete"
 * would close it instead of sending it for review.
 */
final class ReviewNotEnabledException extends BusinessException
{
    public function __construct()
    {
        parent::__construct('This task has no review step in Bitrix24. Turn on the review after completion in its Bitrix24 settings, or complete it.');
    }
}
