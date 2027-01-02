<?php

declare(strict_types=1);

use App\Jobs\Rsi\CommLink\Import\ImportCommLink;
use App\Jobs\Rsi\CommLink\Import\ImportCommLinks;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

it('batches one import per comm link directory on the selected queue and uses finally callbacks', function (int $modifiedFolderTime, ?string $queue): void {
    Storage::fake('comm_links');
    Bus::fake();

    Storage::disk('comm_links')->put('12663/2020-01-01_000000.html', '<html></html>');
    Storage::disk('comm_links')->put('12664/2020-01-02_000000.html', '<html></html>');

    $import = new ImportCommLinks($modifiedFolderTime);
    $import->handle();

    expect($import->queue)->toBe($queue);

    Bus::assertBatched(function (PendingBatch $batch) use ($queue): bool {
        return $batch->queue() === $queue
            && $batch->jobs->count() === 2
            && $batch->jobs->first() instanceof ImportCommLink
            && $batch->finallyCallbacks() !== []
            && $batch->thenCallbacks() === [];
    });
})->with([
    'full import uses expensive' => [-1, 'expensive'],
    'recent import uses the default' => [30, null],
]);

it('does not dispatch a batch without comm link directories', function (): void {
    Storage::fake('comm_links');
    Bus::fake();

    (new ImportCommLinks(-1))->handle();

    Bus::assertNothingBatched();
});
