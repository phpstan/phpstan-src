<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\IntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Test\TemplateTypeApplication\Coll;
use PHPStan\Type\Test\TemplateTypeApplication\Vec;
use PHPStan\Type\TypeCombinator;

class TemplateTypeApplicationTest extends PHPStanTestCase
{

	/**
	 * @return array{TemplateType, TemplateTypeApplication} K of Coll, and K<int>
	 */
	private static function createApplication(): array
	{
		$constructor = TemplateTypeFactory::create(
			TemplateTypeScope::createWithFunction('f'),
			'K',
			new ObjectType(Coll::class),
			TemplateTypeVariance::createInvariant(),
		);

		return [
			$constructor,
			new TemplateTypeApplication(
				$constructor,
				new GenericStaticType(self::createReflectionProvider()->getClass(Coll::class), [new IntegerType()], null, []),
				true,
			),
		];
	}

	public function testIsSubTypeOf(): void
	{
		[$constructor, $application] = self::createApplication();

		// a K<int> is a K, which a Coll<int> is only maybe
		$this->assertTrue(TypeCombinator::union($constructor, new NullType())->isSuperTypeOf($application)->yes());

		// a K<int> is a Coll<int>, which is a Vec<int> only maybe
		$this->assertTrue((new GenericObjectType(Vec::class, [new IntegerType()]))->isSuperTypeOf($application)->maybe());
	}

	public function testIsAcceptedBy(): void
	{
		[$constructor, $application] = self::createApplication();

		// a K<int> is a K
		$this->assertTrue(TypeCombinator::union($constructor, new NullType())->accepts($application, true)->yes());

		// a K<int> is a Coll<int>, which is a Vec<int> only maybe
		$this->assertTrue((new GenericObjectType(Vec::class, [new IntegerType()]))->accepts($application, true)->maybe());
	}

}
