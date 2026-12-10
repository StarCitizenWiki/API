<?php

declare(strict_types=1);

namespace App\Console\Commands\StarCitizen\Starmap;

use App\Jobs\StarCitizen\Starmap\Sync\SyncStarmap as SyncStarmapJob;
use Illuminate\Console\Command;

class SyncStarmap extends Command
{
    /**
     * @var string
     */
    protected $signature = 'starmap:sync';

    /**
     * @var string
     */
    protected $description = 'Downloads and imports the latest starmap';

    public function handle(): int
    {
        $this->info('Dispatching Starmap Sync');

        SyncStarmapJob::dispatch();

        return 0;
    }
}
