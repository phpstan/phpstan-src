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
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 1 file will be reanalysed.' "$OUTPUT"
	# Two define() calls with the same name keep their order, and the first one gives the
	# constant its type. Swapping them re-analyses src/ReadsDuplicate.php.
	patch -p0 < duplicate-swap.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 2 files will be reanalysed.' "$OUTPUT"
	assert_contains 'ReadsDuplicate.php:10:Method ResultCacheE2EReorderedSymbols\ReadsDuplicate::doRead() should return int but returns string.' "$OUTPUT"
	# Moving the methods of a class re-analyses only its own file.
	# src/UsesMembers.php keeps its error from the result cache.
	patch -p0 < member-reorder.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 1 file will be reanalysed.' "$OUTPUT"
	assert_contains 'UsesMembers.php:10:Method ResultCacheE2EReorderedSymbols\UsesMembers::doUse() should return string but returns int.' "$OUTPUT"
	assert_not_contains 'UsesMembers::doCast()' "$OUTPUT"
	# The order of the properties is the order of the keys of the object cast to an array,
	# so moving a property re-analyses src/UsesMembers.php as well.
	patch -p0 < property-reorder.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 2 files will be reanalysed.' "$OUTPUT"
	assert_contains 'UsesMembers::doCast() should return int but returns string.' "$OUTPUT"
}
