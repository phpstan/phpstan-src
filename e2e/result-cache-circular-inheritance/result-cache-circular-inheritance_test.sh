#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

function test_result_cache_circular_inheritance() {
	# src/First.php, src/Second.php and src/Third.php extend each other in a cycle. src/TraitA.php
	# uses TraitB, which uses TraitC, without a cycle.
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_contains 'First.php:5:Class ResultCacheE2ECircularInheritance\First extends ResultCacheE2ECircularInheritance\Second, which extends ResultCacheE2ECircularInheritance\Third, which extends ResultCacheE2ECircularInheritance\First.' "$OUTPUT"
	assert_not_contains 'TraitA' "$OUTPUT"
	# The cycle is reported by a rule and is not a reflection error, so the result cache is saved.
	assert_contains 'Result cache is saved.' "$OUTPUT"
	# Breaking the cycle in src/Third.php has to re-analyse src/First.php, although a class on a
	# cycle has no parents and the file depends only on its direct parent otherwise.
	cp patched/Third.php src/Third.php
	# src/TraitC.php now uses TraitA, which closes a cycle. A trait declaration is not analysed on
	# its own, so src/TraitA.php depends on the traits it uses only through the rule.
	cp patched/TraitC.php src/TraitC.php
	OUTPUT=$(../../bin/phpstan analyse -vv --error-format raw 2>&1) && CODE=0 || CODE=$?
	assert_same "1" "$CODE"
	echo "$OUTPUT"
	assert_not_contains 'First.php' "$OUTPUT"
	assert_contains 'TraitA.php:5:Trait ResultCacheE2ECircularInheritance\TraitA uses ResultCacheE2ECircularInheritance\TraitB, which uses ResultCacheE2ECircularInheritance\TraitC, which uses ResultCacheE2ECircularInheritance\TraitA.' "$OUTPUT"
}
