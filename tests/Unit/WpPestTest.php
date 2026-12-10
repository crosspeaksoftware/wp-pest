<?php

declare(strict_types=1);

use CrossPeak\WpPest\Config\ConfigLoader;
use CrossPeak\WpPest\Runtime\WpPest;

it('prefers the active sandbox url over the configured site url', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'site',
    'tests' => ['browser'],
    'site' => ['url' => 'http://localhost'],
];
PHP);

    putenv('WP_PEST_ACTIVE_URL=http://127.0.0.1:8765');

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

        expect($runtime->url())->toBe('http://127.0.0.1:8765');
    } finally {
        putenv('WP_PEST_ACTIVE_URL');
    }
});

it('resolves relative browser paths against the active WordPress url', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'site',
    'tests' => ['browser'],
    'site' => ['url' => 'https://wordpress.example.test/site/'],
];
PHP);

    $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

    expect($runtime->urlFor('/wp-admin/plugins.php'))->toBe('https://wordpress.example.test/site/wp-admin/plugins.php')
        ->and($runtime->urlFor('wp-login.php?reauth=1'))->toBe('https://wordpress.example.test/site/wp-login.php?reauth=1')
        ->and($runtime->urlFor('https://other.example.test/path'))->toBe('https://other.example.test/path')
        ->and($runtime->urlFor('/'))->toBe('https://wordpress.example.test/site/');
});

it('derives a plugin browser url from the active matrix without an environment override', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'plugin',
    'tests' => ['browser'],
    'matrix' => [
        'wordpress' => ['7.0'],
        'profiles' => ['default' => ['tests' => ['browser']]],
        'browser' => ['port' => 8765],
    ],
];
PHP);

    putenv('WP_PEST_MATRIX=default--wp-7.0');

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

        expect($runtime->url())->toBe('http://127.0.0.1:8765');
    } finally {
        putenv('WP_PEST_MATRIX');
    }
});

it('exposes configured plugin metadata separately from observed versions', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'plugin',
    'tests' => ['browser'],
    'plugins' => [
        'dependencies' => [[
            'slug' => 'sample-addon',
            'version' => '2.4.1',
            'url' => 'https://plugins.example.test/sample-addon-2.4.1.zip',
        ]],
    ],
    'matrix' => [
        'wordpress' => ['7.0'],
        'plugins' => ['sample-plugin' => ['1.2.3']],
        'profiles' => ['default' => ['tests' => ['browser']]],
    ],
];
PHP);

    putenv('WP_PEST_MATRIX=default--wp-7.0--sample-plugin-1.2.3');

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

        expect($runtime->expectsPlugin('sample-addon'))->toBeTrue()
            ->and($runtime->configuredPluginVersion('sample-plugin'))->toBe('1.2.3')
            ->and($runtime->configuredPluginVersion('sample-addon'))->toBe('2.4.1');
    } finally {
        putenv('WP_PEST_MATRIX');
    }
});

it('does not bootstrap wordpress for a browser-only command', function (): void {
    $arguments = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['pest', '--testsuite=Browser'];

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

        expect($runtime->shouldBootstrapWordPress())->toBeFalse();
    } finally {
        $_SERVER['argv'] = $arguments;
    }
});

it('bootstraps wordpress before discovering code tests', function (): void {
    $arguments = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['pest', '--testsuite', 'Code'];

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

        expect($runtime->shouldBootstrapWordPress())->toBeTrue();
    } finally {
        $_SERVER['argv'] = $arguments;
    }
});

it('rolls back sqlite changes between code tests', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE example (value TEXT)');
    $previous = $GLOBALS['@pdo'] ?? null;
    $GLOBALS['@pdo'] = $pdo;

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);
        $runtime->beginDatabaseTransaction();
        $pdo->exec("INSERT INTO example (value) VALUES ('temporary')");
        $runtime->rollbackDatabaseTransaction();

        expect($pdo->query('SELECT COUNT(*) FROM example')->fetchColumn())->toBe(0);
    } finally {
        if ($previous === null) {
            unset($GLOBALS['@pdo']);
        } else {
            $GLOBALS['@pdo'] = $previous;
        }
    }
});

it('chooses code or browser authentication from where the calling test lives', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['target' => 'site', 'tests' => ['code', 'browser'], 'site' => ['url' => 'https://example.test']];");
    $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

    // Each probe calls the helper from a file in a conventional test directory.
    $probe = function (string $directory) use ($runtime): Closure {
        mkdir($this->workspace.'/tests/'.$directory, 0775, true);
        $file = $this->workspace.'/tests/'.$directory.'/AuthProbe.php';
        file_put_contents($file, '<?php return static fn ($runtime) => $runtime->actingAs("admin");');
        $callback = require $file;

        return static fn () => $callback($runtime);
    };

    expect($probe('Code'))->toThrow(RuntimeException::class, 'WordPress must be bootstrapped before authenticating users in a code test.')
        ->and($probe('Browser'))->toThrow(LogicException::class, 'requires a wp-pest plugin browser sandbox');
});

it('does not roll back an existing PDO transaction when starting isolation', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE example (value TEXT)');
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO example VALUES ('owned by caller')");
    $previous = $GLOBALS['@pdo'] ?? null;
    $GLOBALS['@pdo'] = $pdo;

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);
        expect($runtime->beginDatabaseTransaction(...))->toThrow(RuntimeException::class, 'already active')
            ->and($pdo->inTransaction())->toBeTrue()
            ->and($pdo->query('SELECT COUNT(*) FROM example')->fetchColumn())->toBe(1);
    } finally {
        $pdo->rollBack();
        if ($previous === null) {
            unset($GLOBALS['@pdo']);
        } else {
            $GLOBALS['@pdo'] = $previous;
        }
    }
});

it('explains where it looked when WordPress cannot be booted for code tests', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['target' => 'site', 'tests' => ['code'], 'site' => ['path' => 'missing-wordpress']];");
    $arguments = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['pest', '--testsuite=Code'];

    try {
        $runtime = new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace);

        expect(fn () => $runtime->boot())->toThrow(
            RuntimeException::class,
            $this->workspace.'/missing-wordpress/wp-load.php does not exist',
        );
    } finally {
        $_SERVER['argv'] = $arguments;
    }
});

it('does not load WordPress when booting a browser-only run', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['target' => 'site', 'tests' => ['code', 'browser'], 'site' => ['url' => 'https://example.test', 'path' => 'missing-wordpress']];");
    $arguments = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['pest', 'tests/Browser'];

    try {
        (new WpPest((new ConfigLoader)->load($this->workspace), $this->workspace))->boot();
    } finally {
        $_SERVER['argv'] = $arguments;
    }

    expect(function_exists('wp_set_current_user'))->toBeFalse();
});
