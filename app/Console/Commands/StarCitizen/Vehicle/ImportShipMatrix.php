<?php

declare(strict_types=1);

namespace App\Console\Commands\StarCitizen\Vehicle;

use App\Jobs\StarCitizen\Vehicle\ImportShipMatrix as ImportShipMatrixJob;
use Illuminate\Console\Command;

class ImportShipMatrix extends Command
{
    /**
     * @var string
     */
    protected $signature = 'vehicles:import-ship-matrix';

    /**
     * @var string
     */
    protected $description = 'Download the latest ship matrix and import it into the database';

    public function handle(): int
    {
        $this->info('Dispatching Ship Matrix Download and Import Job');

        ImportShipMatrixJob::dispatch();

        return 0;
    }
}
