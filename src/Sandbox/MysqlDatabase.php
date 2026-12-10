<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Sandbox;

/**
 * Checks and resets a MySQL/MariaDB database for WordPress fixtures and sandboxes.
 */
final class MysqlDatabase
{
    /**
     * Write a dependency-free helper that checks or resets the MySQL database.
     *
     * `php database.php check` creates the database when it is missing and exits
     * 0 when WordPress is installed in it, 3 when it is not, and 1 on connection
     * errors. `php database.php reset` drops every table using the table prefix.
     *
     * @param  array{host: string, name: string, user: string, password: string, prefix: string, charset: string, collate: string}  $settings
     */
    public static function writeScript(string $script, array $settings): string
    {
        $contents = <<<'PHP'
<?php

$database = WP_PEST_DATABASE_SETTINGS;
$action = $argv[1] ?? 'check';

if (! extension_loaded('mysqli')) {
    fwrite(STDERR, "wp-pest: the mysqli extension is required for the mysql database driver.\n");
    exit(1);
}

// Accept the same DB_HOST forms as WordPress: host, host:port, host:/socket.
$host = $database['host'];
$port = null;
$socket = null;
if (preg_match('/^(.*?):(\/.+)$/', $host, $matches) === 1) {
    [$host, $socket] = [$matches[1] !== '' ? $matches[1] : 'localhost', $matches[2]];
} elseif (preg_match('/^(.*):(\d+)$/', $host, $matches) === 1) {
    [$host, $port] = [$matches[1], (int) $matches[2]];
}

mysqli_report(MYSQLI_REPORT_OFF);
$connection = mysqli_init();
if (! @$connection->real_connect($host, $database['user'], $database['password'], null, $port, $socket)) {
    fwrite(STDERR, "wp-pest: could not connect to MySQL at {$database['host']} as {$database['user']}: ".mysqli_connect_error()."\n");
    exit(1);
}

if (! @$connection->select_db($database['name'])) {
    $name = '`'.str_replace('`', '``', $database['name']).'`';
    $connection->query("CREATE DATABASE IF NOT EXISTS {$name} CHARACTER SET ".$connection->real_escape_string($database['charset']));
    if (! @$connection->select_db($database['name'])) {
        fwrite(STDERR, "wp-pest: database {$database['name']} does not exist and could not be created: {$connection->error}\n");
        exit(1);
    }
}

$tables = [];
$result = $connection->query('SHOW TABLES');
while ($result && ($row = $result->fetch_row())) {
    if (str_starts_with($row[0], $database['prefix'])) {
        $tables[] = $row[0];
    }
}

if ($action === 'reset') {
    $connection->query('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        if (! $connection->query('DROP TABLE `'.str_replace('`', '``', $table).'`')) {
            fwrite(STDERR, "wp-pest: could not drop {$table}: {$connection->error}\n");
            exit(1);
        }
    }

    exit(0);
}

exit(in_array($database['prefix'].'options', $tables, true) ? 0 : 3);
PHP;

        $contents = str_replace('WP_PEST_DATABASE_SETTINGS', var_export($settings, true), $contents);
        file_put_contents($script, $contents.PHP_EOL);
        chmod($script, 0600);

        return $script;
    }
}
