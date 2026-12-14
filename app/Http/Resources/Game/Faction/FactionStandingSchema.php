<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\Faction;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'faction_standing',
    title: 'Faction Standing',
    description: 'A single reputation tier within a faction\'s reputation ladder.',
    properties: [
        new OA\Property(property: 'uuid', description: 'Unique standing identifier.', type: 'string', format: 'uuid', example: 'bcd1f776-9a6e-4ffd-85c4-6df64f4cf2ed', nullable: true),
        new OA\Property(property: 'name', description: 'Internal standing name.', type: 'string', example: 'Affinity_Good_100_Exalted'),
        new OA\Property(property: 'display_name', description: 'Human-readable standing name.', type: 'string', example: 'Exalted', nullable: true),
        new OA\Property(property: 'min_reputation', description: 'Minimum reputation required for this standing.', type: 'integer', example: 10000),
        new OA\Property(property: 'drift_reputation', description: 'Reputation change applied per drift cycle.', type: 'integer', example: 0, nullable: true),
        new OA\Property(property: 'drift_time_hours', description: 'Hours between drift cycles.', type: 'integer', example: 0, nullable: true),
        new OA\Property(property: 'gated', description: 'Whether this standing is gated and cannot be reached through normal progression.', type: 'boolean', example: false, nullable: true),
    ],
    type: 'object'
)]
final class FactionStandingSchema {}
