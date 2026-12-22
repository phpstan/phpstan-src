#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

# Restoring the result cache must not run the StubFilesExtensions - they can rely on
# bootstrapFiles, which run only after the restore.

function test_missing_function_from_signature_map_after_package_update() {
	composer install
	OUTPUT=$(../../bin/phpstan analyse --error-format=raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Function split not found.' "$OUTPUT"

	jq '.version="1.0.1"' library/composer.json > library/composer.json.new
	mv library/composer.json.new library/composer.json
	composer update bug16069/library --no-cache
	OUTPUT=$(../../bin/phpstan analyse -vvv --error-format=raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Composer packages changed (bug16069/library)' "$OUTPUT"
	assert_contains 'Result cache restored' "$OUTPUT"
	assert_contains 'Function split not found.' "$OUTPUT"
}
