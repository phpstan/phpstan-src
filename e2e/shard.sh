#!/usr/bin/env bash
# Prints the result cache test files of one shard: e2e/shard.sh <shard> <total>
#
# bashunit's own --shard deals the files out in turns, however long they take.
# This puts each file, the slowest first, on the shard with the least to do so far.
# A test file taking 15 seconds or more in CI says so in a `# @duration <seconds>`
# comment, the others count as 3 seconds. A stale duration only makes the shards
# uneven, every file still runs in exactly one of them.
set -euo pipefail
export LC_ALL=C

cd "$(dirname "${BASH_SOURCE[0]}")/.."

grep -rlE --include='*_test.sh' '^# @tags? (.* )?result-cache( |$)' e2e | while read -r file; do
	duration=$(sed -n 's/^# @duration //p' "$file")
	echo "${duration:-3} $file"
done | sort -k1,1nr -k2 | awk -v shard="$1" -v total="$2" '{
	least = 1
	for (i = 2; i <= total; i++) {
		if (load[i] < load[least]) {
			least = i
		}
	}
	load[least] += $1
	if (least == shard) {
		print $2
	}
}'
