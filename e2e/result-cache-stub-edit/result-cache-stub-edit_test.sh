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
	# Any other edit re-analyses the same files: the exported nodes of the stub file cannot tell,
	# they leave out the PHPDocs of private members.
	patch -p0 < comment-change.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 4 files will be reanalysed.' "$OUTPUT"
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
	# The uses that could miss the dependency on the stub file: a built-in class, a built-in
	# function, a class named only in a PHPDoc, and a class and a method named by a constant string.
	assert_contains 'UseBuiltInClass::run() should return string but returns int.' "$OUTPUT"
	assert_contains 'UseBuiltInFunction::run() should return string but returns int<0, 10>|false.' "$OUTPUT"
	assert_contains 'UsePhpDocOnly::run() should return bool but returns int.' "$OUTPUT"
	assert_contains 'UseDynamicName::run() should return bool but returns int.' "$OUTPUT"
	patch -p0 < other-phpdoc-change.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	# Baz.php and the four files using what Other.stub declares
	assert_contains 'Result cache restored. 5 files will be reanalysed.' "$OUTPUT"
	assert_contains 'UseBuiltInClass::run() should return string but returns false.' "$OUTPUT"
	assert_contains 'UseBuiltInFunction::run() should return string but returns int<0, max>|false.' "$OUTPUT"
	assert_contains 'UsePhpDocOnly::run() should return bool but returns string.' "$OUTPUT"
	assert_contains 'UseDynamicName::run() should return bool but returns string.' "$OUTPUT"
	# The PHPDoc of a private method is not among the exported nodes of the stub file, and it still
	# changes what the file declaring the class reports.
	assert_not_contains 'Baz::run()' "$OUTPUT"
	patch -p0 < private-phpdoc-change.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'Result cache restored. 5 files will be reanalysed.' "$OUTPUT"
	assert_contains 'Baz::run() should return int but returns string.' "$OUTPUT"
	# The uses that reach a stub file indirectly: through an interface, a trait and a mixin. Also a
	# class constant, and a class and a method named in another letter case.
	assert_contains 'UseStubbedInterface::run() should return bool but returns int.' "$OUTPUT"
	assert_contains 'UseStubbedTrait::run() should return bool but returns int.' "$OUTPUT"
	assert_contains 'UseStubbedMixin::run() should return bool but returns int.' "$OUTPUT"
	assert_contains 'UseStubbedOtherCase::run() should return bool but returns int.' "$OUTPUT"
	assert_not_contains 'StubbedConstant::VALUE' "$OUTPUT"
	patch -p0 < indirect-phpdoc-change.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	# The 13 files that declare, extend or use what Indirect.stub declares
	assert_contains 'Result cache restored. 13 files will be reanalysed.' "$OUTPUT"
	assert_contains 'UseStubbedInterface::run() should return bool but returns string.' "$OUTPUT"
	assert_contains 'UseStubbedTrait::run() should return bool but returns string.' "$OUTPUT"
	assert_contains 'UseStubbedMixin::run() should return bool but returns string.' "$OUTPUT"
	assert_contains 'UseStubbedOtherCase::run() should return bool but returns string.' "$OUTPUT"
	assert_contains 'StubbedConstant::VALUE with type string is incompatible with value 1.' "$OUTPUT"
	# A class the stub file did not declare before: the files using it depend only on the file
	# declaring it, so the whole result cache is invalidated.
	patch -p0 < new-symbol.patch
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT"
	assert_same "1" "$CODE"
	assert_contains 'declares different symbols' "$OUTPUT"
	assert_contains 'UseBar::run() should return string but returns int.' "$OUTPUT"
}
