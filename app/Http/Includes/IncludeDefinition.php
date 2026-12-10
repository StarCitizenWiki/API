<?php

declare(strict_types=1);

namespace App\Http\Includes;

use Spatie\QueryBuilder\AllowedInclude;
use Spatie\QueryBuilder\Includes\IncludeInterface;

final class IncludeDefinition
{
    /**
     * @param  string  $name  Public-facing include name (e.g. 'shops.items')
     * @param  AllowedInclude|null  $spatieInclude  The Spatie AllowedInclude, or null for always-loaded relations
     */
    public function __construct(
        public readonly string $name,
        public readonly ?AllowedInclude $spatieInclude = null,
    ) {}

    public static function relationship(string $name, ?string $relation = null): self
    {
        return new self(
            $name,
            AllowedInclude::relationship($name, $relation ?? $name),
        );
    }

    public static function custom(string $name, IncludeInterface $include): self
    {
        return new self(
            $name,
            AllowedInclude::custom($name, $include),
        );
    }

    /**
     * @param  callable  $callback  function (Illuminate\Database\Eloquent\Relation $query): void
     */
    public static function callback(string $name, callable $callback): self
    {
        return new self(
            $name,
            AllowedInclude::callback($name, $callback),
        );
    }

    /**
     * A relation that is always loaded via ->with() in the controller.
     * Not registered with Spatie, but still advertised in metadata for documentation.
     */
    public static function alwaysLoaded(string $name): self
    {
        return new self($name);
    }

    public function toSpatieInclude(): ?AllowedInclude
    {
        return $this->spatieInclude;
    }

    /**
     * @param  array<int, IncludeDefinition>  $definitions
     * @return array<int, AllowedInclude>
     */
    public static function toSpatieIncludes(array $definitions): array
    {
        return array_values(array_filter(
            array_map(static fn (self $d): ?AllowedInclude => $d->toSpatieInclude(), $definitions),
        ));
    }

    /**
     * @param  array<int, IncludeDefinition>  $definitions
     * @return array<int, string>
     */
    public static function toNames(array $definitions): array
    {
        return array_map(static fn (self $d): string => $d->name, $definitions);
    }
}
