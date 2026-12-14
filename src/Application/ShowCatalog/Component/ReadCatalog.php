<?php

declare(strict_types=1);

namespace App\Application\ShowCatalog\Component;

use App\Application\ShowCatalog\Data\CatalogQuery;
use App\Application\ShowCatalog\Data\CatalogView;
use App\Domain\Catalog;

/** The catalog as it is now. It can be unreadable: that throws. */
final readonly class ReadCatalog
{
    public function __construct(private Catalog $catalog)
    {
    }

    public function __invoke(CatalogQuery $query): CatalogView
    {
        return new CatalogView($this->catalog->tools(), $this->catalog->events());
    }
}
