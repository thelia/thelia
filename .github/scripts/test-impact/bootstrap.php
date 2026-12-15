<?php

declare(strict_types=1);

/*
 * PHPUnit bootstrap of the test impact map: starts the coverage, then loads the
 * bootstrap the suite normally uses (with-extension.php names it in
 * THELIA_TEST_IMPACT_BOOTSTRAP). Whatever that bootstrap executes is boot code,
 * recorded under "bootstrap" and not attributed to any test.
 *
 * Without THELIA_TEST_IMPACT=1 or without pcov, it only loads the original bootstrap.
 */

use Thelia\TestImpact\Recorder;

require_once __DIR__.'/Extension.php';

Recorder::start($_SERVER);

$original = (string) ($_SERVER['THELIA_TEST_IMPACT_BOOTSTRAP'] ?? '');
if ('' !== $original) {
    require $original;
}

if (Recorder::enabled()) {
    $recorder = Recorder::instance();
    $recorder->toBootstrap($recorder->collect());
    $recorder->clear();
    $recorder->resume();
}
