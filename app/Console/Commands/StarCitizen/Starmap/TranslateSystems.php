<?php

declare(strict_types=1);

namespace App\Console\Commands\StarCitizen\Starmap;

use Illuminate\Console\Command;

class TranslateSystems extends Command
{
    /**
     * @var string
     */
    protected $signature = 'starmap:translate-systems';

    /**
     * @var string
     */
    protected $description = 'Translate all Starsystems using DeepL';

    public function handle(): int
    {
        $this->info('Dispatching Systems Translation');

        dispatch(new \App\Jobs\StarCitizen\Starmap\Translate\TranslateSystems);

        return 0;
    }
}
