<?php

namespace App\Services\Events;

use Carbon\CarbonInterface;

interface AnnualEventDefinition extends EventDefinition
{
    public function occurrenceStartsAt(): CarbonInterface;
}
