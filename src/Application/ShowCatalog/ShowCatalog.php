<?php

declare(strict_types=1);

namespace App\Application\ShowCatalog;

use App\Application\ShowCatalog\Component\ReadCatalog;
use App\Application\ShowCatalog\Data\CatalogQuery;
use App\Application\ShowCatalog\Data\CatalogView;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: what rules can use, the tools to call and the events to start on or wait for. */
final readonly class ShowCatalog
{
    /** @return Pipeline<CatalogQuery, CatalogView, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(CatalogQuery::class, 'Show catalog')->pipe(ReadCatalog::class);
    }
}
