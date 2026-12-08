<?php

declare(strict_types=1);

use CrossPeak\WpPest\Config\ConfigLoader;
use CrossPeak\WpPest\Config\ValidationException;

it('loads defaults for a site code target', function (): void {
    $config = (new ConfigLoader)->load($this->workspace);

    expect($config->target())->toBe('site')
        ->and($config->tests())->toBe(['code'])
        ->and($config->hasCodeTests())->toBeTrue()
        ->and($config->hasBrowserTests())->toBeFalse()
        ->and($config->activatePlugins())->toBeTrue()
        ->and($config->wordpressOptions())->toBe([])
        ->and($config->useDatabaseTransactions())->toBeTrue()
        ->and($config->sqliteJournalMode())->toBe('MEMORY')
        ->and($config->sqliteSynchronous())->toBe('OFF');
});

it('loads the tests configuration instead of a root configuration', function (): void {
    file_put_contents($this->workspace.'/wp-pest.php', "<?php\nthrow new RuntimeException('Root configuration must not be loaded.');\n");
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php\nreturn ['target' => 'plugin'];\n");

    expect((new ConfigLoader)->load($this->workspace)->target())->toBe('plugin');
});

it('loads WordPress fixture options', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'wordpress' => [
        'options' => [
            'blogdescription' => 'A test site',
            'users_can_register' => false,
        ],
    ],
];
PHP);

    expect((new ConfigLoader)->load($this->workspace)->wordpressOptions())->toBe([
        'blogdescription' => 'A test site',
        'users_can_register' => false,
    ]);
});

it('rejects a list of WordPress fixture options', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return ['wordpress' => ['options' => ['invalid']]];
PHP);

    (new ConfigLoader)->load($this->workspace);
})->throws(ValidationException::class, 'wordpress.options must be an associative array.');

it('loads plugin target with code and browser tests', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'plugin',
    'tests' => ['code', 'browser'],
    'plugin' => ['path' => 'my-plugin'],
    'matrix' => [
        'wordpress' => ['^6.9', '^7.0'],
        'profiles' => [
            'default' => ['tests' => ['code', 'browser']],
        ],
    ],
];
PHP);

    $config = (new ConfigLoader)->load($this->workspace);

    expect($config->target())->toBe('plugin')
        ->and($config->tests())->toBe(['code', 'browser'])
        ->and($config->pluginPath())->toBe('my-plugin')
        ->and($config->matrixCombinations())->toHaveCount(2)
        ->and($config->matrixCombinations()[0]->tests())->toBe(['code', 'browser']);
});

it('uses the top-level tests and wordpress settings for the default matrix', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'plugin',
    'tests' => ['browser'],
    'site' => ['url' => 'https://example.test'],
    'wordpress' => ['version' => '^6.9'],
    'plugin' => ['path' => '.'],
];
PHP);

    $combination = (new ConfigLoader)->load($this->workspace)->matrixCombinations()[0];

    expect($combination->tests())->toBe(['browser'])
        ->and($combination->wordpress())->toBe('^6.9');
});

it('requires a url for site browser tests', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'site',
    'tests' => ['browser'],
];
PHP);

    (new ConfigLoader)->load($this->workspace);
})->throws(ValidationException::class, 'site.url is required');

it('defaults the plugin path to the current directory', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'plugin',
    'tests' => ['code'],
];
PHP);

    $config = (new ConfigLoader)->load($this->workspace);

    expect($config->pluginPath())->toBe('.');
});

it('rejects invalid plugin dependency definitions', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'plugin',
    'tests' => ['code'],
    'plugin' => ['path' => '.'],
    'plugins' => [
        'dependencies' => [
            ['url' => 'not-a-url'],
        ],
    ],
];
PHP);

    (new ConfigLoader)->load($this->workspace);
})->throws(ValidationException::class, 'Each plugin dependency');

it('applies environment overrides', function (): void {
    putenv('WP_PEST_TARGET=plugin');
    putenv('WP_PEST_PLUGIN_PATH=plugin-from-env');

    try {
        $config = (new ConfigLoader)->load($this->workspace);

        expect($config->target())->toBe('plugin')
            ->and($config->pluginPath())->toBe('plugin-from-env');
    } finally {
        putenv('WP_PEST_TARGET');
        putenv('WP_PEST_PLUGIN_PATH');
    }
});

it('validates the pre-bootstrap WordPress context', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['wordpress' => ['context' => 'admin']];");
    expect((new ConfigLoader)->load($this->workspace)->wordpressContext())->toBe('admin');
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['wordpress' => ['context' => 'ajax']];");
    expect(fn () => (new ConfigLoader)->load($this->workspace))->toThrow(ValidationException::class, 'wordpress.context');
});

it('validates shared constants without allowing overrides of fixture infrastructure', function () {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['wordpress' => ['constants' => ['PLUGIN_TEST_KEY' => ['enabled' => true, 'empty' => null]]]];");
    expect((new ConfigLoader)->load($this->workspace)->wordpressConstants())->toBe(['PLUGIN_TEST_KEY' => ['enabled' => true, 'empty' => null]]);
    foreach ([['WP_HOME' => 'elsewhere'], ['bad-name' => true], ['X' => new stdClass]] as $constants) {
        file_put_contents($this->workspace.'/tests/wp-pest.php', '<?php return '.var_export(['wordpress' => ['constants' => $constants]], true).';');
        expect(fn () => (new ConfigLoader)->load($this->workspace))->toThrow(ValidationException::class, 'wordpress.constants');
    }
});

it('defaults to the sqlite database driver', function (): void {
    $config = (new ConfigLoader)->load($this->workspace);

    expect($config->databaseDriver())->toBe('sqlite')
        ->and($config->mysqlDatabase())->toBe([
            'host' => '127.0.0.1',
            'name' => 'wp_pest',
            'user' => 'root',
            'password' => '',
            'prefix' => 'wp_',
            'charset' => 'utf8mb4',
            'collate' => '',
        ]);
});

it('loads mysql database settings and lets the environment override them', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'database' => [
        'driver' => 'mysql',
        'mysql' => ['host' => 'db.local', 'name' => 'from_config', 'prefix' => 'cfg_'],
    ],
];
PHP);

    $config = (new ConfigLoader)->load($this->workspace);
    expect($config->databaseDriver())->toBe('mysql')
        ->and($config->mysqlDatabase())->toMatchArray(['host' => 'db.local', 'name' => 'from_config', 'user' => 'root', 'prefix' => 'cfg_']);

    $environment = [
        'WP_PEST_DB_DRIVER' => 'sqlite',
        'WP_PEST_DB_HOST' => 'mariadb:3306',
        'WP_PEST_DB_NAME' => 'wordpress',
        'WP_PEST_DB_USER' => 'wordpress',
        'WP_PEST_DB_PASSWORD' => 'secret',
        'WP_PEST_DB_PREFIX' => 'ci_',
    ];
    foreach ($environment as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        $config = (new ConfigLoader)->load($this->workspace);

        expect($config->databaseDriver())->toBe('sqlite')
            ->and($config->mysqlDatabase())->toMatchArray([
                'host' => 'mariadb:3306',
                'name' => 'wordpress',
                'user' => 'wordpress',
                'password' => 'secret',
                'prefix' => 'ci_',
            ]);
    } finally {
        foreach (array_keys($environment) as $name) {
            putenv($name);
        }
    }
});

it('validates the database driver and mysql settings', function (): void {
    foreach ([
        [['driver' => 'postgres'], 'database.driver'],
        [['mysql' => ['prefix' => 'wp-']], 'database.mysql.prefix'],
        [['mysql' => ['name' => '']], 'database.mysql.name'],
        [['mysql' => ['password' => 123]], 'database.mysql.password'],
    ] as [$database, $message]) {
        file_put_contents($this->workspace.'/tests/wp-pest.php', '<?php return '.var_export(['database' => $database], true).';');
        expect(fn () => (new ConfigLoader)->load($this->workspace))->toThrow(ValidationException::class, $message);
    }
});

it('defaults to pretty permalinks and accepts plain ones', function (): void {
    expect((new ConfigLoader)->load($this->workspace)->permalinkStructure())->toBe('/%postname%/');

    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['wordpress' => ['permalink_structure' => '']];");
    expect((new ConfigLoader)->load($this->workspace)->permalinkStructure())->toBe('');

    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['wordpress' => ['permalink_structure' => false]];");
    expect(fn () => (new ConfigLoader)->load($this->workspace))
        ->toThrow(ValidationException::class, 'wordpress.permalink_structure must be a string');
});
