#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

# MissingReturnTypeFixRule prints the return type of a trait method as a PHPDoc type and parses it back,
# -INF is printed as `-INF`, which does not parse back
function test_fix_missing_return_type_negative_infinity() {
	rm -rf tmp
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_not_contains 'Internal error' "$OUTPUT"
	assert_contains 'Method App\JobData::getStats() has no return type specified.' "$OUTPUT"
}
