<?php

declare(strict_types=1);

use CrossPeak\WpPest\Browser\WpPage;

it('resolves relative navigations and keeps fluent browser chains wrapped', function (): void {
    $browserPage = new RecordingBrowserPage;
    $page = new WpPage($browserPage, static fn (string $path): string => 'http://wordpress.test/'.ltrim($path, '/'));

    $result = $page->click('#open')->navigate('/wp-admin/plugins.php');

    expect($result)->toBe($page)
        ->and($browserPage->calls)->toBe([
            ['click', '#open'],
            ['navigate', 'http://wordpress.test/wp-admin/plugins.php', []],
        ]);
});

it('accepts dialogs on the current page and on later navigations', function (): void {
    $playwright = new RecordingPlaywrightPage;
    $page = new WpPage(new PlaywrightBackedBrowserPage($playwright), static fn (string $path): string => $path);

    expect($page->acceptDialogs())->toBe($page)
        ->and($playwright->initScripts)->toHaveCount(1)
        ->and($playwright->initScripts[0])->toContain('window.confirm = () => true')
        ->and($playwright->evaluated)->toBe($playwright->initScripts);
});

it('waits for the browser to leave a site-relative path', function (): void {
    $playwright = new RecordingPlaywrightPage;
    $page = new WpPage(new PlaywrightBackedBrowserPage($playwright), static fn (string $path): string => 'http://wordpress.test/blog/'.ltrim($path, '/'));

    expect($page->waitForNavigationAwayFrom('/wp-login.php'))->toBe($page)
        ->and($playwright->waits[0][1])->toBe('/blog/wp-login.php')
        ->and($playwright->waits[0][0])->toContain('document.readyState === "complete"');
});

it('refuses to accept dialogs without a Playwright page', function (): void {
    $page = new WpPage(new RecordingBrowserPage, static fn (string $path): string => $path);

    expect(fn () => $page->acceptDialogs())->toThrow(LogicException::class, 'underlying Playwright page');
});

final class PlaywrightBackedBrowserPage
{
    public function __construct(private readonly RecordingPlaywrightPage $page) {}

    public function page(): RecordingPlaywrightPage
    {
        return $this->page;
    }
}

final class RecordingPlaywrightPage
{
    /** @var list<string> */
    public array $initScripts = [];

    /** @var list<string> */
    public array $evaluated = [];

    /** @var list<array{string, mixed}> */
    public array $waits = [];

    public function waitForFunction(string $expression, mixed $argument = null): self
    {
        $this->waits[] = [$expression, $argument];

        return $this;
    }

    public function context(): self
    {
        return $this;
    }

    public function addInitScript(string $script): self
    {
        $this->initScripts[] = $script;

        return $this;
    }

    public function evaluate(string $script): mixed
    {
        $this->evaluated[] = $script;

        return null;
    }
}

final class RecordingBrowserPage
{
    /** @var list<array<int, mixed>> */
    public array $calls = [];

    public function click(string $selector): self
    {
        $this->calls[] = ['click', $selector];

        return $this;
    }

    /** @param array<string, mixed> $options */
    public function navigate(string $url, array $options = []): self
    {
        $this->calls[] = ['navigate', $url, $options];

        return $this;
    }
}
