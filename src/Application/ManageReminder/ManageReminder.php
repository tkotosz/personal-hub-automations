<?php

declare(strict_types=1);

namespace App\Application\ManageReminder;

use App\Application\ManageReminder\Component\Manage;
use App\Application\ManageReminder\Data\Request;
use App\Application\ManageReminder\Data\Result;
use App\Domain\InvalidRule;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

final readonly class ManageReminder
{
    /** @return Pipeline<Request,Result,InvalidRule|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Request::class, 'ManageReminder')->pipe(Manage::class);
    }
}
