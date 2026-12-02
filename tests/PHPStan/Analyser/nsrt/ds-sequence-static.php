<?php

namespace DsSequenceStatic;

use Ds\Deque;
use Ds\Sequence;
use Ds\Vector;

use function PHPStan\Testing\assertType;

/**
 * @param Sequence<int> $seq
 * @param Vector<int> $vec
 * @param Deque<int> $deque
 */
function concrete(Sequence $seq, Vector $vec, Deque $deque): void
{
	assertType('Ds\Sequence<decimal-int-string>', $seq->map(static fn (int $i): string => (string) $i));
	assertType('Ds\Sequence<int>', $seq->filter());
	assertType('Ds\Sequence<\'a\'|int>', $seq->merge(['a']));
	assertType('Ds\Sequence<int>', $seq->reversed());
	assertType('Ds\Sequence<int>', $seq->slice(1));
	assertType('Ds\Sequence<int>', $seq->sorted());

	assertType('Ds\Vector<decimal-int-string>', $vec->map(static fn (int $i): string => (string) $i));
	assertType('Ds\Vector<int>', $vec->slice(1));
	assertType('Ds\Deque<decimal-int-string>', $deque->map(static fn (int $i): string => (string) $i));
	assertType('Ds\Deque<int>', $deque->filter());
}

/**
 * @template TSeq of Sequence<int>
 * @param TSeq $seq
 * @return TSeq<string>
 */
function stringify(Sequence $seq): Sequence
{
	assertType('TSeq of Ds\Sequence<int> (function DsSequenceStatic\stringify(), argument)', $seq->filter());
	assertType('TSeq<\'a\'|int>', $seq->merge(['a']));

	return $seq->map(static fn (int $i): string => (string) $i);
}

/**
 * @param Vector<int> $vec
 * @param Deque<int> $deque
 * @param Sequence<int> $seq
 */
function callers(Vector $vec, Deque $deque, Sequence $seq): void
{
	assertType('Ds\Vector<string>', stringify($vec));
	assertType('Ds\Deque<string>', stringify($deque));
	assertType('Ds\Sequence<string>', stringify($seq));
}
