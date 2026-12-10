<?php

namespace App\Console\Commands\StarCitizen\Vehicle;

use Illuminate\Console\Command;

class ImportLoaner extends Command
{
    /**
     * @var string
     */
    protected $signature = 'vehicles:import-loaner';

    /**
     * @var string
     */
    protected $description = 'Import all Loaners';

    public function handle(): int
    {
        $this->info('Importing Loaners');

        \App\Jobs\StarCitizen\Vehicle\ImportLoaner::dispatch();

        return 0;
    }
}
