<?php declare(strict_types = 1);

namespace Bug15951;

use function PHPStan\Testing\assertType;

/**
 * @param array{1?: true, 2?: true, 3?: true, 4?: true, 5?: true, 6?: true, 7?: true, 8?: true, 9?: true, 10?: true, 11?: true, 12?: true, 13?: true, 14?: true, 15?: true, 16?: true} $flags
 */
function pick(array $flags): void
{
	$picked = array_keys($flags);

	if ($picked !== []) {
		echo 'picked';
	}

	assertType('array{}|(non-empty-list<1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16>&oversized-array)', $picked);

	if ($picked === []) {
		return;
	}

	assertType('(1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16)', $picked[0]);
	takesVersion($picked[0]);
}

/**
 * @param 1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16 $version
 */
function takesVersion(int $version): void
{
}
