<?php

declare(strict_types=1);

use Turnout\Kernel;

require __DIR__ . '/../vendor/autoload.php';

Kernel::boot(dirname(__DIR__))->serve();
