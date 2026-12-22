<?php
if (!\PHPStan\Process\ForkedChildCrashReporter::isActive() && !in_array("worker", $_SERVER["argv"], true)) { return; }
posix_kill(posix_getpid(), SIGKILL);
