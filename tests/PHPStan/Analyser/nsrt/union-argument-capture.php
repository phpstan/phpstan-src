<?php // lint >= 8.0

declare(strict_types = 1);

namespace UnionArgumentCaptureTypes;

use function PHPStan\Testing\assertType;

interface AorB {}

final class A implements AorB {}

final class B implements AorB {}

/** @template T of AorB */
final class Box
{

	/** @param T $value */
	public function __construct(private AorB $value)
	{
	}

	/** @return T */
	public function get(): AorB
	{
		return $this->value;
	}

}

/** @template-covariant T of AorB */
final class ReadBox
{

	/** @param T $value */
	public function __construct(private AorB $value)
	{
	}

	/** @return T */
	public function get(): AorB
	{
		return $this->value;
	}

}

/**
 * @template T of AorB
 * @param Box<T> $box
 * @return Box<T>
 */
function same(Box $box): Box
{
	return $box;
}

/**
 * @template T of AorB
 * @param Box<T> $box
 * @return T
 */
function value(Box $box): AorB
{
	return $box->get();
}

/**
 * @template T of AorB
 * @param Box<T> $box
 * @return array{Box<T>, ReadBox<T>, callable(T): void}
 */
function parts(Box $box): array
{
	return [$box, new ReadBox($box->get()), static function (AorB $value): void {}];
}

/**
 * @template T of AorB
 * @param ReadBox<T> $box
 * @return ReadBox<T>
 */
function sameRead(ReadBox $box): ReadBox
{
	return $box;
}

/**
 * @param Box<A>|Box<B> $boxes
 * @param ReadBox<A>|ReadBox<B> $readBoxes
 * @param Box<A> $boxA
 */
function doFoo(Box $boxes, ReadBox $readBoxes, Box $boxA): void
{
	assertType('UnionArgumentCaptureTypes\Box<covariant UnionArgumentCaptureTypes\A|UnionArgumentCaptureTypes\B>', same($boxes));
	assertType('UnionArgumentCaptureTypes\A|UnionArgumentCaptureTypes\B', same($boxes)->get());
	assertType('UnionArgumentCaptureTypes\A|UnionArgumentCaptureTypes\B', value($boxes));
	assertType('array{UnionArgumentCaptureTypes\Box<covariant UnionArgumentCaptureTypes\A|UnionArgumentCaptureTypes\B>, UnionArgumentCaptureTypes\ReadBox<UnionArgumentCaptureTypes\A|UnionArgumentCaptureTypes\B>, callable(never): void}', parts($boxes));
	assertType('UnionArgumentCaptureTypes\ReadBox<UnionArgumentCaptureTypes\A|UnionArgumentCaptureTypes\B>', sameRead($readBoxes));
	assertType('UnionArgumentCaptureTypes\Box<UnionArgumentCaptureTypes\A>', same($boxA));
}
