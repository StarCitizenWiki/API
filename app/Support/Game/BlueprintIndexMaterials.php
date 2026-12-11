<?php

declare(strict_types=1);

namespace App\Support\Game;

use App\Models\Game\BlueprintData;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class BlueprintIndexMaterials
{
    /** @param Collection<int, BlueprintData> $blueprints */
    public static function load(Collection $blueprints): void
    {
        $ids = $blueprints->modelKeys();
        if ($ids === []) {
            return;
        }

        $ingredients = self::materials('game_blueprint_data_ingredients', $ids)->get();
        $rawUuids = [];
        if ($ingredients->isNotEmpty()) {
            $rawVersions = DB::table('game_commodities')
                ->whereIn('refined_version_uuid', $ingredients->pluck('uuid')->unique()->all())
                ->get(['id', 'uuid', 'refined_version_uuid']);

            foreach ($rawVersions as $raw) {
                $rawUuids[$raw->refined_version_uuid] ??= $raw->uuid;
            }
        }

        foreach ($ingredients as $ingredient) {
            $ingredient->raw_uuid = $rawUuids[$ingredient->uuid] ?? null;
        }
        $ingredientsByBlueprint = $ingredients->groupBy('blueprint_data_id');
        $returnsByBlueprint = self::materials('game_blueprint_data_dismantle_returns', $ids)
            ->addSelect('game_blueprint_data_dismantle_returns.quantity_scu')
            ->get()
            ->groupBy('blueprint_data_id');

        $empty = collect();
        foreach ($blueprints as $blueprint) {
            $blueprint->setRelation('indexIngredients', $ingredientsByBlueprint->get($blueprint->id, $empty));
            $blueprint->setRelation('indexDismantleReturns', $returnsByBlueprint->get($blueprint->id, $empty));
        }
    }

    /** @param list<int> $ids */
    private static function materials(string $pivot, array $ids): Builder
    {
        return DB::table('game_commodities')
            ->join($pivot, 'game_commodities.id', '=', $pivot.'.resource_type_id')
            ->whereIntegerInRaw($pivot.'.blueprint_data_id', $ids)
            ->select(['game_commodities.id', 'game_commodities.uuid', 'game_commodities.name', $pivot.'.blueprint_data_id']);
    }
}
