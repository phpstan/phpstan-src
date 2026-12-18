<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;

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

		yield 'backed enum cases' => [
			new ObjectType('ObjectTypeEnums\BackedSuit'),
			"'D'|'H'",
		];

		yield 'pure enum cases' => [
			new ObjectType('ObjectTypeEnums\FooEnum'),
			'*NEVER*',
		];

		yield 'union of two interfaces extending BackedEnum' => [
			TypeCombinator::union(
				new ObjectType('ObjectTypeEnums\BackedEnumInterface'),
				new ObjectType('ObjectTypeEnums\SecondBackedEnumInterface'),
			),
			'int|string',
		];

		yield 'union of a backed enum and an interface extending BackedEnum' => [
			TypeCombinator::union(
				new ObjectType('ObjectTypeEnums\BackedSuit'),
				new ObjectType('ObjectTypeEnums\SecondBackedEnumInterface'),
			),
			'int|string',
		];

		yield 'intersection of an interface extending BackedEnum and Countable' => [
			TypeCombinator::intersect(
				new ObjectType('ObjectTypeEnums\BackedEnumInterface'),
				new ObjectType('Countable'),
			),
			'int|string',
		];
	}

	#[RequiresPhp('>= 8.1.0')]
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
