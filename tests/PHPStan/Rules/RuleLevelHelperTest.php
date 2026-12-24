<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use ArrayIterator;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StrictMixedType;
use PHPStan\Type\Type;
use Traversable;

class RuleLevelHelperTest extends PHPStanTestCase
{

	public function testMixedInSubtractedTypeOfAcceptedObjectIsChecked(): void
	{
		$helper = new RuleLevelHelper(self::createReflectionProvider(), true, false, true, true, false, false, true);
		// ObjectType does not look at the subtracted type, a type from an extension can
		$acceptingType = new class (Traversable::class) extends ObjectType {

			public ?Type $acceptedType = null;

			public function accepts(Type $type, bool $strictTypes): AcceptsResult
			{
				$this->acceptedType = $type;

				return parent::accepts($type, $strictTypes);
			}

		};
		$acceptedType = new ObjectType(Traversable::class, new GenericObjectType(ArrayIterator::class, [new IntegerType(), new MixedType(true)]));

		$this->assertTrue($helper->accepts($acceptingType, $acceptedType, true)->result);
		$this->assertInstanceOf(ObjectType::class, $acceptingType->acceptedType);
		$subtractedType = $acceptingType->acceptedType->getSubtractedType();
		$this->assertInstanceOf(GenericObjectType::class, $subtractedType);
		$this->assertInstanceOf(StrictMixedType::class, $subtractedType->getTypes()[1]);
	}

}
