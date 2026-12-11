#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_result_cache_extension_path_package_analysed() {
	composer install
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_contains 'the rule says one thing' "$OUTPUT"
	# The rule comes from a package Composer symlinked from a path repository inside the analysed
	# paths, like a module of a monorepo. Without a repository of its own, the package's reference
	# is computed from its composer.json, so an edit there that has nothing to do with the analysis
	# moves it. The rule's file is analysed and compared by hash as an extension file, so the new
	# reference alone does not re-analyse everything.
	patch -p0 < composerJson.patch
	composer update test/dev --no-cache
	INFO=$(../../bin/phpstan result-cache-info --json)
	echo "$INFO"
	assert_equals 'true' "$(echo "$INFO" | jq --raw-output '.resultCacheUsed')"
	assert_equals '0' "$(echo "$INFO" | jq --raw-output '.filesToAnalyseCount')"
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_contains 'Composer packages changed (test/dev); re-analysing the files depending on them.' "$OUTPUT"
	assert_contains 'the rule says one thing' "$OUTPUT"
	# Editing the rule still does.
	patch -p0 < rule.patch
	INFO=$(../../bin/phpstan result-cache-info --json)
	echo "$INFO"
	assert_equals 'false' "$(echo "$INFO" | jq --raw-output '.resultCacheUsed')"
	assert_contains 'Result cache not used because extension file' "$(echo "$INFO" | jq --raw-output '.notUsedReason')"
	OUTPUT=$(../../bin/phpstan analyse --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_contains 'the rule says another thing' "$OUTPUT"
	assert_not_contains 'the rule says one thing' "$OUTPUT"
}
