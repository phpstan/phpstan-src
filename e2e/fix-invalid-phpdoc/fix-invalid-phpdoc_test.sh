#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

# the fix writes a PHPDoc that ends too early, the next round reports the parse error instead of crashing
function test_fix_invalid_phpdoc() {
	composer install
	rm -rf src tmp && cp -r original src
	OUTPUT=$(../../bin/phpstan analyse --fix 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_not_contains 'Internal error' "$OUTPUT"
	assert_contains 'Round 1: fixed 1 error in 1 file' "$OUTPUT"
	assert_contains '1 error fixed, but analysing the fixed code failed' "$OUTPUT"
	assert_contains 'Syntax error, unexpected T_STRING on line 6' "$OUTPUT"
	assert_contains ' * @return int */ still in the PHPDoc' "$(cat src/Foo.php)"
}
