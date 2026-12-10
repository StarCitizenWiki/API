<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Models\Game\ItemData;
use App\Services\ItemVariantResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ComputeItemSetItems implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const array SET_PARTS = ['helmet', 'core', 'arms', 'legs', 'backpack'];

    public function __construct(private readonly int $gameVersionId) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            new ItemData()->setItems()->newPivot()->newQuery()
                ->whereIn('item_data_id', ItemData::query()
                    ->where('game_version_id', $this->gameVersionId)
                    ->select('id'))
                ->delete();

            $lineParsed = $this->computeLineSetItems();

            $this->computeStemSwapSetItems($lineParsed);
        });
    }

    /**
     * @return array<int, true>
     */
    private function computeLineSetItems(): array
    {
        $resolver = new ItemVariantResolver($this->gameVersionId);
        [$families, $display] = $resolver->armorLineFamilies();

        $lineParsed = [];
        $items = [];
        $byColorway = [];

        foreach ($families as $lineKey => $members) {
            $line = $display[$lineKey];

            foreach ($members as $itemData) {
                if (ItemVariantResolver::isCrossLaneArmorSpelling($itemData->classification, $itemData->name)) {
                    continue;
                }

                $lineParsed[$itemData->id] = true;
                $items[$itemData->id] = $itemData;

                $colorway = ItemVariantResolver::armorColorway($itemData->classification, $itemData->name, $line);

                $colorwayKey = ($colorway === null || $colorway === '' || strcasecmp((string) $colorway, 'Base') === 0)
                    ? 'base'
                    : mb_strtolower((string) $colorway);

                $byColorway[$lineKey.'|'.$colorwayKey][] = $itemData;
            }
        }

        $primary = [];

        foreach ($byColorway as $members) {
            foreach ($members as $member) {
                foreach ($members as $partner) {
                    if ($member->id !== $partner->id
                        && $member->classification !== $partner->classification) {
                        $primary[$member->id][$partner->classification][] = $partner;
                    }
                }
            }
        }

        $classificationForPart = [];

        foreach (ItemVariantResolver::ARMOR_LANE_SLOT as $classification => $slotWord) {
            $classificationForPart[strtolower($slotWord)] = $classification;
        }

        $partOf = function (?string $className): ?string {
            foreach (self::SET_PARTS as $part) {
                if ($className !== null && str_contains($className, '_'.$part.'_')) {
                    return $part;
                }
            }

            return null;
        };

        $laneParts = array_values(array_map(
            static fn (string $slotWord): string => strtolower($slotWord),
            ItemVariantResolver::ARMOR_LANE_SLOT
        ));

        $remainderOf = function (?string $className) use ($laneParts): ?array {
            $segments = $className !== null ? explode('_', $className) : [];
            $partIndex = null;

            foreach ($segments as $index => $segment) {
                if (in_array($segment, $laneParts, true)) {
                    $partIndex = $index;

                    break;
                }
            }

            return $partIndex !== null ? array_slice($segments, $partIndex + 1) : null;
        };

        $swapLookup = ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn('classification', array_keys(ItemVariantResolver::ARMOR_LANE_SLOT))
            ->where('is_player_relevant', true)
            ->whereNotNull('class_name')
            ->get(['id', 'class_name', 'name', 'classification'])
            ->keyBy('class_name');

        $isLinkable = static fn (?ItemData $candidate): bool => $candidate !== null
            && ! ItemVariantResolver::isCrossLaneArmorSpelling($candidate->classification, $candidate->name);

        $inserts = [];

        foreach ($items as $item) {
            $itemPart = $partOf($item->class_name);
            $itemWords = preg_split('/[\s\/]+/u', (string) $item->name) ?: [];

            foreach (self::SET_PARTS as $part) {
                $classification = $classificationForPart[$part] ?? null;

                if ($classification === null) {
                    continue;
                }

                $lane = array_values(array_filter(
                    $primary[$item->id][$classification] ?? [],
                    $isLinkable
                ));

                if ($lane !== []) {
                    $itemRemainder = $remainderOf($item->class_name);

                    usort($lane, function (ItemData $a, ItemData $b) use ($itemRemainder, $remainderOf, $itemWords): int {
                        $rank = function (ItemData $c) use ($itemRemainder, $remainderOf, $itemWords): array {
                            $r = $remainderOf($c->class_name);
                            $words = preg_split('/[\s\/]+/u', (string) $c->name) ?: [];

                            return [
                                ($r !== null && $itemRemainder !== null && $r === $itemRemainder) ? 0 : 1,
                                -count(array_intersect($itemWords, $words)),
                                ($r !== null && preg_match('/^(?:\d+)(?:_(\d+))*$/', implode('_', $r)) === 1) ? 0 : 1,
                                $r !== null ? implode('_', $r) : '',
                            ];
                        };

                        return $rank($a) <=> $rank($b);
                    });

                    $inserts[] = [
                        'item_data_id' => $item->id,
                        'set_item_data_id' => $lane[0]->id,
                    ];

                    continue;
                }

                if ($itemPart === null || $part === $itemPart) {
                    continue;
                }

                $expected = Str::replaceFirst('_'.$itemPart.'_', '_'.$part.'_', (string) $item->class_name);
                $found = $swapLookup[$expected] ?? null;

                if ($isLinkable($found) && $found->id !== $item->id) {
                    $inserts[] = [
                        'item_data_id' => $item->id,
                        'set_item_data_id' => $found->id,
                    ];
                }
            }
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            new ItemData()->setItems()->newPivot()->newQuery()->insert($chunk);
        }

        return $lineParsed;
    }

    /**
     * @param  array<int, true>  $lineParsed
     */
    private function computeStemSwapSetItems(array $lineParsed): void
    {
        ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->where('is_player_relevant', true)
            ->whereNotNull('class_name')
            ->select(['id', 'class_name', 'name', 'classification'])
            ->chunkById(500, function (Collection $items) use ($lineParsed): void {
                $parts = self::SET_PARTS;
                $candidates = [];

                foreach ($items as $itemData) {
                    if (isset($lineParsed[$itemData->id])
                        || ItemVariantResolver::isCrossLaneArmorSpelling($itemData->classification, $itemData->name)) {
                        continue;
                    }

                    $currentPart = null;

                    foreach ($parts as $part) {
                        if (str_contains((string) $itemData->class_name, '_'.$part.'_')) {
                            $currentPart = $part;

                            break;
                        }
                    }

                    if ($currentPart === null) {
                        continue;
                    }

                    foreach ($parts as $part) {
                        if ($part === $currentPart) {
                            continue;
                        }

                        $candidates[] = [
                            'item_data_id' => $itemData->id,
                            'candidate_class_name' => Str::replaceFirst('_'.$currentPart.'_', '_'.$part.'_', (string) $itemData->class_name),
                        ];
                    }
                }

                if ($candidates === []) {
                    return;
                }

                $classNames = array_column($candidates, 'candidate_class_name');

                $lookup = ItemData::query()
                    ->whereIn('class_name', $classNames)
                    ->where('game_version_id', $this->gameVersionId)
                    ->pluck('id', 'class_name');

                $inserts = [];

                foreach ($candidates as $candidate) {
                    $found = $lookup[$candidate['candidate_class_name']] ?? null;

                    if ($found !== null && $found !== $candidate['item_data_id']) {
                        $inserts[] = [
                            'item_data_id' => $candidate['item_data_id'],
                            'set_item_data_id' => $found,
                        ];
                    }
                }

                if ($inserts !== []) {
                    new ItemData()->setItems()->newPivot()->newQuery()->insert($inserts);
                }
            });
    }
}
