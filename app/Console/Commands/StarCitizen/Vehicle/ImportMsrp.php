<?php

namespace App\Console\Commands\StarCitizen\Vehicle;

use App\Jobs\StarCitizen\Vehicle\ImportMsrp as ImportMsrpJob;
use Illuminate\Console\Command;

class ImportMsrp extends Command
{
    /**
     * @var string
     */
    protected $signature = 'vehicles:import-msrp';

    /**
     * @var string
     */
    protected $description = 'Import all MSRPs by requesting the pledge-store upgrade api endpoint';

    public function handle(): int
    {
        $this->info('Requesting MSRPs');

        ImportMsrpJob::dispatch();

        return 0;
    }
}
