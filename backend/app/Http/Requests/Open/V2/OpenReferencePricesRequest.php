<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

class OpenReferencePricesRequest extends OpenProductIdsRequest
{
    protected function maxIds(): int
    {
        return 50;
    }
}
