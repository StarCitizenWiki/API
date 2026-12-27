<?php

declare(strict_types=1);

namespace App\Jobs\Game\Concerns;

use App\Models\Game\GameVersion;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

trait UexPriceJobDefaults
{
    protected const int THROTTLE_MICROSECONDS = 200_000;

    protected function prepareVersionFilter(): bool
    {
        if ($this->batch()?->cancelled()) {
            return false;
        }

        $gameVersion = GameVersion::find($this->gameVersionId);

        if ($gameVersion === null) {
            $this->reportMissingGameVersion();

            return false;
        }

        $this->oldestVersionFamily = $this->resolveOldestVersionFamily($gameVersion->code);

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeUexRows(Response $response, string $source): array
    {
        $rows = $response->object(flags: JSON_THROW_ON_ERROR)->data ?? null;
        if (! is_array($rows) || ! array_all($rows, static fn (mixed $row): bool => is_object($row))) {
            throw new UnexpectedValueException("Invalid UEX data for {$source}");
        }

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    protected function reportMissingGameVersion(): void {}

    public function failed(Throwable $exception): void
    {
        Log::error($this->failedLogMessage(), [
            'game_version_id' => $this->gameVersionId,
            ...$this->failedLogContext(),
            'message' => $exception->getMessage(),
        ]);
    }

    abstract protected function failedLogMessage(): string;

    /**
     * @return array<string, mixed>
     */
    protected function failedLogContext(): array
    {
        return [];
    }
}
