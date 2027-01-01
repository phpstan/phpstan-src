#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_result_cache_require_alias() {
	# The require and the method call must refer to the same file through different paths.
	mkdir src/sub
	printf "<?php require '%s';\n" "$PWD/src/sub/../Shared.php" > src/Loader.php
	../../bin/phpstan analyse
	sed -i 's/function value()/function value(int $required)/' src/Shared.php
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_contains 'Result cache restored. 3 files will be reanalysed.' "$OUTPUT"
	assert_contains 'Caller.php:7:Static method ResultCacheE2ERequireAlias\Shared::value() invoked with 0 parameters, 1 required.' "$OUTPUT"
}
