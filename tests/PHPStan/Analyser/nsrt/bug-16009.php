<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug16009Nsrt;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

enum StringEnum: string
{
	case A = 'Foo';
	case B = 'Bar';
}

enum IntEnum: int
{
	case C = 1337;
}

enum PureEnum
{
	case X;
	case Y;
}

interface Constants
{
	/** @var non-empty-string */
	public const PREFIX = 'pre';
}

enum FromConstant: string
{
	case D = Constants::PREFIX . '-d';
	case E = self::OWN;

	/** @var non-empty-string */
	const OWN = 'own';
}

function (): void {
	assertType("'Bar'", StringEnum::B->value);
	assertNativeType("'Bar'", StringEnum::B->value);

	assertType('1337', IntEnum::C->value);
	assertNativeType('1337', IntEnum::C->value);

	assertType("'B'", StringEnum::B->name);
	assertNativeType("'B'", StringEnum::B->name);

	assertType("'X'", PureEnum::X->name);
	assertNativeType("'X'", PureEnum::X->name);

	assertType("'pre-d'", FromConstant::D->value);
	assertNativeType("'pre-d'", FromConstant::D->value);

	assertType("'own'", FromConstant::E->value);
	assertNativeType("'own'", FromConstant::E->value);
};

function (StringEnum $stringEnum, IntEnum $intEnum, StringEnum|IntEnum $either, PureEnum $pureEnum): void {
	assertType("'Bar'|'Foo'", $stringEnum->value);
	assertNativeType("'Bar'|'Foo'", $stringEnum->value);

	assertType("'A'|'B'", $stringEnum->name);
	assertNativeType("'A'|'B'", $stringEnum->name);

	assertType('1337', $intEnum->value);
	assertNativeType('1337', $intEnum->value);

	assertType("'C'", $intEnum->name);
	assertNativeType("'C'", $intEnum->name);

	assertType("'X'|'Y'", $pureEnum->name);
	assertNativeType("'X'|'Y'", $pureEnum->name);

	assertType("1337|'Bar'|'Foo'", $either->value);
	assertNativeType("1337|'Bar'|'Foo'", $either->value);

	assertType("'A'|'B'|'C'", $either->name);
	assertNativeType("'A'|'B'|'C'", $either->name);

	if ($stringEnum === StringEnum::A) {
		assertType("'Foo'", $stringEnum->value);
		assertNativeType("'Foo'", $stringEnum->value);
	}
};

function (\BackedEnum $backedEnum, \UnitEnum $unitEnum): void {
	assertType('int|string', $backedEnum->value);
	assertNativeType('int|string', $backedEnum->value);

	assertType('non-decimal-int-string&non-falsy-string', $backedEnum->name);
	assertNativeType('string', $backedEnum->name);

	assertType('non-decimal-int-string&non-falsy-string', $unitEnum->name);
	assertNativeType('string', $unitEnum->name);
};
