#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_result_cache_stub_edit() {
	# A project stub file is a dependency of the files using the symbols it declares, so editing
	# a PHPDoc in it re-analyses just those files. The expected lines come from a cold run.
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'UseFoo::run() should return string but returns int.' "$OUTPUT"
	patch -p0 < phpdoc-change.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	# Foo.php, Child.php, UseFoo.php and UseChild.php, but not Bar.php and UseBar.php
	assert_contains 'Result cache restored. 4 files will be reanalysed.' "$OUTPUT"
	assert_contains 'UseChild::run() should return int but returns string.' "$OUTPUT"
	assert_not_contains 'UseFoo::run()' "$OUTPUT"
	# A comment outside the PHPDocs changes nothing the analysed files see.
	patch -p0 < comment-change.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 0 files will be reanalysed.' "$OUTPUT"
	# The stub files are validated again, as in a full analysis.
	patch -p0 < invalid-phpdoc.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 4 files will be reanalysed.' "$OUTPUT"
	assert_contains 'Foo::get() has invalid return type ResultCacheE2EStubEdit\NotAClass.' "$OUTPUT"
	assert_contains 'UseFoo::run() should return string but returns ResultCacheE2EStubEdit\NotAClass.' "$OUTPUT"
	patch -p0 -R < invalid-phpdoc.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 4 files will be reanalysed.' "$OUTPUT"
	assert_not_contains 'has invalid return type' "$OUTPUT"
	assert_contains 'UseChild::run() should return int but returns string.' "$OUTPUT"
	# A class the stub file did not declare before: the files using it depend only on the file
	# declaring it, so the whole result cache is invalidated.
	patch -p0 < new-symbol.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'declares different symbols' "$OUTPUT"
	assert_contains 'UseBar::run() should return string but returns int.' "$OUTPUT"
}
