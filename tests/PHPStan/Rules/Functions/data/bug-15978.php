<?php // lint >= 8.0

declare(strict_types=1);

namespace Bug15978Rule;

use function PHPStan\dumpType;

/** @template TSub */
abstract class Calc {}

/**
 * @template TSub
 * @extends Calc<TSub>
 */
final class NNCalc extends Calc {}

/** @template-covariant T */
interface Box {}

/** @param Box<NNCalc<*>> $b */
function wantsStar(Box $b): void {}

/** @param Box<Calc<*>> $b */
function wantsParentStar(Box $b): void {}

/** @param Box<NNCalc<int>> $b */
function wantsInt(Box $b): void {}

/**
 * @template T
 * @param T $v
 * @return Box<T>
 */
function box(mixed $v): Box { throw new \Exception(); }

/** @param Calc<int> $nonNull */
function narrow(Calc $nonNull, object $obj): void
{
	if ($nonNull instanceof NNCalc) {
		dumpType($nonNull);
		wantsInt(box($nonNull));
	}
	if ($obj instanceof NNCalc) {
		dumpType($obj);
		wantsStar(box($obj));
		wantsParentStar(box($obj));
	}
}
