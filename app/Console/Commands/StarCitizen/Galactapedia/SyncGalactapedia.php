<?php

declare(strict_types=1);

namespace App\Console\Commands\StarCitizen\Galactapedia;

use App\Jobs\StarCitizen\Galactapedia\Sync\SyncGalactapedia as SyncGalactapediaJob;
use Illuminate\Console\Command;

class SyncGalactapedia extends Command
{
    /**
     * @var string
     */
    protected $signature = 'galactapedia:sync';

    /**
     * @var string
     */
    protected $description = 'Sync Galactapedia categories, articles, and properties.';

    public function handle(): int
    {
        $this->info('Dispatching Galactapedia Sync');

        SyncGalactapediaJob::dispatch();

        return Command::SUCCESS;
    }
}
