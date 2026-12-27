<?php

declare(strict_types=1);

namespace App\Services\Parser\CommLink;

use Symfony\Component\DomCrawler\Crawler;

/**
 * A Comm-Link page that RSI's platform client renders in the browser.
 *
 * The HTML only holds metadata, and the address the client loads the content from.
 */
final readonly class PlatformClientPage
{
    private const PROPS_ATTRIBUTE = 'data-platform-client-props';

    private const CONTENT_URL_PATTERN = '#^https://(?:[a-z0-9-]+\.)*robertsspaceindustries\.com/#i';

    /**
     * @param  array<string, mixed>  $content
     * @param  array<int, mixed>  $breadcrumbs
     */
    private function __construct(
        private array $content,
        private array $breadcrumbs,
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

        if ($script->count() === 0) {
            return null;
        }

        // Pages in the old layout also load the client, but give it no component to render.
        $props = json_decode((string) $script->attr(self::PROPS_ATTRIBUTE), true);

        if (! is_string($props['routerParams']['component'] ?? null)) {
            return null;
        }

        $content = $props['routerParams']['props']['content'] ?? null;
        $jsonLd = $crawler->filter('script#json-ld-breadcrumbs');
        $breadcrumbs = $jsonLd->count() > 0
            ? (json_decode($jsonLd->text(), true)['itemListElement'] ?? null)
            : null;

        return new self(
            is_array($content) ? $content : [],
            is_array($breadcrumbs) ? $breadcrumbs : [],
        );
    }

    public function contentUrl(): ?string
    {
        $url = $this->content['htmlUrl'] ?? null;

        return is_string($url) && preg_match(self::CONTENT_URL_PATTERN, $url) === 1 ? $url : null;
    }

    public function title(): ?string
    {
        return $this->name(array_last($this->breadcrumbs));
    }

    public function channel(): ?string
    {
        foreach ($this->breadcrumbs as $breadcrumb) {
            if (preg_match('#/comm-link/[^/]+/?$#', (string) ($breadcrumb['item']['@id'] ?? '')) === 1) {
                return $this->name($breadcrumb);
            }
        }

        return null;
    }

    private function name(mixed $breadcrumb): ?string
    {
        $name = $breadcrumb['item']['name'] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }
}
