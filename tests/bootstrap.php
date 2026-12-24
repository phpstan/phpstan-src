<?php declare(strict_types = 1);

use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Turbo\TurboExtensionEnabler;

error_reporting(E_ALL);

require_once __DIR__ . '/../vendor/autoload.php';
if (defined('PHPUNIT_COMPOSER_INSTALL') && realpath(PHPUNIT_COMPOSER_INSTALL) === realpath(__DIR__ . '/vendor/autoload.php')) {
	// The root Composer loader is prepended above; keep the test runner's
	// dependencies first, including in PHPUnit's isolated child processes.
	$loader = require PHPUNIT_COMPOSER_INSTALL;
	$loader->unregister();
	$loader->register(true);
}
TurboExtensionEnabler::activateIfCompatible();
require_once __DIR__ . '/PHPStan/Rules/AlwaysFailRule.php';
require_once __DIR__ . '/PHPStan/Rules/DummyRule.php';
require_once __DIR__ . '/phpstan-bootstrap.php';

putenv('PHPSTAN_ALLOW_XDEBUG=1');

eval('trait TraitInEval {

	/**
	 * @param int $i
	 */
	public function doFoo($i)
	{
	}

}');

// PHPUnit 9 does not load PHPStanPHPUnitExtension, so data providers need the
// base container's global state to be initialized before the suite is built.
PHPStanTestCase::restoreBaseContainer();
