<?php
declare(strict_types = 1);

/**
 * Unit tests run without CiviCRM: they cover the classes under src/ (and the
 * provider class) that do not touch the database, with fakes for those that
 * do. CiviCRM's own classes they refer to are stubbed in civicrm-stubs.php
 * only as far as the tests need.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/civicrm-stubs.php';
