#!/usr/bin/env bash

# A built-in function or class that every build of the configured PHP version has is the one
# that runs, so a userland fallback declared under the same name is dead code and PHPStan uses
# the built-in. A fallback for a symbol that a build can lack - one of an optional extension,
# or one compiled under a preprocessor condition - can be the one that runs, so it stays.
#
# -v makes the raw format print the error identifiers whether PHPStan runs under an AI agent or not.

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_php_8_5() {
	composer install
	OUTPUT=$(../../bin/phpstan analyse -v --no-progress --error-format raw 2>/dev/null | sed "s|$(pwd)/||" | sort || true)
	echo "$OUTPUT"
	assert_same "$(cat <<'EOF'
src/test.php:11:Dumped type: bool [identifier=phpstan.dumpType]
src/test.php:12:Call to an undefined method Uri\WhatWg\Url::copy(). [identifier=method.notFound]
src/test.php:17:Call to an undefined method ValueError::getValue(). [identifier=method.notFound]
src/test.php:3:Dumped type: bool [identifier=phpstan.dumpType]
src/test.php:4:Dumped type: bool [identifier=phpstan.dumpType]
src/test.php:5:Dumped type: mixed [identifier=phpstan.dumpType]
src/test.php:6:Dumped type: mixed [identifier=phpstan.dumpType]
src/test.php:8:Function array_first invoked with 3 parameters, 1 required. [identifier=arguments.count]
EOF
)" "$OUTPUT"
}

function test_php_8_4() {
	composer install
	OUTPUT=$(../../bin/phpstan analyse -v -c phpstan-php84.neon --no-progress --error-format raw 2>/dev/null | sed "s|$(pwd)/||" | sort || true)
	echo "$OUTPUT"
	# array_first() and Uri\WhatWg\Url are not built in before PHP 8.5, so the fallbacks are what runs
	assert_same "$(cat <<'EOF'
src/test.php:11:Call to an undefined method Uri\WhatWg\Url::equals(). [identifier=method.notFound]
src/test.php:11:Dumped type: *ERROR* [identifier=phpstan.dumpType]
src/test.php:17:Call to an undefined method ValueError::getValue(). [identifier=method.notFound]
src/test.php:3:Dumped type: bool [identifier=phpstan.dumpType]
src/test.php:4:Dumped type: bool [identifier=phpstan.dumpType]
src/test.php:5:Dumped type: mixed [identifier=phpstan.dumpType]
src/test.php:6:Dumped type: mixed [identifier=phpstan.dumpType]
EOF
)" "$OUTPUT"
}
