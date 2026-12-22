<?php
if (!\PHPStan\Process\ForkedChildCrashReporter::isActive() && !in_array("worker", $_SERVER["argv"], true)) { return; }
echo "Could not connect to database.\n"; exit(3);
