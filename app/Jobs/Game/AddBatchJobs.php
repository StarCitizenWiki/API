<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class AddBatchJobs implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** @param Collection<int, ShouldQueue> $jobs */
    public function __construct(private readonly Collection $jobs) {}

    public function handle(): void
    {
        $batch = $this->batch();

        if ($batch->cancelled()) {
            return;
        }

        $batch->add($this->jobs->values());
    }
}
