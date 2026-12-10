<?php

use CrossPeak\WpPest\WordPressTestCase;

// Loads WordPress for Code tests and configures Pest Browser for Browser tests.
wp_pest()->boot();

pest()->extend(WordPressTestCase::class)->in('Code');
