<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Models\Game\ItemData;
use App\Models\Game\VariantGroup;
use App\Models\Game\VariantGroupItem;
use App\Services\ItemVariantResolver;
use App\Services\SetTagTaxonomy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ComputeItemVariantGroups implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const int CHUNK_SIZE = 250;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(
        private readonly int $gameVersionId,
    ) {}

    public function handle(): void
    {
        $resolver = new ItemVariantResolver($this->gameVersionId, SetTagTaxonomy::fromDatabaseSnapshot());

        $this->computeVariantGroups($resolver);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Compute item variant groups job failed', [
            'game_version_id' => $this->gameVersionId,
            'message' => $exception->getMessage(),
        ]);
    }

    private function computeVariantGroups(ItemVariantResolver $resolver): void
    {
        DB::transaction(function () use ($resolver): void {
            $hadPreviousGroups = VariantGroup::query()
                ->where('game_version_id', $this->gameVersionId)
                ->exists();

            VariantGroup::query()
                ->where('game_version_id', $this->gameVersionId)
                ->delete();

            $processedIds = [];
            $baseIds = [];

            $visit = function (Collection $items) use ($resolver, &$processedIds, &$baseIds): void {
                $members = [];
                $setNames = [];
                foreach ($items as $itemData) {
                    if (isset($processedIds[$itemData->id])) {
                        continue;
                    }

                    $group = array_values(array_filter(
                        $resolver->resolveGroup($itemData),
                        function (ItemData $member) use ($processedIds): bool {
                            if (isset($processedIds[$member->id])
                                || ! $member->is_player_relevant
                                || self::isExcludedVariant($member)) {
                                return false;
                            }

                            if (ItemVariantResolver::isCrossLaneArmorSpelling($member->classification, $member->name)) {
                                Log::info('Dropped cross-lane armor spelling from variant group', [
                                    'class_name' => $member->class_name,
                                    'name' => $member->name,
                                    'classification' => $member->classification,
                                ]);

                                return false;
                            }

                            return true;
                        }
                    ));

                    if (count($group) < 2) {
                        $baseIds[$itemData->id] = null;

                        continue;
                    }

                    $base = $resolver->resolveBaseForGroup($group);

                    [$setName, $variantNames] = $this->resolveGroupNames($resolver, $group, $base);
                    $slot = count($setNames);
                    $setNames[] = $setName;

                    foreach ($group as $sortOrder => $member) {
                        $id = $member->id;
                        $isBase = $id === $base->id;
                        $processedIds[$id] = true;
                        $baseIds[$id] = $isBase ? null : $base->id;
                        $members[] = [
                            'group_slot' => $slot,
                            'item_data_id' => $id,
                            'variant_name' => $this->resolveVariantName($member, $variantNames),
                            'sort_order' => $sortOrder,
                            'is_base' => $isBase,
                        ];
                    }
                }

                $this->insertGroups($setNames, $members);
                $resolver->clearCaches();
            };

            $items = $resolver->indexCandidates();
            if ($items === null) {
                $resolver->candidates()->where('is_player_relevant', true)->chunkById(self::CHUNK_SIZE, $visit);
            } else {
                foreach (array_chunk($items, self::CHUNK_SIZE) as $chunk) {
                    $visit(collect($chunk));
                }
            }

            $this->syncBaseIds($baseIds, $hadPreviousGroups);
        });
    }

    /** @param list<string|null> $setNames */
    private function insertGroups(array $setNames, array $members): void
    {
        if ($setNames === []) {
            return;
        }

        $ids = [];
        foreach ($setNames as $slot => $name) {
            $ids[$slot] = VariantGroup::query()->create([
                'game_version_id' => $this->gameVersionId,
                'set_name' => $name,
            ])->id;
        }

        foreach ($members as &$member) {
            $member['variant_group_id'] = $ids[$member['group_slot']];
            unset($member['group_slot']);
        }
        unset($member);

        foreach (array_chunk($members, 1000) as $chunk) {
            VariantGroupItem::query()->insert($chunk);
        }
    }

    /**
     * @param  array<int, ItemData>  $group
     * @return array{0: string|null, 1: array<string, string>}
     */
    private function resolveGroupNames(ItemVariantResolver $resolver, array $group, ItemData $base): array
    {
        $names = array_map(static fn (ItemData $item): string => $item->name ?? '', $group);
        $baseInfo = ['uuid' => $base->item->uuid ?? '', 'name' => $base->name ?? '', 'classification' => $base->classification];
        $groupInfo = array_map(static fn (ItemData $item): array => ['uuid' => $item->item->uuid ?? '', 'name' => $item->name ?? '', 'classification' => $item->classification], $group);

        $line = null;

        foreach ($group as $item) {
            $memberLine = $resolver->resolveArmorLine($item);

            if ($memberLine === null) {
                continue;
            }

            if ($line !== null && mb_strtolower($memberLine) !== mb_strtolower($line)) {
                $line = null;

                break;
            }

            $line ??= $memberLine;
        }

        $setName = $line ?? $resolver->resolveSetNameFromEntityTags($group) ?? $this->deriveSetNameFromMemberNames($group, $names);
        [, $variantNames] = ItemVariantResolver::computeSetNameAndVariantNames($names, $baseInfo, $groupInfo, $setName);

        return [$setName, $variantNames];
    }

    /**
     * @param  array<int, ItemData>  $group
     * @param  array<int, string>  $names
     */
    private function deriveSetNameFromMemberNames(array $group, array $names): ?string
    {
        $classification = (string) ($group[0]->classification ?? '');

        $namePrefixLane = $classification === 'Ship.Paints'
            || str_starts_with($classification, 'FPS.Clothing.')
            || str_starts_with($classification, 'Char.Clothing.');

        if (! $namePrefixLane) {
            return null;
        }

        return ItemVariantResolver::deriveSetNameFromNames($names);
    }

    /** @param array<string, string> $variantNames */
    private function resolveVariantName(ItemData $itemData, array $variantNames): ?string
    {
        $variantName = ItemVariantResolver::normalizeVariantName($variantNames[$itemData->item->uuid ?? ''] ?? null);

        if ($variantName === 'Base' && str_starts_with((string) $itemData->classification, 'Ship.')) {
            return $itemData->name;
        }

        return $variantName;
    }

    /** @param array<int, int|null> $baseIds */
    private function syncBaseIds(array $baseIds, bool $clearStale): void
    {
        $now = now();
        ItemData::query()->where('game_version_id', $this->gameVersionId)->select(['id', 'base_id'])
            ->chunkById(1000, static function (Collection $items) use ($baseIds, $clearStale, $now): void {
                $changed = $byBase = [];
                foreach ($items as $item) {
                    if (! $clearStale && ! array_key_exists($item->id, $baseIds)) {
                        continue;
                    }
                    $baseId = $baseIds[$item->id] ?? null;
                    if ($item->base_id === $baseId) {
                        continue;
                    }

                    $changed[] = $item->id;
                    $byBase[$baseId ?? ''][] = $item->id;
                }

                if ($changed !== []) {
                    ItemData::query()->whereKey($changed)->lockForDerivedUpdate()->pluck('id');
                }
                foreach ($byBase as $baseId => $ids) {
                    ItemData::query()->whereKey($ids)
                        ->update(['base_id' => $baseId === '' ? null : $baseId, 'updated_at' => $now]);
                }
            });
    }

    private static function isExcludedVariant(ItemData $member): bool
    {
        $className = $member->class_name ?? '';

        return str_ends_with($className, '_Cutlass_Steel');
    }
}
