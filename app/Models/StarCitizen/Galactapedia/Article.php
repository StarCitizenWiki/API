<?php

declare(strict_types=1);

namespace App\Models\StarCitizen\Galactapedia;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Normalizer;
use Spatie\Translatable\HasTranslations;

class Article extends Model
{
    use HasFactory;
    use HasTranslations;

    public array $translatable = ['translation'];

    protected $table = 'galactapedia_articles';

    protected $fillable = [
        'cig_id',
        'title',
        'slug',
        'in_wiki',
        'disabled',
        'thumbnail',
        'translation',
        'categories_count',
        'tags_count',
        'templates_count',
        'related_articles_count',
    ];

    protected $casts = [
        'in_wiki' => 'boolean',
        'disabled' => 'boolean',
        'categories_count' => 'int',
        'tags_count' => 'int',
        'templates_count' => 'int',
        'related_articles_count' => 'int',
    ];

    private static array $ticks = ['’', '´', '‘', '’', '’', '’', '\'', '’', '’', 'ˈ', '`', '´'];

    public static function normalizeContent(string $translation): string
    {
        $translation = preg_replace(
            '/]\s+\(http/',
            '](http',
            $translation
        );

        $translation = preg_replace('/^(#+)\s+?(\w)/', '$1 $2', $translation);

        $translation = str_replace(['“', '”'], '"', $translation);
        $translation = str_replace(self::$ticks, '\'', $translation);

        if (! Normalizer::isNormalized($translation)) {
            $translation = Normalizer::normalize($translation);
        }

        return trim($translation);
    }

    public function getRouteKey(): string
    {
        return $this->cig_id ?? '';
    }

    public function getCleanTitleAttribute(): string
    {
        return self::normalizeContent($this->title);
    }

    public function getUrlAttribute(): string
    {
        return sprintf(
            '%s/galactapedia/article/%s-%s',
            config('api.rsi_url'),
            $this->cig_id,
            $this->slug
        );
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            Category::class,
            'galactapedia_article_categories',
            'article_id',
            'category_id',
        );
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            Tag::class,
            'galactapedia_article_tags',
            'article_id',
            'tag_id',
        );
    }

    public function properties(): HasMany
    {
        return $this->hasMany(
            ArticleProperty::class,
        );
    }

    public function related(): BelongsToMany
    {
        return $this->belongsToMany(
            __CLASS__,
            'galactapedia_article_relates',
            'article_id',
            'related_article_id',
        );
    }

    public function templates(): BelongsToMany
    {
        return $this->belongsToMany(
            Template::class,
            'galactapedia_article_templates',
            'article_id',
            'template_id',
        );
    }

    public function scopeCategory(Builder $query, mixed $value): Builder
    {
        return $query->whereHas('categories', function (Builder $categoryQuery) use ($value): void {
            $categoryQuery->where('name', $value);
        });
    }

    public function scopeTag(Builder $query, mixed $value): Builder
    {
        return $query->whereHas('tags', function (Builder $tagQuery) use ($value): void {
            $tagQuery->where('name', $value);
        });
    }

    public function scopeTemplate(Builder $query, mixed $value): Builder
    {
        return $query->whereHas('templates', function (Builder $templateQuery) use ($value): void {
            $templateQuery->where('template', $value);
        });
    }
}
