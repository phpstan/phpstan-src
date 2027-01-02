<?php // lint >= 8.1

namespace EnumCaseArrayShapeKey;

enum Suit
{

	case Hearts;

	public const KEY = 'key';

	public const ALIAS = self::Hearts;

}

enum BackedSuit: string
{

	case Hearts = 'hearts';

}

/** @param array{Suit::Hearts: int} $a */
function pureCase(array $a): void
{
}

/** @param array{BackedSuit::Hearts: int} $a */
function backedCase(array $a): void
{
}

/** @param array{Suit::ALIAS: int} $a */
function constantWithCase(array $a): void
{
}

/** @param array{Suit::KEY: int} $a */
function constant(array $a): void
{
}
