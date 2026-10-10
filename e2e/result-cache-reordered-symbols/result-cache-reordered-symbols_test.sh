#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_result_cache_reordered_symbols() {
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Other.php:10:Method ResultCacheE2EReorderedSymbols\Other::doOther() should return int but returns string.' "$OUTPUT"
	# Swapping two define() calls and two classes changes no symbol, so only the file itself
	# is re-analysed, not src/UsesFirst.php, which uses one of the classes.
	patch -b src/symbols.php < reorder.patch
	INFO=$(../../bin/phpstan result-cache-info --json)
	echo "$INFO"
	assert_equals 'true' "$(echo "$INFO" | jq --raw-output '.resultCacheUsed')"
	assert_equals '1' "$(echo "$INFO" | jq --raw-output '.filesToAnalyseCount')"
}
