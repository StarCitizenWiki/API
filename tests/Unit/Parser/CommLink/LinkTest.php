<?php

declare(strict_types=1);

use App\Models\Rsi\CommLink\Link as LinkModel;
use App\Services\Parser\CommLink\Link as LinkParser;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;

uses(LazilyRefreshDatabase::class);

describe('anchor links', function (): void {
    it('extracts absolute anchors in component content with their labels', function (string $article, string $url, string $label): void {
        $html = '<div id="layout-system">'.$article.'</div>';

        $ids = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($ids)->toHaveCount(1);

        $link = LinkModel::query()->findOrFail($ids[0]);
        expect($link->href)->toBe($url)
            ->and($link->text)->toBe($label);
    })->with([
        '21432: encoded article body' => [
            '<g-article body="&lt;p&gt;See &lt;a href=&quot;https://robertsspaceindustries.com/comm-link/21373&quot;&gt;September report&lt;/a&gt;&lt;a href=&quot;/relative&quot;&gt;Next&lt;/a&gt;&lt;/p&gt;"></g-article>',
            'https://robertsspaceindustries.com/comm-link/21373',
            'September report',
        ],
        '21434: repeated anchor in FAQ answers' => [
            <<<'HTML'
            <g-faq :question-list='[{"answer":"<p>Check <a href=\"https://www.twitch.tv/drops/inventory\">Drops</a></p>"},{"answer":"<p>Open <a href=\"https://www.twitch.tv/drops/inventory\"><strong>Drops</strong></a></p>"}]'></g-faq>
            HTML,
            'https://www.twitch.tv/drops/inventory',
            'Drops',
        ],
    ]);

    it('accepts only web URLs in component content', function (): void {
        $html = <<<'HTML'
            <div id="layout-system">
                <g-article body="&lt;p&gt;&lt;a href=&quot;ftp://example.com/archive&quot;&gt;File&lt;/a&gt; or &lt;a href=&quot;//example.com/article&quot;&gt;Web page&lt;/a&gt;&lt;/p&gt;"></g-article>
            </div>
            HTML;

        $ids = (new LinkParser(new Crawler($html)))->getLinkIds();
        $links = LinkModel::query()->whereKey($ids)->pluck('href');

        expect($links->all())->toBe(['https://example.com/article']);
    });

    it('extracts external links with their text', function (): void {
        $html = <<<'HTML'
<div id="post">
    <p>Hello world</p>
    <a href="https://example.com/page">Example Page</a>
    <a href="/comm-link/relative">Relative Link</a>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toHaveCount(1);

        $link = LinkModel::query()->firstOrFail();

        expect($link->href)->toBe('https://example.com/page')
            ->and($link->text)->toBe('Example Page');
    });
});

describe('iframe links', function (): void {
    it('extracts an iframe with a https src', function (): void {
        $html = <<<'HTML'
<div id="post">
    <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toHaveCount(1);

        $link = LinkModel::query()->firstOrFail();

        expect($link->href)->toBe('https://www.youtube.com/embed/dQw4w9WgXcQ')
            ->and($link->text)->toBe('iframe');
    });

    it('prefixes protocol-relative iframe srcs with https', function (): void {
        $html = <<<'HTML'
<div id="post">
    <iframe src="//www.youtube.com/embed/dQw4w9WgXcQ"></iframe>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toHaveCount(1);

        $link = LinkModel::query()->firstOrFail();

        expect($link->href)->toBe('https://www.youtube.com/embed/dQw4w9WgXcQ')
            ->and($link->text)->toBe('iframe');
    });

    it('prefers data-src over src', function (): void {
        $html = <<<'HTML'
<div id="post">
    <iframe src="about:blank" data-src="https://www.youtube.com/embed/dQw4w9WgXcQ" data-cookieconsent="marketing"></iframe>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toHaveCount(1);

        $link = LinkModel::query()->firstOrFail();

        expect($link->href)->toBe('https://www.youtube.com/embed/dQw4w9WgXcQ')
            ->and($link->text)->toBe('iframe');
    });

    it('skips cookiebot consent iframes', function (): void {
        $html = <<<'HTML'
<div id="post">
    <iframe src="https://consent.cookiebot.com/abcdef/index.html"></iframe>
    <iframe src="about:blank" data-src="https://consent.cookiebot.com/abcdef"></iframe>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toBe([])
            ->and(LinkModel::query()->count())->toBe(0);
    });

    it('uses the iframe title as link text', function (): void {
        $html = <<<'HTML'
<div id="post">
    <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" title="Star Citizen Trailer"></iframe>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toHaveCount(1);

        $link = LinkModel::query()->firstOrFail();

        expect($link->href)->toBe('https://www.youtube.com/embed/dQw4w9WgXcQ')
            ->and($link->text)->toBe('Star Citizen Trailer');
    });
});

describe('video-id links', function (): void {
    it('extracts a youtube link from a video-id attribute', function (): void {
        $html = <<<'HTML'
<div id="layout-system">
    <g-trailer video-id="zNL_FgoTrjA" :picture="{}"></g-trailer>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toHaveCount(1);

        $link = LinkModel::query()->firstOrFail();

        expect($link->href)->toBe('https://www.youtube.com/watch?v=zNL_FgoTrjA')
            ->and($link->text)->toBe('video');
    });

    it('ignores an empty video-id attribute', function (): void {
        $html = <<<'HTML'
<div id="layout-system">
    <g-trailer video-id=""></g-trailer>
</div>
HTML;

        $linkIds = (new LinkParser(new Crawler($html)))->getLinkIds();

        expect($linkIds)->toBe([])
            ->and(LinkModel::query()->count())->toBe(0);
    });
});
