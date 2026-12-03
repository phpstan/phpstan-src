<?php declare(strict_types = 1);

namespace Bug15936Php7;

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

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

function bar(string $type): void
{
	$skip = false;
	switch ($type) {
		case 'incoming':
			$status = 1;
			$skip = true;
		case 'waiting':
			if (!$skip) {
				$status = 2;
				$skip = true;
			}
		case 'status':
			if (!$skip) {
				$status = 3;
			}
			assertVariableCertainty(TrinaryLogic::createYes(), $status);
			break;
	}
}
