<?php declare(strict_types = 1);

namespace PHPStan\Type\Traverser;

use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IterableType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use Traversable;

class StrictMixedTraverserTest extends PHPStanTestCase
{

	/** @return iterable<array{Type}> */
	public static function dataNotCachedAsOriginalType(): iterable
	{
		yield [new GenericObjectType(Traversable::class, [new IntegerType(), new IntegerType()])];
		yield [new IterableType(new IntegerType(), new IntegerType())];
	}

	#[DataProvider('dataNotCachedAsOriginalType')]
	public function testNotCachedAsOriginalType(Type $type): void
	{
		$strictType = TypeTraverser::map($type, new StrictMixedTraverser(true, true));

		$this->assertNotSame($type->describe(VerbosityLevel::cache()), $strictType->describe(VerbosityLevel::cache()));
	}

}
