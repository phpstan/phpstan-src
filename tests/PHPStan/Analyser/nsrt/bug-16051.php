<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16051;

use function PHPStan\Testing\assertType;

/** @param list<string> $x */
function onlyLastBranchRemembered(array $x): string
{
	if (count($x) === 0) {
		$t = '';
	} elseif (count($x) === 1) {
		$t = $x[0];
	} elseif (count($x) <= 3) {
		$t = implode(', ', $x);
	} else {
		$t = count($x) . ' items';
	}

	if ($t !== '') {
		assertType('int<1, max>', count($x));
		if (count($x) === 1) {
			return 'one: ' . $t;
		}
	}

	return $t;
}

/** @param list<string> $x */
function assignedFromMatch(array $x): void
{
	$t = match (true) {
		count($x) === 0 => '',
		count($x) === 1 => $x[0],
		count($x) <= 3 => implode(', ', $x),
		default => count($x) . ' items',
	};

	if ($t !== '') {
		assertType('int<1, max>', count($x));
	}
}
