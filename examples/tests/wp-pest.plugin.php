<?php

declare(strict_types=1);

// Everything else is optional; see the Configuration section of the wp-pest README
// for WordPress options and constants, MySQL, version matrices, and sandboxes.
return [
    'target' => 'plugin',
    'tests' => ['code', 'browser'],

    'plugins' => [
        // WordPress.org slugs, local paths, or ZIP URLs, activated before this plugin.
        'dependencies' => [],
    ],
];
