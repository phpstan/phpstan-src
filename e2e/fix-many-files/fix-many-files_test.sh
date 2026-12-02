#!/usr/bin/env bash
# @tags result-cache

function set_up() {
	e2e::set_up
}

function tear_down() {
	e2e::tear_down
}

# the files changed by the previous rounds do not fit on the command line of the next round
function test_fix_many_files() {
	composer install
	rm -rf src tmp && mkdir -p src
	printf '<?php\n\nfunction step1(): void {}\nfunction step2(): void {}\nfunction step3(): void {}\n' > src/functions.php
	for i in $(seq 1 2000); do
		printf '<?php\n\nstep1();\n' > "src/a-file-with-a-name-long-enough-to-fill-the-command-line-of-the-next-round-$i.php"
	done
	OUTPUT=$(../../bin/phpstan analyse --fix 2>&1) && CODE=0 || CODE=$?
	echo "$OUTPUT" | tail -20
	assert_same "0" "$CODE"
	assert_contains 'Round 2: fixed 2000 errors in 2000 files' "$OUTPUT"
	assert_contains '[OK] 4000 errors fixed in 2000 files' "$OUTPUT"
	assert_same "step3();" "$(tail -1 src/a-file-with-a-name-long-enough-to-fill-the-command-line-of-the-next-round-1.php)"
	# the list of the changed files is removed after the rounds
	assert_same "" "$(find tmp -name 'fixed-files-*')"
}
