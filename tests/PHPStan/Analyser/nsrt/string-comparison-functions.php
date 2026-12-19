<?php declare(strict_types = 1);

namespace StringComparisonFunctions;

use function PHPStan\Testing\assertType;
use function strcasecmp;
use function strcmp;
use function strcoll;
use function strnatcasecmp;
use function strnatcmp;
use function strncasecmp;
use function strncmp;

class Foo
{

	/**
	 * Only the sign is guaranteed, e.g. strcasecmp('a', 'c') is -2
	 */
	public function onlySign(string $a, string $b): void
	{
		assertType('int', strcmp($a, $b));
		assertType('int', strcasecmp($a, $b));
		assertType('int', strncmp($a, $b, 2));
		assertType('int', strncasecmp($a, $b, 2));
		assertType('int', strcoll($a, $b));
	}

	public function normalized(string $a, string $b): void
	{
		assertType('int<-1, 1>', strnatcmp($a, $b));
		assertType('int<-1, 1>', strnatcasecmp($a, $b));
		assertType('int<-1, 1>', $a <=> $b);
	}

}
