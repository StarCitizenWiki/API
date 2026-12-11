<?php

declare(strict_types=1);

use App\Jobs\Game\LinkMissionChains;
use App\Models\Game\GameVersion;
use App\Models\Game\Mission\MissionData;

it('links missions from either chain field and clears empty groups', function (bool $legacyData): void {
    $version = GameVersion::factory()->create();
    $before = MissionData::factory()->forVersion($version)->create();
    $after = MissionData::factory()->forVersion($version)->create(['data' => [
        'Prerequisites' => [[
            'RequiredCount' => '1',
            'RequiredMissions' => [['UUID' => $before->mission->uuid]],
        ]],
    ]]);
    $before->update(['data' => [
        'CompletionTags' => [[
            'Name' => 'Now complete',
            'UnlocksMissions' => [['UUID' => $after->mission->uuid]],
        ]],
    ]]);
    if ($legacyData) {
        MissionData::factory()->forVersion($version)->create(['data' => ['legacy list']]);
    }

    $job = new LinkMissionChains($version->id);
    $job->handle();

    $required = $after->prerequisiteGroups()->sole();
    expect($required->required_count)->toBe(1)
        ->and($required->missions()->sole()->linked_mission_data_id)->toBe($before->id)
        ->and($before->unlockGroups()->sole()->missions()->sole()->linked_mission_data_id)->toBe($after->id);

    $after->update(['data' => ['Prerequisites' => []]]);
    $before->update(['data' => ['CompletionTags' => null]]);
    $job->handle();

    expect($after->prerequisiteGroups()->count())->toBe(0)
        ->and($before->unlockGroups()->count())->toBe(0);
})->with(['objects only' => false, 'with legacy data' => true]);
