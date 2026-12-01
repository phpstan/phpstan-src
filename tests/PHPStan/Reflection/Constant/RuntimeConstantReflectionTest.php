<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Constant;

use PhpParser\Node\Name;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPUnit\Framework\Attributes\DataProvider;
use const PHP_VERSION_ID;

class RuntimeConstantReflectionTest extends PHPStanTestCase
{

	public static function dataDeprecatedConstants(): iterable
	{
		yield [
			new Name('\FILTER_SANITIZE_STRING'),
			PHP_VERSION_ID >= 80100 ? TrinaryLogic::createYes() : TrinaryLogic::createNo(),
			null,
		];

		yield 'version followed by a description' => [
			new Name('\SORT_LOCALE_STRING'),
			PHP_VERSION_ID >= 80600 ? TrinaryLogic::createYes() : TrinaryLogic::createNo(),
			'use one of the Collator::*sort*() methods instead',
		];

		yield 'patch version followed by a description' => [
			new Name('\DeprecatedConst\VERSION_WITH_PATCH_AND_DESCRIPTION'),
			PHP_VERSION_ID >= 80601 ? TrinaryLogic::createYes() : TrinaryLogic::createNo(),
			'use MY_CONST instead',
		];

		yield 'past version followed by a description' => [
			new Name('\DeprecatedConst\PAST_VERSION_WITH_DESCRIPTION'),
			PHP_VERSION_ID >= 70401 ? TrinaryLogic::createYes() : TrinaryLogic::createNo(),
			'use MY_CONST instead',
		];

		yield 'patch version without a description' => [
			new Name('\DeprecatedConst\VERSION_WITH_PATCH'),
			PHP_VERSION_ID >= 80601 ? TrinaryLogic::createYes() : TrinaryLogic::createNo(),
			null,
		];

		yield 'version must be separated from the description' => [
			new Name('\DeprecatedConst\DESCRIPTION_STARTING_WITH_VERSION'),
			TrinaryLogic::createYes(),
			'8.6release is no longer supported',
		];

		yield [
			new Name('\CURLOPT_FTP_SSL'),
			TrinaryLogic::createYes(),
			'use <b>CURLOPT_USE_SSL</b> instead.',
		];

		yield [
			new Name('\DeprecatedConst\FINE'),
			TrinaryLogic::createNo(),
			null,
		];
		yield [
			new Name('\DeprecatedConst\MY_CONST'),
			TrinaryLogic::createYes(),
			null,
		];
		yield [
			new Name('\DeprecatedConst\MY_CONST2'),
			TrinaryLogic::createYes(),
			"don't use it!",
		];
	}

	#[DataProvider('dataDeprecatedConstants')]
	public function testDeprecatedConstants(Name $constName, TrinaryLogic $isDeprecated, ?string $deprecationMessage): void
	{
		require_once __DIR__ . '/data/deprecated-constant.php';

		$reflectionProvider = self::createReflectionProvider();

		$this->assertTrue($reflectionProvider->hasConstant($constName, null));
		$this->assertSame($isDeprecated->describe(), $reflectionProvider->getConstant($constName, null)->isDeprecated()->describe());
		$this->assertSame($deprecationMessage, $reflectionProvider->getConstant($constName, null)->getDeprecatedDescription());
	}

}
