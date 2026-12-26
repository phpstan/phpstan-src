<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15985;

use function PHPStan\Testing\assertType;

interface Suit extends \BackedEnum
{
}

enum Hearts: string implements Suit
{
	case Hearts = 'H';
	case Diamonds = 'D';
}

enum Direction: int implements Suit
{
	case North = 1;
}

enum EmptyBacked: int
{
}

/**
 * @param value-of<Suit> $value
 */
function takeSuitValue($value): void
{
	assertType('int|string', $value);
}

/**
 * @param value-of<\BackedEnum> $value
 */
function takeBackedEnumValue($value): void
{
	assertType('int|string', $value);
}

/**
 * @param value-of<Hearts> $value
 */
function takeHeartsValue($value): void
{
	assertType("'D'|'H'", $value);
}

/**
 * @param value-of<EmptyBacked> $value
 */
function takeEmptyBackedValue($value): void
{
	assertType('*NEVER*', $value);
}


interface OtherSuit extends \BackedEnum
{
}

/**
 * @param value-of<Suit|OtherSuit> $value
 */
function takeSuitUnionValue($value): void
{
	assertType('int|string', $value);
}

/**
 * @param value-of<Hearts|OtherSuit> $value
 */
function takeMixedUnionValue($value): void
{
	assertType('int|string', $value);
}

/**
 * @param value-of<Suit&\Countable> $value
 */
function takeSuitIntersectionValue($value): void
{
	assertType('int|string', $value);
}

function (): void {
	takeSuitValue('H');
	takeSuitValue(1);
	takeBackedEnumValue('H');
	takeHeartsValue('D');
};
