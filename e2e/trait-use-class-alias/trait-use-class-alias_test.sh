#!/usr/bin/env bash

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_trait_use_class_alias() {
	# src/UsesAlias.php uses src/AliasedTrait.php through the alias that bootstrap.php declares.
	# The body of the aliased trait is analysed for a class that uses it directly, and for a
	# class that uses it through another trait.
	OUTPUT=$(../../bin/phpstan analyse --no-progress --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_contains 'AliasedTrait.php (in context of class TraitUseClassAlias\Direct):10:Method TraitUseClassAlias\Direct::foo() should return int but returns string.' "$OUTPUT"
	assert_contains 'AliasedTrait.php (in context of class TraitUseClassAlias\ThroughTrait):10:Method TraitUseClassAlias\ThroughTrait::foo() should return int but returns string.' "$OUTPUT"
}
