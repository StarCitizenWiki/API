<?php

declare(strict_types=1);

namespace App\Services\Parser\CommLink;

use Symfony\Component\DomCrawler\Crawler;

/**
 * A Comm-Link page that RSI's platform client renders in the browser.
 *
 * The HTML holds metadata, and either the content itself or the address the client loads it from.
 */
final readonly class PlatformClientPage
{
    private const PROPS_ATTRIBUTE = 'data-platform-client-props';

    private const CONTENT_URL_PATTERN = '#^https://(?:[a-z0-9-]+\.)*robertsspaceindustries\.com/#i';

    /**
     * @param  array<string, mixed>  $props
     * @param  array<int, mixed>  $breadcrumbs
     */
    private function __construct(
        private array $props,
        private array $breadcrumbs,
        private string $url,
    ) {}

    public static function fromHtml(string $html): ?self
    {
        $crawler = new Crawler;
        $crawler->addHtmlContent($html);

        return self::fromCrawler($crawler);
    }

    public static function fromCrawler(Crawler $crawler): ?self
    {
        $script = $crawler->filter('script['.self::PROPS_ATTRIBUTE.']');
        $props = json_decode($script->attr(self::PROPS_ATTRIBUTE, ''), true);

        // Pages in the old layout also load the client, but give it no component to render.
        if (! is_string($props['routerParams']['component'] ?? null)) {
            return null;
        }

        $jsonLd = json_decode($crawler->filter('script#json-ld-breadcrumbs')->text(''), true);
        $breadcrumbs = $jsonLd['itemListElement'] ?? null;

        return new self(
            $props,
            is_array($breadcrumbs) ? $breadcrumbs : [],
            $crawler->filter('meta[property="og:url"]')->attr('content', ''),
        );
    }

    /**
     * Some Comm-Link IDs redirect to other pages of the site, which use the same layout.
     */
    public function isCommLink(int $id): bool
    {
        return preg_match(sprintf('#/comm-link/[^/]*/%d-#', $id), $this->url) === 1;
    }

    public function content(): ?string
    {
        return $this->filledString($this->props['routerParams']['props']['content']['html'] ?? null);
    }

    public function contentUrl(): ?string
    {
        $url = $this->filledString($this->props['routerParams']['props']['content']['htmlUrl'] ?? null);

        return $url !== null && preg_match(self::CONTENT_URL_PATTERN, $url) === 1 ? $url : null;
    }

    public function breadcrumbTitle(): ?string
    {
        return $this->filledString($this->props['platformBar']['head']['breadCrumbCurrentItem'] ?? null);
    }

    public function channel(): ?string
    {
        $navigation = $this->props['platformBar']['data'] ?? [];
        $active = $this->filledString($navigation['active'] ?? null);
        $nodes = $navigation['nodes'] ?? [];
        $parent = $active !== null ? $this->filledString($nodes[$active]['parent'] ?? null) : null;

        if ($parent !== null && str_starts_with($parent, 'dyn_bd_first_level_')) {
            $channel = $this->filledString($nodes[$parent]['item']['title'] ?? null);

            if ($channel !== null) {
                return $channel;
            }
        }

        foreach ($this->breadcrumbs as $breadcrumb) {
            if (preg_match('#/comm-link/[^/]+/?$#', (string) ($breadcrumb['item']['@id'] ?? '')) === 1) {
                return $this->filledString($breadcrumb['item']['name'] ?? null);
            }
        }

        return null;
    }

    private function filledString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
