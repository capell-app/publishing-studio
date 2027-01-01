<?php

declare(strict_types=1);

use Capell\PublishingStudio\Http\Controllers\ExitWorkspacePreviewController;
use Illuminate\Http\Request;

it('keeps the exit redirect on the current site for backslash and control-character targets', function (string $redirect): void {
    $request = Request::create('https://site.test/capell/preview/exit', parameters: ['redirect' => $redirect]);

    $response = (new ExitWorkspacePreviewController)($request);

    expect($response->getTargetUrl())->toBe(url('/'));
})->with([
    'slash then backslash' => ['/\\evil.example'],
    'leading backslash' => ['\\evil.example'],
    'tab after slash' => ["/\t/evil.example"],
    'protocol relative' => ['//evil.example'],
    'other host' => ['https://evil.example/x'],
    'same host, then another host as the path' => ['https://site.test//evil.example/x'],
    'same host, then three slashes' => ['https://site.test///evil.example'],
]);

it('still honours a same-site path', function (): void {
    $request = Request::create('https://site.test/capell/preview/exit', parameters: ['redirect' => '/about?x=1']);

    expect((new ExitWorkspacePreviewController)($request)->getTargetUrl())->toBe(url('/about?x=1'));
});

it('reduces an accepted same-host URL to its path so it cannot switch port or scheme', function (string $redirect): void {
    $request = Request::create('https://site.test/capell/preview/exit', parameters: ['redirect' => $redirect]);

    expect((new ExitWorkspacePreviewController)($request)->getTargetUrl())->toBe(url('/about?x=1'));
})->with([
    'other port' => ['https://site.test:8081/about?x=1'],
    'scheme downgrade' => ['http://site.test/about?x=1'],
]);

it('leads only to addresses of the site itself', function (string $redirect): void {
    $request = Request::create('https://site.test/capell/preview/exit', parameters: ['redirect' => $redirect]);

    $target = (new ExitWorkspacePreviewController)($request)->getTargetUrl();

    expect(parse_url($target, PHP_URL_HOST))->toBe(parse_url(url('/'), PHP_URL_HOST));
})->with([
    ['https://site.test//other.test/x'],
    ['https://site.test///other.test/x'],
    ['https://site.test/\\other.test/x'],
    ['https://site.test/\\/other.test/x'],
    ['https://site.test'],
]);
