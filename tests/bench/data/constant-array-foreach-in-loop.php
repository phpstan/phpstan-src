<?php declare(strict_types = 1);

/*
 * instructions: 198.9M
 * cycles: 261.2M
 * memory: 548.0KiB
 */

namespace BenchConstantArrayForeachInLoop;

/**
 * A foreach over a constant array is unrolled key by key. Inside another
 * loop's passes, the inner foreach was unrolled again in every pass, though
 * its body writes no offset with the loop's key or value.
 *
 * @param array<string, mixed> $input
 * @param list<string> $variants
 * @return list<array{p: string, q: string}>
 */
function collectEntries(array $input, array $variants): array
{
	$entries = [];
	foreach ($variants as $variant) {
		foreach ([':k0', ':k1', ':k2', ':k3', ':k4', ':k5', ':k6', ':k7', ':k8', ':k9', ':k10', ':k11', ':k12', ':k13', ':k14', ':k15'] as $g) {
			if (isset($input[$g])) {
				$entries[] = ['p' => $g, 'q' => $variant];
			}
		}
	}

	return $entries;
}
