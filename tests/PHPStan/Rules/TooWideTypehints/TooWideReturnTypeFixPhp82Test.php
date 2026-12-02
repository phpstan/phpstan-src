<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

class TooWideReturnTypeFixPhp82Test extends TooWideReturnTypeFixTestCase
{

	protected static function getPhpVersionSuffix(): string
	{
		return 'php82';
	}

}
