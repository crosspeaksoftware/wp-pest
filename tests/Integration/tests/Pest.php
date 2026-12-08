<?php

use CrossPeak\WpPest\WordPressTestCase;

pest()->extend(WordPressTestCase::class)->in('Code');

wp_pest()->boot();

add_filter('wp_pest_baseline', static fn () => 'baseline');
