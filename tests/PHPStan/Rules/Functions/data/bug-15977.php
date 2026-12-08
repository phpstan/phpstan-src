<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15977;

/** @template T */
interface Box
{
	/**
	 * @template A
	 * @template B
	 * @param A $a
	 * @param B $b
	 * @return Box<A|B>
	 */
	public function two(mixed $a, mixed $b): self;
}

/**
 * @param Box<int> $box
 * @return Box<array{k: string, x: int}|array{k: string, y: int}>
 */
function literalsSharedKey(Box $box, string $s, int $i): Box
{
	return $box->two(['k' => $s, 'x' => $i], ['k' => $s, 'y' => $i]);
}

/**
 * @param Box<int> $box
 * @param array{k: string, x: int} $p
 * @param array{k: string, y: int} $q
 * @return Box<array{k: string, x: int}|array{k: string, y: int}>
 */
function variablesSharedKey(Box $box, array $p, array $q): Box
{
	return $box->two($p, $q); // no error
}

/**
 * @param Box<int> $box
 * @return Box<int|string>
 */
function scalars(Box $box): Box
{
	return $box->two(1, 'a');
}

/**
 * @param Box<int> $box
 * @return Box<int|string>
 */
function bothInts(Box $box): Box
{
	return $box->two(1, 2);
}

/**
 * @param Box<int> $box
 * @return Box<int|string>
 */
function notAccepted(Box $box): Box
{
	return $box->two(1, 1.5);
}
