<?php

namespace AnnotationsProperties;

use AllowDynamicProperties;
use OtherNamespace\Test as OtherTest;
use OtherNamespace\Ipsum;

/**
 * @property OtherTest $otherTest
 * @property-read Ipsum $otherTestReadOnly
 * @property self|Bar $fooOrBar
 * @property Ipsum $conflictingProperty
 * @property Foo $overridenProperty
 */
#[AllowDynamicProperties]
class Foo implements FooInterface
{

	/** @var Foo */
	public $overridenPropertyWithAnnotation;

}

/**
 * @property Bar $overridenPropertyWithAnnotation
 * @property Foo $conflictingAnnotationProperty
 */
class Bar extends Foo
{

	/** @var Bar */
	public $overridenProperty;

	/** @var Bar */
	public $conflictingAnnotationProperty;

}

/**
 * @property   Lorem  $bazProperty
 * @property Dolor $conflictingProperty
 * @property-write ?Lorem $writeOnlyProperty
 */
class Baz extends Bar
{

	use FooTrait;

}

/**
 * @property int | float $numericBazBazProperty
 */
class BazBaz extends Baz
{

}

/**
 * @property-read int $asymmetricPropertyRw
 * @property-write int|string $asymmetricPropertyRw
 *
 * @property int $asymmetricPropertyXw
 * @property-write int|string $asymmetricPropertyXw
 *
 * @property-read int $asymmetricPropertyRx
 * @property int|string $asymmetricPropertyRx
 */
#[AllowDynamicProperties]
class Asymmetric
{

}

/**
 * @property FooInterface $interfaceProperty
 */
interface FooInterface
{

}

/**
 * @property BazBaz $traitProperty
 */
trait FooTrait
{

}

/**
 * @property-write positive-int $number
 * @property-read positive-int $readNumber
 * @property-write string $magicNumber
 */
#[AllowDynamicProperties]
class NativeAsymmetric
{

	public int $number;

	public int $readNumber;

}
