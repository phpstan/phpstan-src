<?php declare(strict_types = 1);

// Ends the main process the way a timeout of an editor or a hook does, while
// its worker is starting. A worker runs the bootstrap files before it connects,
// so the main process is always gone before it can accept the connection.

$mainPid = (int) getenv('MAIN_PID');
if ($mainPid === 0 || !in_array('worker', $_SERVER['argv'], true)) {
	return;
}

file_put_contents(__DIR__ . '/worker.pid', (string) getmypid());
posix_kill($mainPid, SIGKILL);
