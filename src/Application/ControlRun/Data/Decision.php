<?php

declare(strict_types=1);

namespace App\Application\ControlRun\Data;

final readonly class Decision
{
    public function __construct(public string $id, public string $action, public mixed $result)
    {
    }
}
