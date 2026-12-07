#!/usr/bin/env bash
# @tags result-cache

# Foo declares make() in a @method tag returning Bar and $baz in a @property tag of type Baz.
# A file naming only Foo does not depend on Bar or Baz: it is the call of make() and the read of
# $baz that do, so only those are re-analysed when Bar or Baz changes - recorded where they are,
# not for every file depending on Foo.

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function assert_files_to_analyse() {
	INFO=$(../../bin/phpstan result-cache-info --json)
	echo "$INFO"
	assert_equals 'true' "$(echo "$INFO" | jq --raw-output '.resultCacheUsed')"
	assert_equals "$1" "$(echo "$INFO" | jq --raw-output '.filesToAnalyseCount')"
}

function assert_same_as_cold_run() {
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	rm -rf tmp/resultCache.php
	COLD_OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) && COLD_CODE=0 || COLD_CODE=$?
	echo "$COLD_OUTPUT"
	assert_same "$COLD_CODE" "$CODE"
	assert_same "$COLD_OUTPUT" "$OUTPUT"
}

function extend_base() {
	printf '<?php declare(strict_types = 1);\n\nnamespace ResultCacheE2EMemberTags;\n\nclass %s extends Base\n{\n\n}\n' "$1" > "src/$1.php"
}

function test_method_tag_return_type_changes() {
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) || true
	echo "$OUTPUT"
	assert_contains 'MethodCaller.php:7:Function ResultCacheE2EMemberTags\callMake() should return ResultCacheE2EMemberTags\Base but returns ResultCacheE2EMemberTags\Bar.' "$OUTPUT"
	extend_base Bar
	# Bar.php, Foo.php declaring the tag, MethodCaller.php calling make() - not User.php or PropertyReader.php
	assert_files_to_analyse 3
	assert_same_as_cold_run
	assert_not_contains 'MethodCaller.php' "$OUTPUT"
}

function test_property_tag_type_changes() {
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) || true
	echo "$OUTPUT"
	assert_contains 'PropertyReader.php:7:Function ResultCacheE2EMemberTags\readBaz() should return ResultCacheE2EMemberTags\Base but returns ResultCacheE2EMemberTags\Baz.' "$OUTPUT"
	extend_base Baz
	# Baz.php, Foo.php declaring the tag, PropertyReader.php reading $baz - not User.php or MethodCaller.php
	assert_files_to_analyse 3
	assert_same_as_cold_run
	assert_not_contains 'PropertyReader.php' "$OUTPUT"
}
