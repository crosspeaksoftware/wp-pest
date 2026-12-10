<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Config;

use CrossPeak\WpPest\Matrix\MatrixExpander;

final class ConfigLoader
{
    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'target' => 'site',
            'tests' => ['code'],
            'site' => [
                'url' => null,
                'path' => null,
            ],
            'wordpress' => [
                'version' => '^7.0',
                'options' => [],
                'context' => 'front',
                'constants' => [],
                // Browser URLs and get_permalink() match a typical production site.
                'permalink_structure' => '/%postname%/',
            ],
            'plugin' => [
                'path' => null,
            ],
            'plugins' => [
                'dependencies' => [],
                'activate' => true,
            ],
            'database' => [
                'driver' => 'sqlite',
                'transactions' => true,
                'sqlite' => [
                    'journal_mode' => 'MEMORY',
                    'synchronous' => 'OFF',
                ],
                'mysql' => [
                    'host' => '127.0.0.1',
                    'name' => 'wp_pest',
                    'user' => 'root',
                    'password' => '',
                    'prefix' => 'wp_',
                    'charset' => 'utf8mb4',
                    'collate' => '',
                ],
            ],
            'sandbox' => [
                'path' => '.wp-pest/sandboxes',
                'driver' => 'auto',
                'auto_database_explicit' => false,
                'auto_php_explicit' => false,
            ],
            'matrix' => [
                'wordpress' => ['^7.0'],
                'plugins' => [],
                'profiles' => [
                    'default' => [
                        'tests' => ['code'],
                    ],
                ],
                'exclude' => [],
                'browser' => [
                    'database' => 'mariadb:11',
                    'env' => [],
                    'port' => 0,
                ],
                'max_combinations' => 100,
            ],
        ];
    }

    public function load(string $workingDirectory): Config
    {
        $path = rtrim($workingDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'wp-pest.php';
        $userConfig = [];

        if (is_file($path)) {
            $loaded = require $path;

            if (! is_array($loaded)) {
                throw new ValidationException(['tests/wp-pest.php must return an array.']);
            }

            $userConfig = $loaded;
        }

        $config = $this->merge(self::defaults(), $userConfig);
        $userMatrix = $userConfig['matrix'] ?? null;
        if (is_array($userMatrix)) {
            $config['sandbox']['auto_php_explicit'] = array_key_exists('php', $userMatrix);
            $config['sandbox']['auto_database_explicit'] = array_key_exists('browser', $userMatrix)
                && is_array($userMatrix['browser'])
                && array_key_exists('database', $userMatrix['browser']);
            foreach ($userMatrix['profiles'] ?? [] as $profile) {
                if (is_array($profile) && array_key_exists('database', $profile)) {
                    $config['sandbox']['auto_database_explicit'] = true;
                }
            }
        }
        if (! is_array($userMatrix) || ! array_key_exists('profiles', $userMatrix)) {
            $config['matrix']['profiles']['default']['tests'] = $config['tests'];
        }
        if ((! is_array($userMatrix) || ! array_key_exists('wordpress', $userMatrix)) && isset($userConfig['wordpress']['version'])) {
            $config['matrix']['wordpress'] = [$config['wordpress']['version']];
        }
        $config = $this->applyEnvironment($config);

        $this->validate($config);

        return new Config($config);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if ($key === 'profiles' && is_array($value)) {
                $base[$key] = $value;

                continue;
            }

            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && ! array_is_list($value)) {
                $base[$key] = $this->merge($base[$key], $value);

                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function applyEnvironment(array $config): array
    {
        $this->setFromEnv($config, 'target', 'WP_PEST_TARGET');
        $this->setFromEnv($config, 'site.url', 'WP_PEST_URL');
        $this->setFromEnv($config, 'plugin.path', 'WP_PEST_PLUGIN_PATH');
        $this->setFromEnv($config, 'wordpress.version', 'WP_PEST_WORDPRESS_VERSION');
        $this->setFromEnv($config, 'database.driver', 'WP_PEST_DB_DRIVER');
        $this->setFromEnv($config, 'database.mysql.host', 'WP_PEST_DB_HOST');
        $this->setFromEnv($config, 'database.mysql.name', 'WP_PEST_DB_NAME');
        $this->setFromEnv($config, 'database.mysql.user', 'WP_PEST_DB_USER');
        $this->setFromEnv($config, 'database.mysql.password', 'WP_PEST_DB_PASSWORD');
        $this->setFromEnv($config, 'database.mysql.prefix', 'WP_PEST_DB_PREFIX');

        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function setFromEnv(array &$config, string $key, string $env): void
    {
        $value = getenv($env);

        if (! is_string($value) || $value === '') {
            return;
        }

        $cursor = &$config;
        $segments = explode('.', $key);
        $last = array_pop($segments);

        foreach ($segments as $segment) {
            if (! isset($cursor[$segment]) || ! is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }

            $cursor = &$cursor[$segment];
        }

        $cursor[$last] = $value;
    }

    private function validConstantValue(mixed $value): bool
    {
        try {
            json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! $this->validConstantValue($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_scalar($value);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function validate(array $config): void
    {
        $errors = [];
        $target = $config['target'] ?? null;
        $tests = $config['tests'] ?? null;

        if (! in_array($target, ['site', 'plugin'], true)) {
            $errors[] = 'target must be either "site" or "plugin".';
        }

        if (! is_array($tests) || $tests === []) {
            $errors[] = 'tests must contain "code", "browser", or both.';
        } else {
            foreach ($tests as $test) {
                if (! in_array($test, ['code', 'browser'], true)) {
                    $errors[] = 'tests may only contain "code" and "browser".';
                }
            }
        }

        if ($target === 'site' && in_array('browser', (array) $tests, true) && empty($config['site']['url'])) {
            $errors[] = 'site.url is required when target is "site" and browser tests are enabled.';
        }

        $pluginPath = $config['plugin']['path'] ?? null;
        if ($pluginPath !== null && ! is_string($pluginPath)) {
            $errors[] = 'plugin.path must be a string when provided.';
        }

        $dependencies = $config['plugins']['dependencies'] ?? null;
        if (! is_array($dependencies)) {
            $errors[] = 'plugins.dependencies must be an array.';
        } else {
            foreach ($dependencies as $dependency) {
                if (is_string($dependency) && $dependency !== '') {
                    continue;
                }

                if (is_array($dependency) && $this->validPluginDependency($dependency)) {
                    continue;
                }

                $errors[] = 'Each plugin dependency must be a slug, path, URL, or an array containing slug, path, or url.';
            }
        }

        if (! is_bool($config['plugins']['activate'] ?? null)) {
            $errors[] = 'plugins.activate must be a boolean.';
        }

        $constants = $config['wordpress']['constants'] ?? null;
        if (! is_array($constants) || ($constants !== [] && array_is_list($constants))) {
            $errors[] = 'wordpress.constants must be an associative array.';
        } else {
            $reserved = ['ABSPATH', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET', 'DB_COLLATE', 'DB_DIR', 'DB_FILE', 'WP_HOME', 'WP_SITEURL', 'WP_ADMIN', 'WP_INSTALLING', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WP_DEFAULT_THEME', 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SQLITE_JOURNAL_MODE'];
            foreach ($constants as $name => $value) {
                if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || in_array($name, $reserved, true)) {
                    $errors[] = 'wordpress.constants contains an invalid or framework-managed constant name: '.(string) $name;
                }
                if (! $this->validConstantValue($value)) {
                    $errors[] = 'wordpress.constants values must contain only finite scalars, null, or arrays.';
                }
            }
        }

        if (! is_string($config['wordpress']['permalink_structure'] ?? null)) {
            $errors[] = 'wordpress.permalink_structure must be a string; use "" for plain permalinks.';
        }

        if (! in_array($config['wordpress']['context'] ?? null, ['front', 'admin'], true)) {
            $errors[] = 'wordpress.context must be "front" or "admin".';
        }

        $options = $config['wordpress']['options'] ?? null;
        if (! is_array($options) || ($options !== [] && array_is_list($options))) {
            $errors[] = 'wordpress.options must be an associative array.';
        } else {
            foreach (array_keys($options) as $option) {
                if (! is_string($option) || $option === '') {
                    $errors[] = 'wordpress.options keys must be non-empty strings.';

                    break;
                }
            }
        }

        if (! is_bool($config['database']['transactions'] ?? null)) {
            $errors[] = 'database.transactions must be a boolean.';
        }

        $driver = $config['database']['driver'] ?? null;
        if (! is_string($driver) || ! in_array(strtolower($driver), ['sqlite', 'mysql'], true)) {
            $errors[] = 'database.driver must be sqlite or mysql.';
        }

        $mysql = $config['database']['mysql'] ?? null;
        if (! is_array($mysql)) {
            $errors[] = 'database.mysql must be an array.';
        } else {
            foreach (['host', 'name', 'user', 'password', 'prefix', 'charset', 'collate'] as $key) {
                if (! is_string($mysql[$key] ?? null)) {
                    $errors[] = "database.mysql.{$key} must be a string.";
                }
            }
            foreach (['host', 'name', 'user', 'charset'] as $key) {
                if (($mysql[$key] ?? null) === '') {
                    $errors[] = "database.mysql.{$key} must not be empty.";
                }
            }
            if (is_string($mysql['prefix'] ?? null) && preg_match('/^[A-Za-z0-9_]+$/', $mysql['prefix']) !== 1) {
                $errors[] = 'database.mysql.prefix may only contain letters, numbers, and underscores.';
            }
        }

        $journalMode = $config['database']['sqlite']['journal_mode'] ?? null;
        if (! is_string($journalMode) || ! in_array(strtoupper($journalMode), ['DELETE', 'TRUNCATE', 'PERSIST', 'MEMORY', 'WAL', 'OFF'], true)) {
            $errors[] = 'database.sqlite.journal_mode must be a valid SQLite journal mode.';
        }

        $synchronous = $config['database']['sqlite']['synchronous'] ?? null;
        if (! is_string($synchronous) || ! in_array(strtoupper($synchronous), ['OFF', 'NORMAL', 'FULL', 'EXTRA'], true)) {
            $errors[] = 'database.sqlite.synchronous must be OFF, NORMAL, FULL, or EXTRA.';
        }

        if (! is_array($config['matrix'] ?? null)) {
            $errors[] = 'matrix must be an array.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        (new MatrixExpander)->expand(new Config($config));
    }

    /** @param array<mixed> $dependency */
    private function validPluginDependency(array $dependency): bool
    {
        if (isset($dependency['version']) && (! is_string($dependency['version']) || $dependency['version'] === '')) {
            return false;
        }

        foreach (['slug', 'path', 'url'] as $key) {
            if (isset($dependency[$key]) && is_string($dependency[$key]) && $dependency[$key] !== '') {
                return $key !== 'url' || filter_var($dependency[$key], FILTER_VALIDATE_URL) !== false;
            }
        }

        return false;
    }
}
