<?php

declare(strict_types=1);

namespace App\Products\Import;

enum ImportMode: string
{
    /** Every product is imported completely. */
    case Full = 'full';

    /** Must-update products completely, all others only price & stock. */
    case PriceAndStock = 'price-and-stock';
}
