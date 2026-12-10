<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Game\ItemData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ItemVariantResolver
{
    public const array SLOT_WORDS = ['Helmet', 'Arms', 'Legs', 'Core', 'Undersuit', 'Backpack'];

    public const array ARMOR_LANE_SLOT = [
        'FPS.Armor.Helmet' => 'Helmet',
        'FPS.Armor.Arms' => 'Arms',
        'FPS.Armor.Legs' => 'Legs',
        'FPS.Armor.Torso' => 'Core',
        'FPS.Armor.Undersuit' => 'Undersuit',
        'FPS.Armor.Backpack' => 'Backpack',
    ];

    /** @var array<string, string> classification -> handler method */
    private const array CLASSIFICATION_ROUTES = [
        'Ship.Cooler' => 'findShipLineGroup',
        'Ship.PowerPlant.Power' => 'findShipLineGroup',
        'Ship.Shield' => 'findShipLineGroup',
        'Ship.QuantumDrive' => 'findShipLineGroup',
        'Ship.Radar.MidRangeRadar' => 'findShipLineGroup',
        'Ship.LifeSupportGenerator' => 'findShipLineGroup',
        'Ship.EMP' => 'findShipLineGroup',
        'Ship.FuelIntake.Fuel' => 'findShipLineGroup',
        'Ship.Weapon.Rocket' => 'findShipLineGroup',
        'Ship.MissileLauncher.MissileRack' => 'findShipLineGroup',
        'Ship.Weapon.Gun' => 'findShipLineGroup',
        'Ship.FlightController' => 'findShipLineGroup',
        'Ship.Mining.Gun' => 'findShipLineGroup',
        'Mining.Module' => 'findShipLineGroup',

        'Ship.Paints' => 'findVariantGroupFromPaint',
    ];

    /**
     * @var array<int, array{0: string, 1: string, 2: string}> [kind, pattern, handler]
     */
    private const array PATTERN_ROUTES = [
        ['classification-prefix', 'Ship.Missile.', 'findShipLineGroup'],
        ['classification-prefix', 'Ship.', 'noGroup'],
        ['classification-prefix', 'FPS.Armor.', 'findArmorLineGroup'],
        ['classification-prefix', 'FPS.Weapon', 'findWeaponDomainGroup'],
        ['type-prefix', 'Char_', 'findVariantGroupFromStem'],
        ['any', '', 'findTagOrClassNameGroup'],
    ];

    private const array WEAPON_KIND_LEXICON = [
        'Sniper Rifle',
        'Assault Rifle',
        'Twin Shotgun',
        'Frag Pistol',
        'Toy Pistol',
        'Combat Knife',
        'Frag Grenade',
        'Grenade Launcher',
        'Rocket Launcher',
        'Missile Launcher',
        'Multi-Tool',
        'Medical Device',
        'Monocular Rangefinder',
        'Tractor Beam',
        'Fire Extinguisher',
        'Laser Pointer',
        'Light Stick',
        'Tractor Beam Attachment',
        'Medical Attachment',
        'Mining Attachment',
        'SRT Attachment',
        'Cutter Attachment',
        'Rifle',
        'Shotgun',
        'SMG',
        'LMG',
        'Pistol',
        'Knife',
        'Blade',
        'Railgun',
        'SRT',
        'Flashlight',
        'Rescue Light',
        'Compensator1',
        'Compensator2',
        'Compensator3',
        'Stabilizer1',
        'Stabilizer2',
        'Stabilizer3',
        'Suppressor1',
        'Suppressor2',
        'Suppressor3',
        'Flash Hider1',
        'Flash Hider2',
        'Flash Hider3',
    ];

    private const int MAX_INDEXED_ITEMS = 32768;

    private const string UNESCAPED_LIKE_PATTERN_CHARS = '%!';

    /** @var array<string, array<int, ItemData>>|null */
    private ?array $classPrefixIndex = null;

    /** @var array<string, array<int, ItemData>>|null */
    private ?array $tagIndex = null;

    /** @var array<string, array<int, ItemData>> */
    private array $queryCache = [];

    /** @var array<string, array{0: array<string, array<int, ItemData>>, 1: array<string, string>, 2: array<int, string>}> */
    private array $lineBucketCache = [];

    /** @var array<string, array<string, list<ItemData>>> */
    private array $shipLineBuckets = [];

    /** @var array<string, array<string, list<ItemData>>> */
    private array $stemBuckets = [];

    /** @var array<int, array<int,string>> */
    private array $tagsCache = [];

    private ?SetTagTaxonomy $taxonomy;

    /** @var array<int, array<int, ItemData>>|null */
    private ?array $weaponComponents = null;

    public function __construct(
        private readonly int $gameVersionId,
        ?SetTagTaxonomy $setTagTaxonomy = null,
    ) {
        $this->taxonomy = $setTagTaxonomy;
    }

    /**
     * @return array<int, ItemData>
     */
    public function resolveGroup(ItemData $itemData): array
    {
        $handler = self::CLASSIFICATION_ROUTES[(string) $itemData->classification]
            ?? $this->patternRouteHandler($itemData);

        $group = $this->{$handler}($itemData);

        return count($group) > 1 ? $group : [$itemData];
    }

    public function clearCaches(): void
    {
        $this->queryCache = [];
        $this->stemBuckets = [];
        $this->tagsCache = [];
    }

    /** @return list<ItemData>|null */
    public function indexCandidates(): ?array
    {
        if (ItemData::query()->where('game_version_id', $this->gameVersionId)->count() > self::MAX_INDEXED_ITEMS) {
            return null;
        }

        $items = $this->orderedCandidates($this->candidates()->limit(self::MAX_INDEXED_ITEMS + 1));
        if (count($items) > self::MAX_INDEXED_ITEMS) {
            return null;
        }

        $this->classPrefixIndex = $this->tagIndex = [];
        foreach ($items as $item) {
            $name = $item->class_name;
            if ($name !== null && $name !== '') {
                $this->classPrefixIndex[$name][$item->id] = $item;
                $offset = 0;
                while (($split = strpos($name, '_', $offset)) !== false) {
                    $this->classPrefixIndex[substr($name, 0, $split)][$item->id] = $item;
                    $offset = $split + 1;
                }
            }

            $data = json_decode($item->getRawOriginal('data') ?? 'null', associative: false);
            $tags = $data->stdItem->Tags ?? null;
            foreach (is_array($tags) ? $tags : [$tags] as $tag) {
                if (is_string($tag)) {
                    $this->tagIndex[$tag][$item->id] = $item;
                }
            }
        }

        $subjects = array_values(array_filter($items, static fn (ItemData $item): bool => $item->is_player_relevant));
        usort($subjects, static fn (ItemData $a, ItemData $b): int => $a->id <=> $b->id);

        return $subjects;
    }

    /**
     * @param  list<string>  $tags
     * @return list<ItemData>|null
     */
    private function indexedCandidatesForTags(array $tags, ItemData $subject): ?array
    {
        if ($this->tagIndex === null) {
            return null;
        }

        $members = $this->tagIndex[$tags[0]] ?? [];
        foreach (array_slice($tags, 1) as $tag) {
            $members = array_intersect_key($members, $this->tagIndex[$tag] ?? []);
        }

        return $this->filterIndexedCandidateTypes($members, $subject);
    }

    public function candidates(): Builder
    {
        return ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->select(['id', 'item_id', 'game_version_id', 'manufacturer_id', 'type', 'sub_type', 'classification', 'name', 'class_name', 'is_player_relevant', 'data'])
            ->with('item:id,uuid');
    }

    /** @param array<int, ItemData> $group */
    public function resolveBaseForGroup(array $group): ?ItemData
    {
        if ($group === []) {
            return null;
        }

        usort($group, fn (ItemData $l, ItemData $r): int => [
            $this->extractColorIndex($l) ?? PHP_INT_MAX, $l->class_name ?? '', $l->name ?? '', $l->id,
        ] <=> [
            $this->extractColorIndex($r) ?? PHP_INT_MAX, $r->class_name ?? '', $r->name ?? '', $r->id,
        ]);

        return $group[0];
    }

    public function resolveArmorLine(ItemData $itemData): ?string
    {
        $line = self::armorLine($itemData->classification, $itemData->name);

        if ($line === null) {
            return null;
        }

        [, $display, $assign] = $this->armorLaneBuckets((string) $itemData->classification);

        return $display[$assign[$itemData->id] ?? ''] ?? $line;
    }

    public function resolveSetNameFromEntityTags(array $group): ?string
    {
        if ($group === []) {
            return null;
        }

        $setTagUuid = $this->setTagTaxonomy()->setRowUuid();

        if ($setTagUuid === null) {
            return null;
        }

        $candidatesPerItem = [];

        foreach ($group as $item) {
            $candidatesPerItem[] = $this->setTagTaxonomy()->setTagCandidates($item, $setTagUuid);
        }

        $total = count($candidatesPerItem);
        $coverage = [];
        foreach ($candidatesPerItem as $candidates) {
            foreach ($candidates as $uuid => $tagName) {
                $coverage[$uuid]['name'] = $tagName;
                $coverage[$uuid]['count'] = ($coverage[$uuid]['count'] ?? 0) + 1;
            }
        }

        $common = array_filter($coverage, static fn (array $entry): bool => $entry['count'] >= max(min(2, $total), $total * 2 / 3));

        foreach ($common as $entry) {
            $needle = mb_strtolower($entry['name']);

            if (array_any($group, fn (ItemData $item): bool => $item->name !== null && str_contains(mb_strtolower($item->name), $needle))) {
                return $entry['name'];
            }
        }

        return null;
    }

    /**
     * @return array{0: array<string, array<int, ItemData>>, 1: array<string, string>}
     *                                                                                 line key => members (all lanes), line key => display line
     */
    public function armorLineFamilies(): array
    {
        $buckets = [];
        $display = [];

        foreach (array_keys(self::ARMOR_LANE_SLOT) as $classification) {
            [$laneBuckets, $laneDisplay] = $this->armorLaneBuckets($classification);

            foreach ($laneBuckets as $key => $members) {
                $buckets[$key] = array_merge($buckets[$key] ?? [], $members);
            }

            $display += $laneDisplay;
        }

        return [$buckets, $display];
    }

    public static function armorLine(?string $classification, ?string $name): ?string
    {
        $slot = self::ARMOR_LANE_SLOT[(string) $classification] ?? null;

        if ($slot === null || $name === null) {
            return null;
        }

        $normalized = str_replace("\u{00A0}", ' ', $name);

        if (preg_match('/^(.+?)\s+'.preg_quote($slot, '/').'(\s|$)/iu', $normalized, $m) !== 1) {
            return null;
        }

        $line = trim($m[1]);

        return $line === '' ? null : $line;
    }

    public static function armorColorway(?string $classification, ?string $name, string $line): ?string
    {
        $slot = self::ARMOR_LANE_SLOT[(string) $classification] ?? null;

        if ($slot === null || $name === null) {
            return null;
        }

        $normalized = str_replace("\u{00A0}", ' ', $name);

        $pattern = '/^'.preg_quote($line, '/').'\s+(.*?)\s*'.preg_quote($slot, '/').'(?:\s+(.+))?$/iu';

        if (preg_match($pattern, $normalized, $m) !== 1) {
            return null;
        }

        return implode(' ', array_filter([trim($m[2] ?? ''), trim($m[1])], static fn (string $part): bool => $part !== ''));
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public static function shipLineKey(?string $className, ?string $name): ?array
    {
        if ($className === null || $className === '') {
            return null;
        }

        if (preg_match('/_(ResistGasclouds|SM_TE|Piercing|Pirate|Idris)(_|$)/', $className) === 1) {
            return null;
        }

        $segments = explode('_', $className)
                |> (fn ($x) => array_filter($x, static fn (string $segment): bool => $segment !== '' && ! in_array($segment, ['SCItem', 'Flight', 'Blade', 'HND', 'SPD'], true)))
                |> array_values(...);

        $identity = [];
        $model = [];

        foreach ($segments as $i => $segment) {
            if ($i > 0 && preg_match('/^S\d+$/i', $segment) === 1) {
                continue;
            }

            if (preg_match('/^\d+x?$/', $segment) === 1) {
                continue;
            }

            if (in_array(strtoupper($segment), ['CS', 'EM', 'IR'], true)) {
                continue;
            }

            if (preg_match('/^MK\d+$/', $segment) === 1) {
                continue;
            }

            if (preg_match('/^[A-Za-z]{2,6}$/', $segment) === 1
                && (strtolower($segment) === $segment || strtoupper($segment) === $segment)) {
                $identity[] = strtoupper($segment);

                continue;
            }

            $model[] = $segment;
        }

        $modelToken = implode('', $model);

        if ($modelToken === '' && $identity === []) {
            return null;
        }

        if (strcasecmp($modelToken, 'Placeholder') === 0) {
            return null;
        }

        return [implode('|', $identity), strtolower(self::stripSizeMarker($modelToken, $model, $name))];
    }

    public static function isCrossLaneArmorSpelling(?string $classification, ?string $name): bool
    {
        $laneSlot = self::ARMOR_LANE_SLOT[(string) $classification] ?? null;

        if ($laneSlot === null || $name === null || $name === '') {
            return false;
        }

        $foreign = false;

        foreach (self::SLOT_WORDS as $slot) {
            if ($slot !== $laneSlot && self::nameCarriesSlotWord($name, $slot)) {
                $foreign = true;
                break;
            }
        }

        return $foreign && ! self::nameCarriesSlotWord($name, $laneSlot);
    }

    /**
     * @param  array<int, array{name: string, uuid: string, classification?: string}>  $group
     * @param  array{name: string, uuid: string, classification?: string}|null  $base
     * @return array{0: string|null, 1: array<string, string>}
     */
    public static function computeSetNameAndVariantNames(array $names, ?array $base, array $group, ?string $tagSetName = null): array
    {
        $preStrippedUuids = [];
        $anchor = $tagSetName !== null ? $tagSetName.' ' : null;
        $originalNames = array_column($group, 'name', 'uuid');

        if ($anchor !== null) {
            $strippedNames = [];
            $strippedGroup = [];

            foreach ($group as $it) {
                if (str_starts_with($it['name'], $anchor)) {
                    $preStrippedUuids[$it['uuid']] = true;
                    $it['name'] = mb_substr($it['name'], strlen($anchor));
                }

                $strippedGroup[] = $it;
                $strippedNames[] = $it['name'];
            }

            if ($preStrippedUuids !== []) {
                $names = $strippedNames;
                $group = $strippedGroup;

                if ($base !== null && isset($preStrippedUuids[$base['uuid']])) {
                    $base['name'] = mb_substr($base['name'], strlen($anchor));
                }
            } else {
                $anchor = null;
            }
        }

        $setName = self::deriveSetNameFromNames($names);

        if ($base !== null && $setName !== null && $setName === $base['name']) {
            $trimmed = self::trimTrailingSlotOrTypeWord($setName);

            if ($trimmed !== null) {
                $setName = $trimmed;
            }
        }

        $stripPrefix = $setName;

        if ($base !== null) {
            $baseName = $base['name'];

            if (array_all($names, fn (string $n): bool => $n === $baseName || str_starts_with($n, $baseName.' '))) {
                $stripPrefix = $baseName;
            }
        }

        $map = [];
        $ownLabeled = [];

        if ($base !== null) {
            $own = self::memberOwnColorway([
                'name' => $originalNames[$base['uuid']] ?? $base['name'],
                'classification' => $base['classification'] ?? null,
            ]);
            $baseRemainder = $own ?? ($setName !== null
                ? trim(self::stripPrefix($base['name'], $setName))
                : '');
            $map[$base['uuid']] = $baseRemainder === '' ? 'Base' : $baseRemainder;
        }

        foreach ($group as $it) {
            if ($base !== null && $it['uuid'] === $base['uuid']) {
                continue;
            }

            $own = self::memberOwnColorway([
                'name' => $originalNames[$it['uuid']] ?? $it['name'],
                'classification' => $it['classification'] ?? null,
            ]);

            if ($own !== null) {
                $map[$it['uuid']] = $own;
                $ownLabeled[$it['uuid']] = true;

                continue;
            }

            $remainder = $stripPrefix !== null
                ? self::stripPrefix($it['name'], $stripPrefix)
                : $it['name'];

            $remainder = trim($remainder);
            $map[$it['uuid']] = $remainder === ''
                ? '"'.$originalNames[$it['uuid']].'"'
                : $remainder;
        }

        self::stripCommonSuffix($map);

        if ($anchor !== null) {
            self::stripMajorityLeadingWord($map, $base, $preStrippedUuids, $originalNames, $ownLabeled);
        }

        if ($base !== null) {
            $baseLabel = $map[$base['uuid']] ?? null;

            if ($baseLabel !== null && $baseLabel !== 'Base'
                && in_array($baseLabel, array_diff_key($map, [$base['uuid'] => null]), true)) {
                $map[$base['uuid']] = 'Base';
            }
        }

        return [$setName, $map];
    }

    public static function deriveSetNameFromNames(array $names): ?string
    {
        $rawPrefix = self::longestCommonPrefix($names);

        if ($rawPrefix === null) {
            return null;
        }

        $candidate = rtrim($rawPrefix);

        if ($candidate === '') {
            return null;
        }

        $isWordBoundary = str_ends_with($rawPrefix, ' ')
            || str_ends_with($rawPrefix, '-')
            || in_array($candidate, $names, true)
            || collect($names)->every(fn (string $n): bool => str_starts_with($n, $candidate.' ') || str_starts_with($n, $candidate.'-') || $n === $candidate);

        if (! $isWordBoundary) {
            $lastBoundary = max(
                strrpos($candidate, ' ') ?: 0,
                strrpos($candidate, '-') ?: 0,
            );

            if ($lastBoundary > 0) {
                $candidate = substr($candidate, 0, $lastBoundary);
            } else {
                return null;
            }
        }

        $candidate = trim($candidate, ' -');

        if ($candidate !== '' && mb_strlen($candidate) < 3 && ! in_array($candidate, $names, true)) {
            return null;
        }

        return $candidate !== '' ? $candidate : null;
    }

    public static function normalizeVariantName(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $s = trim($value);
        if ($s === '' || strcasecmp($s, 'Base') === 0) {
            return 'Base';
        }

        if (preg_match('/"([^"]+)"/u', $s, $m)) {
            $q = trim($m[1]);

            return $q !== '' ? $q : null;
        }

        if (preg_match('/^\(\s*(.+?)\s*\)$/u', $s, $m)) {
            $s = trim($m[1]);
        }

        $s = trim($s);

        $slotAlternation = implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), self::SLOT_WORDS));

        if (preg_match('/^(?:'.$slotAlternation.')\s+(.+)$/iu', $s, $m)) {
            $s = trim($m[1]);
        }

        if (preg_match('/^(.+?)\s+(?:'.$slotAlternation.')$/iu', $s, $m)) {
            $s = trim($m[1]);
        }

        return $s !== '' ? $s : null;
    }

    public static function longestCommonPrefix(array $strings): ?string
    {
        if (count($strings) === 0) {
            return null;
        }

        $prefix = $strings[0];

        foreach ($strings as $s) {
            $i = 0;
            $max = min(strlen($prefix), strlen($s));

            while ($i < $max && $prefix[$i] === $s[$i]) {
                $i++;
            }

            $prefix = substr($prefix, 0, $i);

            if ($prefix === '') {
                return null;
            }
        }

        return $prefix;
    }

    public static function stripPrefix(string $name, string $prefix): string
    {
        if ($prefix === '' || ! str_starts_with($name, $prefix)) {
            return $name;
        }

        $remainder = Str::after($name, $prefix);

        if (str_starts_with($remainder, ' ') || str_starts_with($remainder, '-')) {
            $remainder = substr($remainder, 1);
        }

        return trim($remainder);
    }

    public function extractClassNamePrefix(string $className): ?string
    {
        $segments = explode('_', $className);

        if ($segments === []) {
            return null;
        }

        $firstSegment = $segments[0];
        $isUppercase = strtoupper($firstSegment) === $firstSegment && preg_match('/[A-Z]/', $firstSegment);

        if ($isUppercase && count($segments) > 3 && preg_match('/^S\d+$/i', $segments[2]) && str_ends_with($className, '_SCItem')) {
            return self::nullIfEmpty(strtoupper($segments[0].'_'.$segments[1].'_'.$segments[2]));
        }

        if ($isUppercase && $firstSegment === 'MRCK' && count($segments) >= 4 && preg_match('/^S\d+$/i', $segments[1])) {
            return self::nullIfEmpty(implode('_', array_slice($segments, 0, 4)));
        }

        if ($isUppercase) {
            foreach ($segments as $i => $segment) {
                if (preg_match('/^S\d+$/i', $segment)) {
                    if ($i >= 2 && $segments[0] !== 'MRCK') {
                        return self::nullIfEmpty(implode('_', array_slice($segments, 0, 2)));
                    }

                    return self::nullIfEmpty(implode('_', array_slice($segments, 0, $i + 1)));
                }
            }

            return null;
        }

        $foundNonNumeric = false;
        $anchorIndex = null;

        foreach ($segments as $i => $segment) {
            if (preg_match('/^\d+$/', $segment)) {
                if ($foundNonNumeric && $anchorIndex === null) {
                    $anchorIndex = $i;
                }
            } else {
                $foundNonNumeric = true;
            }
        }

        if ($anchorIndex === null) {
            foreach ($segments as $i => $segment) {
                if (preg_match('/^s\d+$/i', $segment)) {
                    return self::nullIfEmpty(implode('_', array_slice($segments, 0, $i + 1)));
                }
            }

            return null;
        }

        $prefix = implode('_', array_slice($segments, 0, $anchorIndex + 1));

        for ($i = $anchorIndex + 1, $iMax = count($segments); $i < $iMax; $i++) {
            $segment = $segments[$i];

            if (preg_match('/^\d+$/', $segment)) {
                continue;
            }

            if (preg_match('/^s\d+$/i', $segment)) {
                $prefix .= '_'.strtolower($segment);

                return self::nullIfEmpty($prefix);
            }

            if (preg_match('/^x\d+$/i', $segment)) {
                $prefix .= '_'.strtolower($segment);

                continue;
            }

            break;
        }

        return $prefix !== '' ? $prefix : null;
    }

    public function extractPaintPrefix(ItemData $itemData): ?string
    {
        $tags = $this->extractStdItemTags($itemData);

        foreach ($tags as $tag) {
            if (stripos($tag, 'Paint_') === 0) {
                return $tag;
            }
        }

        $className = $itemData->class_name ?? '';

        if (str_starts_with(strtolower($className), 'paint_')) {
            $segments = explode('_', $className);

            if (count($segments) >= 2) {
                return 'Paint_'.$segments[1];
            }
        }

        return null;
    }

    private function patternRouteHandler(ItemData $itemData): string
    {
        foreach (self::PATTERN_ROUTES as [$kind, $pattern, $handler]) {
            if ($kind === 'any'
                || ($kind === 'classification-prefix' && str_starts_with((string) $itemData->classification, $pattern))
                || ($kind === 'type-prefix' && str_starts_with((string) $itemData->type, $pattern))) {
                return $handler;
            }
        }

        throw new \LogicException('PATTERN_ROUTES must end with an any route.');
    }

    private function findTagOrClassNameGroup(ItemData $itemData): array
    {
        $tagGroup = $this->findVariantGroupFromTags($itemData);
        $classNameGroup = $this->findVariantGroupFromClassName($itemData);

        $classNameIds = array_flip(array_map(static fn (ItemData $itemData): int => $itemData->id, $classNameGroup));

        if (count($tagGroup) > 1
            && count($classNameGroup) > count($tagGroup)
            && array_all($tagGroup, fn (ItemData $needle): bool => isset($classNameIds[$needle->id]))) {
            return $classNameGroup;
        }

        $group = count($tagGroup) > 1 ? $tagGroup : $classNameGroup;

        return count($group) > 1 ? $group : [];
    }

    private function noGroup(): array
    {
        return [];
    }

    /**
     * @return array<int, ItemData>
     */
    private function findShipLineGroup(ItemData $itemData): array
    {
        $key = self::shipLineKey($itemData->class_name, $itemData->name);

        if ($key === null) {
            return [];
        }

        $classification = (string) $itemData->classification;

        if (! isset($this->shipLineBuckets[$classification])) {
            $buckets = [];
            $peers = $this->orderedCandidates($this->candidates()->where('classification', $classification));
            foreach ($peers as $peer) {
                $peerKey = self::shipLineKey($peer->class_name, $peer->name);
                if ($peerKey !== null) {
                    $buckets[serialize($peerKey)][] = $peer;
                }
            }
            $this->shipLineBuckets[$classification] = $buckets;
        }

        return $this->shipLineBuckets[$classification][serialize($key)] ?? [];
    }

    /**
     * @param  array<int, string>  $modelSegments
     */
    private static function stripSizeMarker(string $modelToken, array $modelSegments, ?string $name): string
    {
        if ($name === null || $name === '') {
            return $modelToken;
        }

        $normalized = str_replace(["\u{00A0}", "\u{202F}"], ' ', $name);
        $trimmed = trim($normalized);
        $words = preg_split('/\s+/u', $trimmed) ?: [];
        $prefixWords = '';
        $edition = null;

        if (count($words) >= 2) {
            $lastWord = $words[count($words) - 1];

            if (preg_match('/^[a-z]{2,4}$/i', $lastWord) === 1) {
                $edition = $lastWord;
                $prefixWords = implode(' ', array_slice($words, 0, -1));
            }
        }

        if ($edition === null) {
            $hyphenParts = preg_split('/-+/u', $trimmed) ?: [];
            $lastPart = $hyphenParts[count($hyphenParts) - 1] ?? '';

            if (in_array(strtolower($lastPart), ['go', 'lite', 'max'], true)) {
                $edition = $lastPart;
                $prefixWords = implode('-', array_slice($hyphenParts, 0, -1));
            }
        }

        if (
            $edition !== null
            && str_ends_with(strtolower($modelToken), strtolower($edition))
        ) {
            $candidate = substr($modelToken, 0, -strlen($edition));
            $namePrefix = str_replace([' ', '-'], '', $prefixWords);

            if ($candidate !== '' && strcasecmp($candidate, $namePrefix) === 0) {
                return $candidate;
            }
        }

        $tailSegment = $modelSegments[count($modelSegments) - 1] ?? null;

        if (
            $tailSegment !== null && count($modelSegments) >= 2
            && str_ends_with(strtolower($modelToken), strtolower($tailSegment))
        ) {
            $candidate = substr($modelToken, 0, -strlen($tailSegment));

            if ($candidate !== '' && strcasecmp(trim($normalized), $candidate) === 0) {
                return $candidate;
            }
        }

        return $modelToken;
    }

    /** @return array<int,ItemData> */
    private function findVariantGroupFromPaint(ItemData $itemData): array
    {
        $paintPrefix = $this->extractPaintPrefix($itemData);

        if ($paintPrefix !== null) {
            $cacheKey = sprintf('paint|%d|%s|%s', $this->gameVersionId, $paintPrefix, strtolower((string) $itemData->classification));

            $tagGroup = $this->cachedLookup($cacheKey, fn (): array => $this->indexedCandidatesForTags([$paintPrefix], $itemData)
                ?? $this->orderedCandidates($this->candidates()
                    ->where('classification', $itemData->classification)
                    ->whereJsonContains('data->stdItem->Tags', $paintPrefix)), 2);

            if (count($tagGroup) > 1) {
                return $tagGroup;
            }
        }

        return $this->findVariantGroupFromClassName($itemData);
    }

    /**
     * @return array{0: array<string, array<int, ItemData>>, 1: array<string, string>, 2: array<int, string>}
     *                                                                                                        line key => members, line key => display line, item id => line key
     */
    private function armorLaneBuckets(string $classification): array
    {
        $cacheKey = sprintf('armorlane|%d|%s', $this->gameVersionId, $classification);

        if (array_key_exists($cacheKey, $this->lineBucketCache)) {
            return $this->lineBucketCache[$cacheKey];
        }

        $laneItems = $this->orderedCandidates($this->candidates()
            ->where('is_player_relevant', true)
            ->where('classification', $classification));

        $entries = [];

        foreach ($laneItems as $member) {
            $line = self::armorLine($member->classification, $member->name);

            if ($line !== null) {
                $entries[] = ['item' => $member, 'words' => preg_split('/\s+/', $line), 'display' => $line];
            }
        }

        $exactCounts = array_count_values(array_map(
            static fn (array $entry): string => mb_strtolower($entry['display']),
            $entries
        ));

        usort($entries, static fn (array $a, array $b): int => strlen(implode(' ', $b['words'])) <=> strlen(implode(' ', $a['words'])));

        $buckets = [];
        $display = [];
        $assign = [];

        foreach ($entries as $entry) {
            $words = $entry['words'];

            while (true) {
                $key = mb_strtolower(implode(' ', $words));

                if (($exactCounts[$key] ?? 0) >= 2 || isset($buckets[$key])) {
                    $buckets[$key][] = $entry['item'];
                    $display[$key] ??= implode(' ', array_slice($entry['words'], 0, count($words)));
                    $assign[$entry['item']->id] = $key;

                    break;
                }

                $prefixTarget = null;

                foreach ($buckets as $bucketKey => $_) {
                    if (str_starts_with($bucketKey, $key.' ')) {
                        $prefixTarget = $bucketKey;

                        break;
                    }
                }

                if ($prefixTarget !== null) {
                    $buckets[$prefixTarget][] = $entry['item'];
                    $assign[$entry['item']->id] = $prefixTarget;

                    break;
                }

                if (count($words) === 1) {
                    $buckets[$key][] = $entry['item'];
                    $display[$key] ??= implode(' ', $words);
                    $assign[$entry['item']->id] = $key;

                    break;
                }

                array_pop($words);
            }
        }

        foreach ($laneItems as $member) {
            if (isset($assign[$member->id])) {
                continue;
            }

            $normalized = mb_strtolower(str_replace("\u{00A0}", ' ', (string) $member->name));
            $bestKey = null;
            $bestLength = 0;

            foreach ($display as $key => $line) {
                $lineLower = mb_strtolower($line);

                if (($normalized === $lineLower || str_starts_with($normalized, $lineLower.' '))
                    && mb_strlen($lineLower) > $bestLength) {
                    $bestKey = $key;
                    $bestLength = mb_strlen($lineLower);
                }
            }

            if ($bestKey !== null) {
                $buckets[$bestKey][] = $member;
                $assign[$member->id] = $bestKey;
            }
        }

        return $this->lineBucketCache[$cacheKey] = [$buckets, $display, $assign];
    }

    /**
     * @return array<int, ItemData>
     */
    private function findArmorLineGroup(ItemData $itemData): array
    {
        $line = self::armorLine($itemData->classification, $itemData->name);

        if ($line === null) {
            if (self::isCrossLaneArmorSpelling($itemData->classification, $itemData->name)) {
                return [];
            }

            [$buckets, , $assign] = $this->armorLaneBuckets((string) $itemData->classification);

            $joined = $buckets[$assign[$itemData->id] ?? ''] ?? [];

            if (count($joined) > 1) {
                return $joined;
            }

            $fallback = str_starts_with((string) $itemData->type, 'Char_')
                ? $this->findVariantGroupFromStem($itemData)
                : $this->findTagOrClassNameGroup($itemData);

            return array_values(array_filter(
                $fallback,
                fn (ItemData $member): bool => self::armorLine($member->classification, $member->name) === null
            ));
        }

        [$buckets, , $assign] = $this->armorLaneBuckets((string) $itemData->classification);

        $mine = $buckets[$assign[$itemData->id] ?? ''] ?? [];

        return count($mine) > 1 ? $mine : [];
    }

    private static function nameCarriesSlotWord(string $name, string $slot): bool
    {
        return preg_match('/(^|\s)'.preg_quote($slot, '/').'(\s|$)/i', $name) === 1;
    }

    /**
     * @return array<int, ItemData> [] when the item has no >=2-member component
     */
    private function findWeaponDomainGroup(ItemData $itemData): array
    {
        return $this->weaponDomainComponents()[$itemData->id] ?? [];
    }

    /**
     * @return array<int, array<int, ItemData>> item id -> component members
     */
    private function weaponDomainComponents(): array
    {
        if ($this->weaponComponents !== null) {
            return $this->weaponComponents;
        }

        $domain = $this->orderedCandidates($this->candidates()
            ->where('classification', 'like', 'FPS.Weapon%')
            ->where('is_player_relevant', true));

        $stemById = [];
        $stemBuckets = [];
        $familyBuckets = [];

        foreach ($domain as $item) {
            [$stem, $kind] = $this->extractWeaponNameStemAndKind($item->name);
            $stemById[$item->id] = $stem;

            $bucketKey = $stem."\u{1F}".($kind ?? "\u{1E}")."\u{1F}"
                .((string) $item->manufacturer_id)."\u{1F}"
                .((string) $item->type)."\u{1F}".($item->sub_type ?? "\u{1E}");
            $stemBuckets[$bucketKey][] = $item;

            $family = $this->extractWeaponFamily($item->class_name ?? '');

            if ($family !== null) {
                $familyKey = $family."\u{1F}".((string) $item->manufacturer_id)."\u{1F}"
                    .((string) $item->type)."\u{1F}".($item->sub_type ?? "\u{1E}");
                $familyBuckets[$familyKey]['family'] = $family;
                $familyBuckets[$familyKey]['members'][] = $item;
            }
        }

        $unionBuckets = array_values($stemBuckets);

        foreach ($familyBuckets as ['family' => $family, 'members' => $members]) {
            $hasAnchor = false;
            $stems = [];

            foreach ($members as $member) {
                $hasAnchor = $hasAnchor || ($member->class_name ?? '') === $family;
                $stems[$stemById[$member->id]] = true;
            }

            if ($hasAnchor && count($stems) >= 2) {
                $unionBuckets[] = $members;
            }
        }

        $roots = self::rootAssignments($domain, $unionBuckets);

        $components = [];

        foreach ($domain as $item) {
            $components[$roots[$item->id]][] = $item;
        }

        $componentsById = [];

        foreach ($components as $members) {
            if (count($members) >= 2) {
                foreach ($members as $member) {
                    $componentsById[$member->id] = $members;
                }
            }
        }

        return $this->weaponComponents = $componentsById;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function extractWeaponNameStemAndKind(?string $name): array
    {
        if ($name === null || $name === '') {
            return ['', null];
        }

        $normalized = str_replace(["\u{00A0}", "\u{202F}"], ' ', $name);
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $normalized));

        $normalized = (string) preg_replace('/"[^"]*"/', '', $normalized);
        $normalized = (string) preg_replace("/'[^']*'/", '', $normalized);
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $normalized));

        $kind = null;
        $stemTokens = [];

        if (preg_match('/\(\d+(?:\.\d+)?x(?: [^)]+)?\)$/u', $normalized, $zoom) === 1) {
            $kind = $zoom[0];
            $stemTokens = $this->weaponNameTokens(substr($normalized, 0, -strlen($zoom[0])));
        } else {
            $tokens = $this->weaponNameTokens((string) preg_replace('/\([^)]*\)$/u', '', $normalized));

            if ($tokens !== [] && in_array($tokens[count($tokens) - 1], ['Magazine', 'Battery', 'Canister', 'Refill'], true)) {
                $kind = $tokens[count($tokens) - 1];
                $stemTokens = array_slice($tokens, 0, -1);

                $weaponWord = $this->matchWeaponKindSuffix($stemTokens);

                if ($weaponWord !== null) {
                    $stemTokens = array_slice($stemTokens, 0, -count(explode(' ', $weaponWord)));
                }
            } else {
                if ($tokens !== [] && in_array($tokens[count($tokens) - 1], ['Red', 'Blue', 'Yellow', 'Green', 'Orange', 'Purple', 'Teal'], true)) {
                    array_pop($tokens);
                }

                $matched = $this->matchWeaponKindSuffix($tokens);

                if ($matched !== null) {
                    $kindTokens = array_values(array_filter(
                        explode(' ', $matched),
                        static fn (string $token): bool => ! in_array($token, ['Laser', 'Twin', 'Assault', 'Frag', 'Toy', 'Combat'], true),
                    ));

                    $kind = $kindTokens === [] ? $matched : implode(' ', $kindTokens);
                    $stemTokens = array_slice($tokens, 0, -count(explode(' ', $matched)));
                } else {
                    $stemTokens = $tokens;
                }
            }
        }

        if ($stemTokens !== [] && in_array($stemTokens[0], ['Cyan', 'Pink', 'Green', 'Orange', 'Red', 'Yellow'], true)) {
            array_shift($stemTokens);
        }

        while (count($stemTokens) > 1 && in_array($stemTokens[count($stemTokens) - 1], ['Energy', 'Laser'], true)) {
            array_pop($stemTokens);
        }

        return [implode(' ', $stemTokens), $kind];
    }

    /** @return array<int, string> */
    private function weaponNameTokens(string $value): array
    {
        $tokens = preg_split('/\s+/u', trim($value)) ?: [];

        return array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function matchWeaponKindSuffix(array $tokens): ?string
    {
        $best = null;

        foreach (self::WEAPON_KIND_LEXICON as $candidate) {
            $candidateTokens = explode(' ', $candidate);

            if (count($tokens) < count($candidateTokens)) {
                continue;
            }

            if ($candidateTokens !== array_slice($tokens, -count($candidateTokens))) {
                continue;
            }

            if ($best === null || strlen($candidate) > strlen($best)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private function extractWeaponFamily(string $className): ?string
    {
        if ($className === '') {
            return null;
        }

        $segments = explode('_', $className);

        if (strcasecmp($segments[0], 'carryable') === 0) {
            return null;
        }

        foreach ($segments as $i => $segment) {
            if (preg_match('/^\d{2}$/', $segment) !== 1 && preg_match('/^s\d$/', $segment) !== 1) {
                continue;
            }

            $family = array_slice($segments, 0, $i + 1);

            if (in_array($segments[$i + 1] ?? null, ['mag', 'missile', 'rocket'], true)) {
                $family[] = $segments[$i + 1];
            }

            return implode('_', $family);
        }

        return $className;
    }

    /** @return array<int,ItemData> */
    private function findVariantGroupFromStem(ItemData $itemData): array
    {
        $stem = $this->extractNameStem($itemData);

        if ($stem === null) {
            return [];
        }

        $component = $this->stemPartition($this->stemBucketPeers($itemData, $stem), $itemData);

        if ($component === null) {
            return [];
        }

        $merged = $this->mergeComponentsByLeaf($component);

        return count($merged) > 1 ? $merged : [];
    }

    private function extractNameStem(ItemData $itemData): ?string
    {
        $name = $itemData->name;

        if ($name === null || $name === '') {
            return null;
        }

        $normalized = str_replace(["\u{00A0}", "\u{202F}"], ' ', $name);
        $tokens = preg_split('/\s+/u', trim($normalized)) ?: [];
        $tokens = array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));

        if (count($tokens) < 2) {
            return null;
        }

        return implode(' ', array_slice($tokens, 0, 2));
    }

    /** @return array<int, ItemData> */
    private function stemBucketPeers(ItemData $itemData, string $stem): array
    {
        $lane = $this->stemLaneKey($itemData);
        if (! isset($this->stemBuckets[$lane])) {
            $buckets = [];
            foreach ($this->stemLanePeers($itemData) as $peer) {
                $peerStem = $this->extractNameStem($peer);
                if ($peerStem !== null) {
                    $buckets[$peerStem][] = $peer;
                }
            }
            $this->stemBuckets[$lane] = $buckets;
        }

        return $this->stemBuckets[$lane][$stem] ?? [];
    }

    private function stemLaneKey(ItemData $itemData): string
    {
        return serialize([$itemData->manufacturer_id, $itemData->type, $itemData->sub_type]);
    }

    /** @return list<ItemData> */
    private function stemLanePeers(ItemData $itemData): array
    {
        return $this->cachedQuery('stem-lane|'.$this->stemLaneKey($itemData), fn (): Builder => $this->candidates()
            ->where('manufacturer_id', $itemData->manufacturer_id)
            ->where('type', $itemData->type)
            ->where('sub_type', $itemData->sub_type)
            ->where('is_player_relevant', true));
    }

    /**
     * @param  array<int, ItemData>  $bucket
     * @return array<int, ItemData>|null
     */
    private function stemPartition(array $bucket, ItemData $subject): ?array
    {
        if ($bucket === []) {
            return null;
        }

        $leavesById = [];
        foreach ($bucket as $member) {
            $leavesById[$member->id] = $this->setTagTaxonomy()->roleLeafNames($member, 'Set');
        }

        $parent = [];
        foreach ($bucket as $member) {
            $parent[$member->id] = $member->id;
        }

        $tagged = array_values(array_filter($bucket, static fn (ItemData $member): bool => $leavesById[$member->id] !== []));

        $pairBuckets = [];
        for ($i = 0, $max = count($tagged); $i < $max; $i++) {
            for ($j = $i + 1; $j < $max; $j++) {
                if (array_intersect_key($leavesById[$tagged[$i]->id], $leavesById[$tagged[$j]->id]) !== []) {
                    $pairBuckets[] = [$tagged[$i], $tagged[$j]];
                }
            }
        }

        $rootsById = self::rootAssignments($tagged, $pairBuckets);

        $components = [];
        foreach ($tagged as $member) {
            $components[$rootsById[$member->id]][] = $member;
        }

        $majorityRoot = null;
        $majoritySize = 0;
        $majorityLabel = null;
        foreach ($components as $root => $members) {
            $label = min(array_map(static fn (ItemData $member): string => min($leavesById[$member->id]), $members));

            if (count($members) > $majoritySize || (count($members) === $majoritySize && $majorityLabel !== null && $label < $majorityLabel)) {
                $majorityRoot = $root;
                $majoritySize = count($members);
                $majorityLabel = $label;
            }
        }

        $subjectComponent = [];
        $subjectRoot = $leavesById[$subject->id] !== [] ? $rootsById[$subject->id] : $majorityRoot;

        foreach ($bucket as $member) {
            $root = $leavesById[$member->id] !== [] ? $rootsById[$member->id] : $majorityRoot;

            if ($root === $subjectRoot) {
                $subjectComponent[] = $member;
            }
        }

        return $subjectComponent;
    }

    /**
     * @param  array<int, ItemData>  $component
     * @return array<int, ItemData>
     */
    private function mergeComponentsByLeaf(array $component): array
    {
        $partTagUuids = $this->setTagTaxonomy()->roleRowUuids('Part');

        if ($partTagUuids === []) {
            Log::warning('game_entity_tags has no "Part" rows; cross-stem leaf merge disabled');

            return $component;
        }

        $common = null;
        foreach ($component as $member) {
            $leaves = $this->setTagTaxonomy()->roleLeafNames($member, 'Set');

            if ($leaves === []) {
                continue;
            }

            $common = $common === null ? $leaves : array_intersect_key($common, $leaves);
        }

        if ($common === null || count($common) !== 1) {
            return $component;
        }

        $leafUuid = (string) key($common);

        foreach ($component as $member) {
            if (in_array($common[$leafUuid], $this->setTagTaxonomy()->roleLeafNames($member, 'Manufacturer'), true)) {
                return $component;
            }
        }

        $partNames = [];
        foreach ($component as $member) {
            foreach ($this->setTagTaxonomy()->roleLeafNames($member, 'Part') as $name) {
                $partNames[$name] = true;
            }
        }

        if (count($partNames) > 1) {
            return $component;
        }

        $partName = $partNames === [] ? null : array_key_first($partNames);
        $reference = $component[0];

        $merged = [];
        foreach ($component as $member) {
            $merged[$member->id] = $member;
        }

        foreach ($this->stemLanePeers($reference) as $peer) {
            if (isset($merged[$peer->id])) {
                continue;
            }

            if (! isset($this->setTagTaxonomy()->roleLeafNames($peer, 'Set')[$leafUuid])) {
                continue;
            }

            $peerPartNames = array_values($this->setTagTaxonomy()->roleLeafNames($peer, 'Part'));

            $partsCompatible = $partName === null
                ? $peerPartNames === []
                : $peerPartNames === [$partName];

            if (! $partsCompatible) {
                continue;
            }

            $merged[$peer->id] = $peer;
        }

        $result = array_values($merged);
        usort($result, static fn (ItemData $a, ItemData $b): int => [$a->class_name ?? '', $a->id] <=> [$b->class_name ?? '', $b->id]);

        return $result;
    }

    /** @return array<int,ItemData> */
    private function findVariantGroupFromTags(ItemData $itemData): array
    {
        $tags = $this->extractStdItemTags($itemData);
        $groupSignature = $this->resolveVariantGroupSignature($tags);

        if ($groupSignature === null) {
            return [];
        }

        $sig = implode(',', array_map(strtolower(...), $groupSignature));
        $cacheKey = sprintf('tag|%d|%s|%s', $this->gameVersionId, $sig, $this->buildTypeFilterSuffix($itemData));

        $rawResults = $this->cachedLookup($cacheKey, function () use ($itemData, $groupSignature): array {
            $indexed = $this->indexedCandidatesForTags($groupSignature, $itemData);
            if ($indexed !== null) {
                return $indexed;
            }

            $query = $this->candidates();

            foreach ($groupSignature as $sigTag) {
                $query->whereJsonContains('data->stdItem->Tags', $sigTag);
            }

            $this->applyVariantTypeFilter($query, $itemData);

            return $this->orderedCandidates($query);
        });

        return $this->filterByClassNamePrefix($itemData, $rawResults);
    }

    private function resolveVariantGroupSignature(array $tags): ?array
    {
        $signatureTags = [];

        foreach ($tags as $tag) {
            if (stripos($tag, 'set_') !== 0 && stripos($tag, 'color_') !== 0 && ! $this->isIgnoredVariantTag($tag)) {
                $signatureTags[] = $tag;
            }
        }

        if ($signatureTags === []) {
            return null;
        }

        return $signatureTags;
    }

    private function isIgnoredVariantTag(string $tag): bool
    {
        $lower = strtolower($tag);

        return str_starts_with($lower, 'sm_')
            || str_starts_with($lower, '$')
            || in_array($lower, ['flightready', 'helmet', 'missionquestitem', 'weaponmountusable'], true);
    }

    private function filterByClassNamePrefix(ItemData $itemData, array $results): array
    {
        $prefix = $this->extractClassNamePrefix($itemData->class_name ?? '');

        if ($prefix === null) {
            $prefix = $this->resolveFallbackPrefix($itemData->class_name ?? '');
        }

        if ($prefix === null) {
            return [];
        }

        return array_values(array_filter(
            $results,
            function (ItemData $member) use ($prefix): bool {
                $memberPrefix = $this->extractClassNamePrefix($member->class_name ?? '');
                if ($memberPrefix !== null) {
                    return $memberPrefix === $prefix;
                }

                return $this->resolveFallbackPrefix($member->class_name ?? '') === $prefix;
            },
        ));
    }

    /** @return array<int,ItemData> */
    private function findVariantGroupFromClassName(ItemData $itemData): array
    {
        $className = $itemData->class_name;

        if ($className === null || $className === '') {
            return [];
        }

        $prefix = $this->extractClassNamePrefix($className);

        if ($prefix === null) {
            return [];
        }

        $cacheKey = sprintf('cn|%d|%s|%s', $this->gameVersionId, $prefix, $this->buildTypeFilterSuffix($itemData));
        $escapedPrefix = str_replace('_', '!_', $prefix);

        return $this->cachedLookup($cacheKey, function () use ($itemData, $prefix, $escapedPrefix): array {
            if ($this->classPrefixIndex !== null && strpbrk($prefix, self::UNESCAPED_LIKE_PATTERN_CHARS) === false) {
                return $this->filterIndexedCandidateTypes($this->classPrefixIndex[$prefix] ?? [], $itemData);
            }

            $query = $this->candidates()->where(function (Builder $q) use ($prefix, $escapedPrefix): void {
                $q->where('class_name', $prefix)
                    ->orWhereRaw("class_name LIKE ? ESCAPE '!'", [$escapedPrefix.'!_%']);
            });

            $this->applyVariantTypeFilter($query, $itemData);

            return $this->orderedCandidates($query);
        });
    }

    private function resolveFallbackPrefix(string $className): ?string
    {
        $segments = explode('_', $className);

        return count($segments) > 2
            ? implode('_', array_slice($segments, 0, -1))
            : null;
    }

    private function setTagTaxonomy(): SetTagTaxonomy
    {
        return $this->taxonomy ??= SetTagTaxonomy::fromDatabase();
    }

    /**
     * @param  array{uuid?: string, name?: string, classification?: string}|null  $member
     */
    private static function memberOwnColorway(?array $member): ?string
    {
        if ($member === null) {
            return null;
        }

        $name = $member['name'] ?? null;

        if ($name === null || $name === '') {
            return null;
        }

        if (preg_match('/"([^"]+)"/u', $name, $m) === 1
            && isset(self::ARMOR_LANE_SLOT[(string) ($member['classification'] ?? '')])) {
            return trim($m[1]);
        }

        $line = self::armorLine($member['classification'] ?? null, $name);

        if ($line === null) {
            return null;
        }

        $colorway = self::armorColorway($member['classification'] ?? null, $name, $line);

        return ($colorway !== null && $colorway !== '') ? $colorway : null;
    }

    /**
     * @param  array<string, string>  $map  uuid => label, modified in place
     * @param  array<string, string>  $originalNames  uuid => original name
     * @param  array<string, bool>  $preStrippedUuids
     * @param  array<string, bool>  $ownLabeled  uuids labeled from their own name parse;
     *                                           the restore fallback must not overwrite them
     */
    private static function stripMajorityLeadingWord(array &$map, ?array $base, array $preStrippedUuids, array $originalNames, array $ownLabeled = []): void
    {
        $baseUuid = $base['uuid'] ?? null;
        $counts = [];
        $pool = 0;

        foreach ($map as $uuid => $label) {
            if ($uuid === $baseUuid || ! isset($preStrippedUuids[$uuid])) {
                continue;
            }

            if (preg_match('/^(\S+)\s+\S/', $label, $m) !== 1) {
                continue;
            }

            if (! in_array($m[1], self::SLOT_WORDS, true)) {
                continue;
            }

            $counts[$m[1]] = ($counts[$m[1]] ?? 0) + 1;
            $pool++;
        }

        if ($pool < 2 || $counts === []) {
            return;
        }

        arsort($counts);
        $word = array_key_first($counts);
        $second = array_slice($counts, 1, 1);

        if ($second !== [] && reset($second) === $counts[$word]) {
            return;
        }

        if ($counts[$word] < $pool * 2 / 3) {
            return;
        }

        $prefix = $word.' ';

        foreach ($map as $uuid => $label) {
            if ($uuid === $baseUuid || ! isset($preStrippedUuids[$uuid]) || isset($ownLabeled[$uuid])) {
                continue;
            }

            $remainder = str_starts_with($label, $prefix) ? trim(mb_substr($label, strlen($prefix))) : '';

            $map[$uuid] = $remainder !== ''
                ? $remainder
                : '"'.($originalNames[$uuid] ?? $label).'"';
        }
    }

    private static function stripCommonSuffix(array &$map): void
    {
        $values = array_filter($map, fn (string $v): bool => $v !== 'Base' && $v !== '');

        if (count($values) < 2) {
            return;
        }

        $reversed = array_map(static fn (string $s): string => strrev($s), array_values($values));
        $lcp = self::longestCommonPrefix($reversed);
        $suffix = $lcp !== null ? strrev($lcp) : null;

        if ($suffix === null || ! str_starts_with($suffix, ' ') || mb_strlen(trim($suffix)) === 0) {
            return;
        }

        foreach ($map as $uuid => $name) {
            if ($name === 'Base') {
                continue;
            }

            if (str_ends_with($name, $suffix)) {
                $stripped = trim(substr($name, 0, -mb_strlen($suffix)));
                $map[$uuid] = $stripped === '' ? 'Base' : $stripped;
            }
        }
    }

    private static function trimTrailingSlotOrTypeWord(string $name): ?string
    {
        $name = trim($name);
        $parts = preg_split('/\s+/u', $name) ?: [];

        if (count($parts) < 2) {
            return null;
        }

        $last = (string) end($parts);
        $lastLower = mb_strtolower($last);

        if (! in_array($lastLower, ['helmet', 'arms', 'legs', 'core', 'undersuit', 'backpack', 'rifle'], true)) {
            return null;
        }

        array_pop($parts);
        $trimmed = trim(implode(' ', $parts));

        return $trimmed !== '' ? $trimmed : null;
    }

    private function extractStdItemTags(ItemData $itemData): array
    {
        if (array_key_exists($itemData->id, $this->tagsCache)) {
            return $this->tagsCache[$itemData->id];
        }

        $tags = Arr::get($itemData->data, 'stdItem.Tags', []);

        if (! is_array($tags)) {
            $tags = [];
        }

        $rawTags = Arr::get($itemData->data, 'tags');

        if (is_string($rawTags)) {
            $tags = array_merge($tags, preg_split('/\s+/', trim($rawTags)) ?: []);
        }

        $tags = array_filter($tags, static fn ($tag) => is_string($tag) && trim($tag) !== '');

        return $this->tagsCache[$itemData->id] = array_values(array_unique($tags));
    }

    /**
     * @param  array<int, ItemData>  $members
     * @return list<ItemData>
     */
    private function filterIndexedCandidateTypes(array $members, ItemData $subject): array
    {
        return array_values(array_filter($members, static function (ItemData $candidate) use ($subject): bool {
            if ($subject->classification !== null) {
                return $candidate->classification === $subject->classification;
            }

            return ($subject->type === null || $subject->type === $candidate->type)
                && ($subject->sub_type === null || $subject->sub_type === $candidate->sub_type);
        }));
    }

    private function applyVariantTypeFilter(Builder $query, ItemData $itemData): void
    {
        if ($itemData->classification !== null) {
            $query->where('classification', $itemData->classification);

            return;
        }

        if ($itemData->type !== null) {
            $query->where('type', $itemData->type);
        }

        if ($itemData->sub_type !== null) {
            $query->where('sub_type', $itemData->sub_type);
        }
    }

    private function buildTypeFilterSuffix(ItemData $itemData): string
    {
        if ($itemData->classification !== null) {
            return strtolower($itemData->classification);
        }

        return strtolower((string) $itemData->type).'|'.strtolower((string) $itemData->sub_type);
    }

    private function extractColorIndex(ItemData $itemData): ?int
    {
        $tags = $this->extractStdItemTags($itemData);

        foreach ($tags as $tag) {
            if (preg_match('/^color_(\d+)$/i', $tag, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    private static function nullIfEmpty(string $value): ?string
    {
        return $value !== '' ? $value : null;
    }

    /**
     * @param  array<int, ItemData>  $members
     * @param  array<int, array<int, ItemData>>  $buckets
     * @return array<int, int> item id -> root id
     */
    private static function rootAssignments(array $members, array $buckets): array
    {
        $parent = [];

        foreach ($members as $member) {
            $parent[$member->id] = $member->id;
        }

        foreach ($buckets as $bucket) {
            foreach (array_slice($bucket, 1) as $member) {
                $parent[self::findRoot($parent, $member->id)] = self::findRoot($parent, $bucket[0]->id);
            }
        }

        $roots = [];

        foreach ($members as $member) {
            $roots[$member->id] = self::findRoot($parent, $member->id);
        }

        return $roots;
    }

    private static function findRoot(array &$parent, int $id): int
    {
        while ($parent[$id] !== $id) {
            $parent[$id] = $parent[$parent[$id]];
            $id = $parent[$id];
        }

        return $id;
    }

    /** @return array<int, ItemData> */
    private function cachedQuery(string $cacheKey, callable $queryBuilder): array
    {
        return $this->cachedLookup($cacheKey, fn (): array => $this->orderedCandidates($queryBuilder()));
    }

    /** @return list<ItemData> */
    private function cachedLookup(string $cacheKey, callable $lookup, int $minCount = 1): array
    {
        if (array_key_exists($cacheKey, $this->queryCache)) {
            return $this->queryCache[$cacheKey];
        }

        $results = $lookup();

        if (count($results) < $minCount) {
            $results = [];
        }

        return $this->queryCache[$cacheKey] = $results;
    }

    /** @return list<ItemData> */
    private function orderedCandidates(Builder $query): array
    {
        return $query->orderBy('class_name')->orderBy('id')
            ->chunkMap(self::keepOnlyVariantTags(...), 500)->all();
    }

    private static function keepOnlyVariantTags(ItemData $item): ItemData
    {
        $data = json_decode($item->getRawOriginal('data') ?? 'null');
        $item->data = json_encode([
            'stdItem' => ['Tags' => $data->stdItem->Tags ?? null],
            'tags' => $data->tags ?? null,
            'entity_tag_map' => $data->entity_tag_map ?? null,
        ], JSON_THROW_ON_ERROR);
        $item->syncOriginal();

        return $item;
    }
}
