<?php

declare(strict_types=1);
use CrossPeak\WpPest\Support\Progress;
use Tests\TestCase;

// Unit tests drive setup steps with fakes; keep their progress lines out of the output.
Progress::writeTo(null);

pest()->extend(TestCase::class)->in('Unit');
