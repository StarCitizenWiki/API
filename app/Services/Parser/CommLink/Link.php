<?php

declare(strict_types=1);

namespace App\Services\Parser\CommLink;

use App\Jobs\Rsi\CommLink\Import\ImportCommLink;
use App\Models\Rsi\CommLink\Link as LinkModel;
use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;

class Link extends AbstractBaseElement
{
    private Crawler $commLink;

    /**
     * @var array<int, array{href: string, text: string}>
     */
    private array $links = [];

    public function __construct(Crawler $commLinkDocument)
    {
        $this->commLink = $commLinkDocument;
    }

    /**
     * @return array<int, int>
     */
    public function getLinkIds(): array
    {
        $this->extractLinks();

        $linkIds = [];

        collect($this->links)->unique()->each(function (array $link) use (&$linkIds): void {
            $href = $this->cleanText($link['href']);
            if (str_starts_with($href, '//')) {
                $href = 'https:'.$href;
            }

            if (! Str::isUrl($href, ['http', 'https'])) {
                return;
            }

            $linkIds[] = LinkModel::query()->firstOrCreate([
                'href' => $href,
                'text' => $this->cleanText($link['text']),
            ])->id;
        });

        return array_values(array_unique($linkIds));
    }

    private function extractLinks(): void
    {
        collect([
            ImportCommLink::POST_SELECTOR,
            ImportCommLink::SPECIAL_PAGE_SELECTOR,
        ])->each(function (string $selector): void {
            $this->extractAnchors($this->commLink->filter($selector));

            $this->commLink->filter($selector)->filterXPath('//iframe')->each(function (Crawler $crawler): void {
                $src = $crawler->attr('data-src') ?? $crawler->attr('src');

                if ($src === null || str_contains($src, 'consent.cookiebot.com')) {
                    return;
                }

                $title = trim($crawler->attr('title') ?? '');

                $this->links[] = [
                    'href' => $src,
                    'text' => $title !== '' ? $title : 'iframe',
                ];
            });

            $this->commLink->filter($selector)->filterXPath('//*[@video-id]')->each(function (Crawler $crawler): void {
                $videoId = trim($crawler->attr('video-id') ?? '');

                if ($videoId !== '') {
                    $this->links[] = [
                        'href' => 'https://www.youtube.com/watch?v='.$videoId,
                        'text' => 'video',
                    ];
                }
            });
        });

        $this->extractWalkerLinks();
    }

    private function extractAnchors(Crawler $content): void
    {
        $content->filterXPath('//a')->each(function (Crawler $crawler): void {
            $href = $crawler->attr('href');

            if ($href !== null) {
                $this->links[] = [
                    'href' => $href,
                    'text' => $crawler->text(),
                ];
            }
        });
    }

    private function extractWalkerLinks(): void
    {
        $result = (new JsonWalker)->collect($this->commLink);

        foreach ($result->textBlocks as $block) {
            if (preg_match('/<a\s/i', $block) === 1) {
                $this->extractAnchors(new Crawler($block));
            }
        }

        foreach ($result->urls as $url) {
            $this->links[] = [
                'href' => $url,
                'text' => 'json-walker',
            ];
        }
    }
}
