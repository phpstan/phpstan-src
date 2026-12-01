<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

class TooWideReturnTypeFixPhp74Test extends TooWideReturnTypeFixTestCase
{

	protected static function getPhpVersionSuffix(): string
	{
		return 'php74';
	}

}
