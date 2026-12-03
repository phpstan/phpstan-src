<?php declare(strict_types = 1);

namespace Bug15936Php7;

use function PHPStan\Testing\assertType;

/** @param array<mixed> $data */
function foo(array $data): void
{
	foreach ($data as $key => $value) {
		if ($key == 'billing' || $key == 'shipping') {
			assertType('(0|\'billing\'|\'shipping\')', $key);
		}

		switch ($key) {
			case 'billing':
			case 'shipping':
				assertType('(0|\'billing\'|\'shipping\')', $key);
				break;
		}
	}
}
