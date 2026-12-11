<?php declare(strict_types = 1);

namespace Bug16004Types;

use function PHPStan\Testing\assertType;

abstract class IntBox
{
	abstract public function first(): int;

	/** @return list<int> */
	abstract public static function all(): array;
}

abstract class StringBox
{
	abstract public function first(): string;

	/** @return list<string> */
	abstract public static function all(): array;
}

/**
 * @param IntBox|StringBox $box
 * @param IntBox|StringBox $other
 */
function methodCall($box, $other, IntBox $intBox): void
{
	$value = $box->first();
	assertType('int|string', $value);
	if ($box instanceof IntBox) {
		assertType('int', $value);
	} else {
		assertType('string', $value);
	}

	if ($other instanceof IntBox) {
		assertType('int|string', $value);
	}

	$box = $intBox;
	assertType('int|string', $value);
}

class Other
{

}

/** @param IntBox|Other $box */
function memberWithoutMethod($box): void
{
	$value = $box->first();
	if ($box instanceof Other) {
		assertType('int', $value);
	}
}

/**
 * @param IntBox|StringBox $box
 */
function maybeDefinedReceiver($box): void
{
	if (rand(0, 1)) {
		$receiver = $box;
	}
	$value = $receiver->first();
	if ($receiver instanceof IntBox) {
		assertType('int', $value);
	}
}

/**
 * @param class-string<IntBox>|class-string<StringBox> $className
 */
function staticCall(string $className): void
{
	$values = $className::all();
	if (is_a($className, IntBox::class, true)) {
		assertType('list<int>', $values);
	}

	foreach ($className::all() as $value) {
		assertType('int|string', $value);
		if (is_a($className, StringBox::class, true)) {
			assertType('string', $value);
		}
	}
}
