#!/usr/bin/env bash
# @tags result-cache

# A type alias imported above a function or a method is only in its PHPDoc, so nothing else ties
# the files below to Aliases.php. Changing the alias there has to re-analyse:
# - body.php, whose function uses the alias in its body,
# - useFunction.php, which calls a function returning the alias,
# - useMethod.php, which calls a method returning the alias.
# Without the dependencies, their stale results come from the cache.

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_result_cache_function_import_type() {
	../../bin/phpstan analyse
	patch -b -p0 < alias.patch
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>/dev/null | sed "s|$(pwd)/||" | sort || true)
	echo "$OUTPUT"
	assert_contains 'src/body.php:11:Function ResultCacheE2EFunctionImportType\idInBody() should return int but returns string.' "$OUTPUT"
	assert_contains 'src/useFunction.php:7:Function ResultCacheE2EFunctionImportType\useFunction() should return int but returns string.' "$OUTPUT"
	assert_contains 'src/useMethod.php:7:Function ResultCacheE2EFunctionImportType\useMethod() should return int but returns string.' "$OUTPUT"

	../../bin/phpstan clear-result-cache
	UNCACHED=$(../../bin/phpstan analyse --error-format raw 2>/dev/null | sed "s|$(pwd)/||" | sort || true)
	assert_same "$UNCACHED" "$OUTPUT"
}
