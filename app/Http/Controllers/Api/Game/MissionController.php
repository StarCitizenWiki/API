<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Game;

use App\Attributes\CacheTag;
use App\Exceptions\NotFoundInVersionException;
use App\Http\Controllers\Api\Concerns\ComputesFacets;
use App\Http\Controllers\Controller;
use App\Http\Resources\Game\Concerns\ResolvesGameVersion;
use App\Http\Resources\Game\Mission\MissionIndexResource;
use App\Http\Resources\Game\Mission\MissionResource;
use App\Models\Game\Faction;
use App\Models\Game\Mission\Mission;
use App\Models\Game\Mission\MissionData;
use App\Rules\BooleanFilterValue;
use App\Rules\NumericFilterValue;
use App\Support\Filters\FilterCache;
use App\Support\Filters\FilterInput;
use App\Support\Filters\FilterValues;
use App\Support\QueryIdentifier;
use App\Support\QueryLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[CacheTag('missions')]
class MissionController extends Controller
{
    use ComputesFacets;
    use ResolvesGameVersion;

    #[OA\Get(
        path: '/api/missions',
        operationId: 'listMissions',
        description: 'Returns paginated missions for the requested or default game version. Results are grouped by mission variant key by default. Grouping is automatically disabled when filters are active unless filter[grouped]=true is set explicitly. Includes mission, game version, faction, and blueprint relationships.',
        summary: 'List Game Missions',
        tags: ['Missions'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/page'),
            new OA\Parameter(ref: '#/components/parameters/page_number'),
            new OA\Parameter(ref: '#/components/parameters/page_size'),
            new OA\Parameter(ref: '#/components/parameters/version'),
            new OA\Parameter(
                name: 'sort',
                description: 'Sort field. Prefix with "-" for descending. Supported: title, mission_giver, rank_index, reward_min, reward_max, time_to_complete_minutes, max_players_per_instance, reputation_amount.',
                in: 'query',
                schema: new OA\Schema(type: 'string', example: 'title')
            ),
            new OA\Parameter(name: 'filter[mission_giver]', description: 'Exact match on the mission giver NPC name. Example: `Citizens for Prosperity`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[faction]', description: 'Filter by faction name. Accepts comma-separated values. Example: `Headhunters`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[star_system]', description: 'Filter by star system name. Example: `Stanton`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[illegal]', description: 'Filter for missions marked as illegal. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[shareable]', description: 'Filter for shareable missions. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[once_only]', description: 'Filter for one-time-only missions. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[available_in_prison]', description: 'Filter for missions available while in prison. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[has_combat]', description: 'Filter for missions involving combat encounters. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[has_defend_objective]', description: 'Filter for missions with a defend objective. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[rank_index]', description: 'Filter by mission difficulty rank. Exact match; comma-separated values combine with OR. Example: `1,2`', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[has_prerequisites]', description: 'Filter for missions that have prerequisite requirements. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[min_enemies]', description: 'Minimum enemy count threshold. Example: `3`', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[max_enemies]', description: 'Maximum enemy count threshold. Example: `10`', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[reward_min]', description: 'Minimum reward in aUEC. Example: `5000`', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[reward_max]', description: 'Maximum reward in aUEC. Example: `50000`', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[title]', description: 'Partial match on mission title. Example: `Delivery`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[description]', description: 'Partial match on mission description. Example: `combat`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(
                name: 'filter[query]',
                description: 'Search across title, description, and debug name. Example: `delivery`',
                in: 'query',
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(name: 'filter[reward_scope]', description: 'Mission category scope. Example: `Bounty Hunter`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[has_blueprints]', description: 'Filter for missions that reward blueprints. Example: `true`', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[reputation_scope]', description: 'Reputation reward scope from ReputationGained data. Example: `FactionReputation`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[blueprint_name]', description: 'Filter by crafted item name from mission blueprint rewards. Example: `Arclight Pistol`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[location]', description: 'Filter by starmap location UUID. Example: `2bf56608-62ea-4d1a-9e9b-38377004dc1b`', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[grouped]', description: 'Control mission variant grouping. Defaults to true (grouped) when no filters are active, false (ungrouped) when filters are active. Set explicitly to true to keep grouping with filters, or false to always ungroup.', in: 'query', schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of missions',
                content: new OA\JsonContent(
                    examples: [
                        new OA\Examples(
                            example: 'delivery_mission_page',
                            summary: 'Search missions by query',
                            value: [
                                'data' => [
                                    ['uuid' => '00000000-0000-0000-0000-000000000000', 'title' => 'Delivery Contract', 'slug' => 'delivery-contract'],
                                ],
                                'links' => ['first' => 'https://api.star-citizen.wiki/api/missions?page[number]=1', 'last' => null, 'prev' => null, 'next' => null],
                                'meta' => ['current_page' => 1, 'per_page' => 30, 'total' => 1],
                            ],
                        ),
                    ],
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/mission_index')),
                        new OA\Property(property: 'links', ref: '#/components/schemas/pagination_links'),
                        new OA\Property(property: 'meta', ref: '#/components/schemas/pagination_meta'),
                    ],
                    type: 'object',
                )
            ),
            new OA\Response(response: 422, description: 'Invalid query parameters: unknown game version code or invalid filter value.', content: new OA\JsonContent(ref: '#/components/schemas/validation_error_response')),
        ]
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        FilterInput::validate($request, $this->filterInputRules());

        $groupedParam = $request->input('filter.grouped');

        if (is_array($groupedParam)) {
            $groupedParam = end($groupedParam);
        }

        if ($groupedParam !== null && $groupedParam !== '' && is_scalar($groupedParam)) {
            $grouped = filter_var($groupedParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
        } else {
            $hasActiveFilters = FilterCache::hasEffectiveFilters($request->input('filter', []), ['grouped']);
            $grouped = ! $hasActiveFilters;
        }

        $missions = $this->buildIndexQuery($request, $grouped)
            ->select([
                'id', 'mission_id', 'game_version_id', 'faction_id',
                'title', 'description', 'mission_giver', 'debug_name', 'generator_class', 'mission_key',
                'rank_index', 'illegal', 'shareable', 'once_only', 'has_combat', 'has_defend_objective',
                'enemy_count_min', 'enemy_count_max', 'reward_min', 'reward_max', 'reward_currency',
                'time_to_complete_minutes', 'star_systems', 'min_crime_stat', 'max_crime_stat',
                'available_in_prison', 'not_for_release', 'work_in_progress', 'max_players_per_instance',
                'reward_scope', 'reputation_amount',
            ])
            ->selectRaw(<<<'SQL'
                CASE WHEN jsonb_typeof(game_mission_data.data) = 'object' THEN (
                    SELECT jsonb_object_agg(key, value)
                    FROM jsonb_each(game_mission_data.data)
                    WHERE key IN (
                        'HaulingOrders', 'MinStanding', 'MaxStanding', 'Lifetime', 'Cooldown', 'Cost',
                        'ReputationGained', 'ReacceptAfterAbandoning', 'ReacceptAfterFailing', 'FailIfBecameCriminal'
                    )
                ) ELSE game_mission_data.data END AS data
                SQL)
            ->with(['mission', 'gameVersion', 'faction', 'blueprints.blueprint'])
            ->withCount('prerequisiteGroups')
            ->defaultSort('title')
            ->jsonPaginate()
            ->appends($request->query());

        if ($grouped) {
            $this->attachGroupedAggregates($missions->getCollection());
        }

        $factionUuids = $missions->getCollection()
            ->pluck('data')
            ->filter()
            ->map(static fn (array $data): ?array => Arr::get($data, 'ReputationGained'))
            ->filter()
            ->flatten(1)
            ->filter(static fn (mixed $entry): bool => is_array($entry) && str_contains($entry['Faction'] ?? '', 'UNINITIALIZED'))
            ->map(static fn (array $entry): ?string => $entry['FactionUUID'] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($factionUuids !== []) {
            MissionIndexResource::setFactionNameCache(
                Faction::query()->whereIn('uuid', $factionUuids)->pluck('name', 'uuid')->all(),
            );
        }

        return MissionIndexResource::collection($missions)
            ->additional([
                'meta' => [
                    'valid_relations' => [],
                    'deprecated_fields' => [
                        'game_version' => 'Use version field instead.',
                    ],
                ],
            ]);
    }

    #[OA\Get(
        path: '/api/missions/{mission}',
        operationId: 'getMission',
        description: 'Returns full details for a single mission, including chain relationships and associated items. Results are scoped to the requested or default game version.',
        summary: 'Get Mission Detail',
        tags: ['Missions'],
        parameters: [
            new OA\Parameter(
                name: 'mission',
                in: 'path',
                required: true,
                schema: new OA\Schema(
                    description: 'Mission slug or UUID',
                    type: 'string',
                    example: 'finishing-the-job-4',
                ),
            ),
            new OA\Parameter(ref: '#/components/parameters/version'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mission detail',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', ref: '#/components/schemas/mission'),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 404, description: 'Mission not found, or no data for the requested game version', content: new OA\JsonContent(ref: '#/components/schemas/not_found_in_version_error_response')),
            new OA\Response(response: 422, description: 'Unknown game version code.', content: new OA\JsonContent(ref: '#/components/schemas/validation_error_response')),
        ]
    )]
    public function show(Request $request, string $mission): MissionResource
    {
        $versionCode = $this->gameVersionCode();

        $missionModel = Mission::query()
            ->tap(fn (Builder $query) => QueryIdentifier::whereUuidOrSlug($query, $mission))
            ->first();

        if ($missionModel === null) {
            throw new NotFoundHttpException('No Mission found with the specified UUID.');
        }

        $missionData = MissionData::query()
            ->forRequestedOrDefaultVersion($versionCode)
            ->where('mission_id', $missionModel->id)
            ->with([
                'mission',
                'gameVersion',
                'faction',
                'faction.reputationRef.factionScope.standings',
                'starmapLocations.location',
                'blueprints.blueprint',
                'prerequisiteGroups.missions.linkedMissionData.mission',
                'prerequisiteGroups.tags',
                'unlockGroups.missions.linkedMissionData.mission',
                'rewardGroups.items.itemData.item',
            ])
            ->first();

        if ($missionData === null) {
            $availableVersions = $missionModel->versionsWithData();

            if ($availableVersions !== []) {
                $resolvedVersion = $this->gameVersion()->code;

                throw new NotFoundInVersionException(
                    $versionCode ?? $resolvedVersion,
                    $availableVersions,
                    sprintf('No Mission data found for game version "%s".', $resolvedVersion),
                );
            }

            throw new NotFoundHttpException('No Mission found for the requested game version.');
        }

        return new MissionResource($missionData)
            ->setValidIncludes([]);
    }

    #[OA\Get(
        path: '/api/missions/filters',
        operationId: 'listMissionFilters',
        description: 'Returns available filter facets for missions, scoped to the requested or default game version.',
        summary: 'Get Mission Filter Options',
        tags: ['Missions'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/version'),
            new OA\Parameter(name: 'filter[include_unreleased]', description: 'Include unreleased and work-in-progress missions', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[mission_giver]', description: 'Exact match on the mission giver NPC name. (see GET /api/missions/filters for valid values)', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[faction]', description: 'Filter by faction name. Accepts comma-separated values. (see GET /api/missions/filters for valid values)', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[star_system]', description: 'Filter by star system name. (see GET /api/missions/filters for valid values)', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[illegal]', description: 'Filter for missions marked as illegal', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[shareable]', description: 'Filter for shareable missions', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[once_only]', description: 'Filter for one-time-only missions', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[available_in_prison]', description: 'Filter for missions available while in prison', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[has_combat]', description: 'Filter for missions involving combat encounters', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[has_defend_objective]', description: 'Filter for missions with a defend objective', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[rank_index]', description: 'Filter by mission difficulty rank. Exact match; comma-separated values combine with OR.', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[has_prerequisites]', description: 'Filter for missions that have prerequisite requirements', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[min_enemies]', description: 'Minimum enemy count threshold', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[max_enemies]', description: 'Maximum enemy count threshold', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[reward_min]', description: 'Minimum reward in aUEC', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[reward_max]', description: 'Maximum reward in aUEC', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'filter[title]', description: 'Partial match on mission title', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[description]', description: 'Partial match on mission description', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[query]', description: 'Search across title, description, and debug name', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[reward_scope]', description: 'Mission category scope. (see GET /api/missions/filters for valid values)', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[has_blueprints]', description: 'Filter for missions that reward blueprints', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'filter[blueprint_name]', description: 'Filter by crafted item name from mission blueprint rewards. (see GET /api/missions/filters for valid values)', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[reputation_scope]', description: 'Reputation reward scope from ReputationGained data. (see GET /api/missions/filters for valid values)', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'filter[location]', description: 'Filter by starmap location UUID', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Filter facets for missions',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'filters',
                            properties: [
                                new OA\Property(property: 'mission_giver', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'star_system', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'faction', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'has_combat', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'has_defend_objective', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'rank_index', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'illegal', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'shareable', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'has_prerequisites', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'reward_scope', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'has_blueprints', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'reputation_scope', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                                new OA\Property(property: 'blueprint_name', type: 'array', items: new OA\Items(ref: '#/components/schemas/filter_value')),
                            ],
                            type: 'object'
                        ),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 422, description: 'Invalid query parameters: unknown game version code or invalid filter value.', content: new OA\JsonContent(ref: '#/components/schemas/validation_error_response')),
        ]
    )]
    public function filters(Request $request): JsonResponse
    {
        FilterInput::validate($request, $this->filterInputRules());

        return $this->computeFacetsResponse($request);
    }

    protected function facetModelClass(): string
    {
        return MissionData::class;
    }

    protected function facetBaseQuery(Request $request): QueryBuilder
    {
        return QueryBuilder::for(MissionData::class, $request)
            ->forRequestedOrDefaultVersion($this->gameVersionCode() ?? $this->gameVersion()->code)
            ->allowedFilters(...$this->allowedFilters());
    }

    protected function facetDefinitions(Request $request): array
    {
        return [
            'mission_giver' => [
                'expr' => 'game_mission_data.mission_giver',
            ],
            'has_combat' => [
                'expr' => 'game_mission_data.has_combat',
                'cast' => static fn ($value): ?bool => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            ],
            'has_defend_objective' => [
                'expr' => 'game_mission_data.has_defend_objective',
                'cast' => static fn ($value): ?bool => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            ],
            'rank_index' => [
                'expr' => 'game_mission_data.rank_index',
                'cast' => static fn ($value) => $value === null ? null : (int) $value,
            ],
            'illegal' => [
                'expr' => 'game_mission_data.illegal',
            ],
            'shareable' => [
                'expr' => 'game_mission_data.shareable',
            ],
            'faction' => [
                'expr' => 'game_factions.name',
                'join' => static fn ($q) => $q->leftJoin('game_factions', 'game_mission_data.faction_id', '=', 'game_factions.id'),
            ],
            'reward_scope' => [
                'expr' => 'game_mission_data.reward_scope',
            ],
        ];
    }

    protected function ignoredFacetFilters(): array
    {
        return ['grouped'];
    }

    protected function extraFacets(Request $request): array
    {
        $baseQuery = fn () => clone $this->facetBaseQuery($request);

        $systemExpr = $this->starSystemExpression();
        $starSystemRows = $baseQuery()
            ->select([
                DB::raw("{$systemExpr} as value"),
                DB::raw('count(distinct game_mission_data.id) as count'),
            ])
            ->fromRaw($this->starSystemFromExpression())
            ->whereNotNull('game_mission_data.star_systems')
            ->groupByRaw($systemExpr)
            ->orderByRaw($systemExpr)
            ->get();

        $prereqExpr = 'EXISTS (
            SELECT 1 FROM game_mission_data_prerequisite_groups pg
            WHERE pg.mission_data_id = game_mission_data.id
        )';
        $prereqRows = $baseQuery()
            ->select([
                DB::raw("{$prereqExpr} as value"),
                DB::raw('count(*) as count'),
            ])
            ->groupByRaw($prereqExpr)
            ->get();

        $blueprintExpr = 'EXISTS (
            SELECT 1 FROM game_mission_data_blueprint mb
            WHERE mb.mission_data_id = game_mission_data.id
        )';
        $blueprintRows = $baseQuery()
            ->select([
                DB::raw("{$blueprintExpr} as value"),
                DB::raw('count(*) as count'),
            ])
            ->groupByRaw($blueprintExpr)
            ->get();

        $blueprintNameRows = $baseQuery()
            ->join('game_mission_data_blueprint as mdb', 'game_mission_data.id', '=', 'mdb.mission_data_id')
            ->join('game_blueprint_data as bd', 'mdb.blueprint_data_id', '=', 'bd.id')
            ->leftJoin('game_items as bi', 'bd.output_item_uuid', '=', 'bi.uuid')
            ->leftJoin('game_item_data as bid', function (JoinClause $join): void {
                $join->on('bi.id', '=', 'bid.item_id')
                    ->on('bid.game_version_id', '=', 'game_mission_data.game_version_id');
            })
            ->select([
                DB::raw('bd.output_name as value'),
                DB::raw('bid.classification as item_class'),
                DB::raw('count(distinct game_mission_data.id) as count'),
            ])
            ->whereNotNull('bd.output_name')
            ->groupByRaw('bd.output_name, bid.classification')
            ->orderByRaw('bid.classification, bd.output_name')
            ->get()
            ->map(function (object $row): object {
                $segments = explode('.', $row->item_class ?? '');
                $row->item_class = $segments[1] ?? $segments[0] ?? null;

                if ($row->item_class === '' || $row->item_class === null) {
                    $row->item_class = 'Unknown';
                }

                return $row;
            });

        $scopeExpr = $this->reputationScopeExpression();
        $repScopeRows = $baseQuery()
            ->select([
                DB::raw("{$scopeExpr} as value"),
                DB::raw('count(distinct game_mission_data.id) as count'),
            ])
            ->fromRaw($this->reputationScopeFromExpression())
            ->whereNotNull('game_mission_data.reputation_scopes')
            ->groupByRaw($scopeExpr)
            ->orderByRaw($scopeExpr)
            ->get();

        return [
            'star_system' => FilterValues::fromRows($starSystemRows),
            'has_prerequisites' => FilterValues::fromRows($prereqRows, static fn ($value) => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)),
            'has_blueprints' => FilterValues::fromRows($blueprintRows, static fn ($value) => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)),
            'blueprint_name' => FilterValues::fromRows($blueprintNameRows, groupColumn: 'item_class'),
            'reputation_scope' => FilterValues::fromRows($repScopeRows),
        ];
    }

    protected function facetCacheNamespace(): string
    {
        return FilterCache::NAMESPACE_MISSIONS;
    }

    protected function facetCacheKey(Request $request): string
    {
        return FilterCache::missionsKey($this->gameVersionCode() ?? $this->gameVersion()->code);
    }

    private function buildIndexQuery(Request $request, bool $grouped = true): QueryBuilder
    {
        return QueryBuilder::for(MissionData::class, $request)
            ->forRequestedOrDefaultVersion($this->gameVersionCode())
            ->allowedFilters(...$this->allowedFilters())
            ->when($grouped, fn (Builder $q) => $q->groupByTitle($this->gameVersion()->id))
            ->allowedSorts(...$this->allowedSorts());
    }

    /**
     * @param  Collection<int, MissionData>  $missions
     */
    private function attachGroupedAggregates(Collection $missions): void
    {
        $aggregates = MissionData::loadGroupedAggregates($missions);

        $missions->each(static function (MissionData $mission) use ($aggregates): void {
            $mission->setAttribute('grouped_star_systems', $aggregates['grouped_star_systems'][$mission->id] ?? null);
            $mission->setAttribute('variant_uuids', $aggregates['variant_uuids'][$mission->id] ?? null);
            $mission->setAttribute('variant_count', $aggregates['variant_counts'][$mission->id] ?? null);
        });
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function filterInputRules(): array
    {
        return [
            'filter' => ['sometimes', 'array'],
            'filter.rank_index' => ['sometimes', new NumericFilterValue(allowOperators: false, integersOnly: true)],
            'filter.illegal' => ['sometimes', new BooleanFilterValue],
            'filter.shareable' => ['sometimes', new BooleanFilterValue],
            'filter.once_only' => ['sometimes', new BooleanFilterValue],
            'filter.available_in_prison' => ['sometimes', new BooleanFilterValue],
            'filter.has_combat' => ['sometimes', new BooleanFilterValue],
            'filter.has_defend_objective' => ['sometimes', new BooleanFilterValue],
            'filter.has_prerequisites' => ['sometimes', new BooleanFilterValue(scalarPhpBoolean: true)],
            'filter.has_blueprints' => ['sometimes', new BooleanFilterValue(scalarPhpBoolean: true)],
            'filter.grouped' => ['sometimes', new BooleanFilterValue(scalarPhpBoolean: true)],
        ];
    }

    private function allowedFilters(): array
    {
        return [
            AllowedFilter::callback('grouped', static function (): void {}),
            AllowedFilter::exact('mission_giver'),
            AllowedFilter::callback('faction', static function (Builder $query, mixed $value): void {
                $values = is_array($value) ? $value : [$value];

                $query->whereHas('faction', static function (Builder $q) use ($values): void {
                    $q->whereIn('name', $values);
                });
            }),
            AllowedFilter::callback('star_system', function (Builder $query, mixed $value): void {
                $this->whereStarSystem($query, $value);
            }),
            AllowedFilter::exact('illegal'),
            AllowedFilter::exact('shareable'),
            AllowedFilter::exact('once_only'),
            AllowedFilter::exact('available_in_prison'),
            AllowedFilter::exact('has_combat'),
            AllowedFilter::exact('has_defend_objective'),
            AllowedFilter::exact('rank_index'),
            AllowedFilter::callback('has_prerequisites', static function (Builder $query, mixed $value): void {
                $has = filter_var($value, FILTER_VALIDATE_BOOLEAN);

                if ($has) {
                    $query->whereHas('prerequisiteGroups');
                } else {
                    $query->whereDoesntHave('prerequisiteGroups');
                }
            }),
            AllowedFilter::callback('has_blueprints', static function (Builder $query, mixed $value): void {
                $has = filter_var($value, FILTER_VALIDATE_BOOLEAN);

                if ($has) {
                    $query->whereHas('blueprints');
                } else {
                    $query->whereDoesntHave('blueprints');
                }
            }),
            AllowedFilter::callback('blueprint_name', static function (Builder $query, mixed $value): void {
                if (! is_string($value) || $value === '') {
                    return;
                }

                $query->whereHas('blueprints', static function (Builder $q) use ($value): void {
                    $q->where('game_blueprint_data.output_name', $value);
                });
            })->delimiter(''),
            AllowedFilter::callback('min_enemies', static function (Builder $query, mixed $value): void {
                if (! is_numeric($value)) {
                    return;
                }

                $query->where('enemy_count_min', '>=', (int) $value);
            }),
            AllowedFilter::callback('max_enemies', static function (Builder $query, mixed $value): void {
                if (! is_numeric($value)) {
                    return;
                }

                $query->where('enemy_count_max', '<=', (int) $value);
            }),
            AllowedFilter::callback('reward_min', static function (Builder $query, mixed $value): void {
                if (! is_numeric($value)) {
                    return;
                }

                $query->where('reward_min', '>=', (int) $value);
            }),
            AllowedFilter::callback('reward_max', static function (Builder $query, mixed $value): void {
                if (! is_numeric($value)) {
                    return;
                }

                $query->where('reward_max', '<=', (int) $value);
            }),
            AllowedFilter::callback('title', QueryLike::filter('game_mission_data.title'))->delimiter(''),
            AllowedFilter::callback('description', QueryLike::filter('game_mission_data.description'))->delimiter(''),
            AllowedFilter::callback('query', QueryLike::filter(['game_mission_data.title', 'game_mission_data.description', 'game_mission_data.debug_name']))->delimiter(''),
            AllowedFilter::exact('reward_scope', 'game_mission_data.reward_scope'),
            AllowedFilter::callback('location', static function (Builder $query, mixed $value): void {
                if (! is_string($value) || ! Str::isUuid($value)) {
                    return;
                }

                $query->whereHas('starmapLocations', static function (Builder $q) use ($value): void {
                    $q->where('game_starmap_location_data.location_uuid', $value);
                });
            }),
            AllowedFilter::callback('reputation_scope', function (Builder $query, mixed $value): void {
                $this->whereReputationScope($query, $value);
            }),
        ];
    }

    /**
     * @return array<int, string|AllowedSort>
     */
    private function allowedSorts(): array
    {
        return [
            'title',
            'mission_giver',
            'rank_index',
            'reward_min',
            'reward_max',
            'time_to_complete_minutes',
            'max_players_per_instance',
            AllowedSort::callback('reputation_amount', static function (Builder $query, bool $descending): void {
                $direction = $descending ? 'desc' : 'asc';
                $query->orderByRaw("reputation_amount {$direction} NULLS LAST");
            }),
        ];
    }

    private function whereStarSystem(Builder $query, mixed $value): void
    {
        $values = array_values(array_filter(
            is_array($value) ? $value : [$value],
            static fn (mixed $system): bool => is_scalar($system) && trim((string) $system) !== '',
        ));

        if ($values === []) {
            return;
        }

        $values = array_map(static fn (mixed $system): string => (string) $system, $values);
        $values = array_map(static fn (string $system): string => preg_replace('/\s+System$/', '', $system) ?? $system, $values)
                |> (static fn ($x) => array_merge($values, $x))
                |> array_unique(...)
                |> array_values(...);

        $query->where(static function (Builder $q) use ($values): void {
            foreach ($values as $system) {
                $q->orWhereJsonContains('game_mission_data.star_systems', $system);
            }
        });
    }

    private function whereReputationScope(Builder $query, mixed $value): void
    {
        $values = array_values(array_filter(
            is_array($value) ? $value : [$value],
            static fn (mixed $scope): bool => is_scalar($scope) && trim((string) $scope) !== '',
        ));

        if ($values === []) {
            return;
        }

        $values = array_map(static fn (mixed $scope): string => (string) $scope, $values);

        $query->where(static function (Builder $q) use ($values): void {
            foreach ($values as $scope) {
                $q->orWhereJsonContains('game_mission_data.reputation_scopes', $scope);
            }
        });
    }

    private function starSystemExpression(): string
    {
        return 'system_elem.value';
    }

    private function starSystemFromExpression(): string
    {
        return 'game_mission_data, jsonb_array_elements_text(game_mission_data.star_systems) system_elem(value)';
    }

    private function reputationScopeExpression(): string
    {
        return 'scope_elem.value';
    }

    private function reputationScopeFromExpression(): string
    {
        return 'game_mission_data, jsonb_array_elements_text(game_mission_data.reputation_scopes) scope_elem(value)';
    }
}
