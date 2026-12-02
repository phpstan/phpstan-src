<?php declare(strict_types = 1);

namespace PHPStan\Rules;

class MissingReturnTypeFixPhp81Test extends MissingReturnTypeFixTestCase
{

	protected static function getPhpVersionSuffix(): string
	{
		return 'php81';
	}

}
