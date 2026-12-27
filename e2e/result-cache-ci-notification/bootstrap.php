<?php declare(strict_types = 1);

// Makes the analysis slow enough to cross
// AnalyseCommand::RESULT_CACHE_CI_NOTIFICATION_ELAPSED_LIMIT so that the e2e
// test can exercise the elapsed-time condition of the result cache CI
// notification. Only sleeps when the test asks for it, so that the same
// project can also be analysed fast.

use PHPStan\Process\ForkedChildCrashReporter;

// Workers run the bootstrap files too, but the main process sleeping is enough.
// A forked worker has the main process's argv; a spawned one runs the worker
// command.
$isWorker = ForkedChildCrashReporter::isActive()
	|| in_array('worker', $_SERVER['argv'], true);

if (!$isWorker && getenv('PHPSTAN_E2E_SLOW_ANALYSIS') === '1') {
	sleep(61);
}
