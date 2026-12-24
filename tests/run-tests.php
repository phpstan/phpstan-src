<?php declare(strict_types = 1);

// PHPUnit 14 requires PHP 8.5.12. Older runtimes use the root dependency.
$parallel = PHP_VERSION_ID >= 80512;
$runner = __DIR__ . ($parallel ? '/vendor/bin/phpunit' : '/../vendor/bin/phpunit');
if (!isset($_SERVER['argv']) || !is_array($_SERVER['argv'])) {
	fwrite(STDERR, "PHP command-line arguments are unavailable.\n");
	exit(1);
}
$arguments = array_slice($_SERVER['argv'], 1);
if ($parallel) {
	array_unshift($arguments, '--parallel', 'auto');
}

$_SERVER['argv'] = [$runner, ...$arguments];
$_SERVER['argc'] = count($_SERVER['argv']);
exit(require $runner);
