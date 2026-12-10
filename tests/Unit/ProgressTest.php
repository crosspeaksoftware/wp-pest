<?php

declare(strict_types=1);

use CrossPeak\WpPest\Support\Progress;

afterEach(fn () => Progress::writeTo(null));

it('labels steps and reports how long they took', function (): void {
    $stream = fopen('php://memory', 'w+');
    Progress::writeTo($stream);

    $started = Progress::step('Downloading WordPress');
    Progress::done('WordPress downloaded', $started - 2);

    rewind($stream);
    expect(stream_get_contents($stream))->toMatch('/^wp-pest: Downloading WordPress\.\.\.\nwp-pest: WordPress downloaded \(2\.\d+s\)\n$/');
});

it('stays quiet when silenced', function (): void {
    Progress::writeTo(null);

    expect(fn () => Progress::done('nothing', Progress::step('nothing')))->not->toThrow(Throwable::class);
});
