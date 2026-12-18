<?php

use CrossPeak\WpPest\WordPressTestCase;

pest()->extend(WordPressTestCase::class)->in('Code');

wp_pest()->boot();

if (function_exists('add_filter')) {
    add_filter('wp_pest_baseline', static fn () => 'baseline');
}
