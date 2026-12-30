<?php

declare(strict_types=1);

use App\Models\Game\GameVersion;

beforeEach(function (): void {
    $csrfToken = 'game-version-selection-csrf-token';

    $this->withSession(['_token' => $csrfToken])
        ->withHeader('X-CSRF-TOKEN', $csrfToken);
});

it('stores selected version in session and redirects with query string', function () {
    $version = GameVersion::factory()->create([
        'code' => '3.24.1',
        'is_default' => true,
    ]);

    $response = $this->post(route('game-version.select'), [
        'version' => $version->code,
        'redirect' => '/?foo=bar',
    ]);

    $response->assertRedirect(url()->query('/?foo=bar', ['version' => $version->code]));
    $this->assertSame($version->code, session('game_version_code'));
});

it('rejects unknown game versions', function () {
    $response = $this->post(route('game-version.select'), [
        'version' => '9.99.9',
        'redirect' => '/',
    ]);

    $response->assertSessionHasErrors('version');
});

it('prevents external redirects', function (string $redirect) {
    $version = GameVersion::factory()->create([
        'code' => '3.24.2',
    ]);

    $response = $this->post(route('game-version.select'), [
        'version' => $version->code,
        'redirect' => $redirect,
    ]);

    $response->assertRedirect(url()->query(url('/'), ['version' => $version->code]));
})->with([
    'other host' => 'https://example.com/phish',
    'other host before a backslash' => 'https://example.com\\@localhost/phish',
]);

it('stores hidden selected versions in session and redirects with query string', function () {
    $version = GameVersion::factory()->create([
        'code' => '4.7.0-LIVE.1',
        'is_hidden' => true,
    ]);

    $response = $this->post(route('game-version.select'), [
        'version' => $version->code,
        'redirect' => '/?foo=bar',
    ]);

    $response->assertRedirect(url()->query('/?foo=bar', ['version' => $version->code]));
    $this->assertSame($version->code, session('game_version_code'));
});
