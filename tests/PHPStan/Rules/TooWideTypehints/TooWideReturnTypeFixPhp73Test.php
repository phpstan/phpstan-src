<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

class TooWideReturnTypeFixPhp73Test extends TooWideReturnTypeFixTestCase
{

	protected static function getPhpVersionSuffix(): string
	{
		return 'php73';
	}

}
