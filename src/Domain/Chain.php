<?php

declare(strict_types=1);

namespace App\Domain;

use Closure;

/**
 * The chain a run belongs to: what started it, what it does and what that leads to share one
 * trace. A run's steps are taken up later, in rounds of the worker, so the run keeps its trace.
 */
interface Chain
{
    /** The trace of the work going on now (a W3C `traceparent`); null when nothing is traced. */
    public function current(): ?string;

    /**
     * Does the work inside that trace; without one, in a new trace of its own.
     *
     * @template T
     * @param Closure(): T $work what it throws is thrown on
     * @return T
     */
    public function within(?string $trace, Closure $work): mixed;
}
