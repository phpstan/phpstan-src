<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;

class ValueOfTypeTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{Type, string}>
	 */
	public static function dataResolve(): iterable
	{
		yield 'BackedEnum interface' => [
			new ObjectType('BackedEnum'),
			'int|string',
		];

		// UnitEnum is a supertype of BackedEnum, not a subtype of it.
		yield 'UnitEnum interface' => [
			new ObjectType('UnitEnum'),
			'*NEVER*',
		];

		yield 'template bounded by BackedEnum' => [
			self::createTemplateType(new ObjectType('BackedEnum')),
			'int|string',
		];

		// The maybe supertype result must not be treated as a definite one.
		yield 'template bounded by UnitEnum' => [
			self::createTemplateType(new ObjectType('UnitEnum')),
			'*NEVER*',
		];
	}

	#[DataProvider('dataResolve')]
	public function testResolve(Type $type, string $description): void
	{
		self::assertSame(
			$description,
			(new ValueOfType($type))->resolve()->describe(VerbosityLevel::precise()),
		);
	}

	private static function createTemplateType(Type $bound): Type
	{
		return TemplateTypeFactory::create(
			TemplateTypeScope::createWithFunction('doFoo'),
			'T',
			$bound,
			TemplateTypeVariance::createInvariant(),
		);
	}

}
