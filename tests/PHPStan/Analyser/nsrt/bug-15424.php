<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15424Types;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

final class Dekking
{
	public static float $total = 0.0;

	public Dekking $self;

	public function __construct(public float $amount, public ?Dekking $next = null)
	{
		$this->self = $this;
	}
}

final class Other
{
	public int $count = 0;
}

final class Both
{
	public function __construct(public string $amount)
	{
	}
}

function nullableReceiver(?Dekking $d): void
{
	assertType('float', $d->amount);
	assertNativeType('*ERROR*', $d->amount);

	$name = 'amount';
	assertNativeType('*ERROR*', $d->$name);

	assertType('float', $d::$total);
	assertNativeType('*ERROR*', $d::$total);

	if ($d !== null) {
		assertNativeType('float', $d->amount);
		assertNativeType('float', $d::$total);
	}
}

function nullableProperty(Dekking $d): void
{
	assertNativeType('Bug15424Types\Dekking|null', $d->next);
	assertNativeType('*ERROR*', $d->next->amount);
}

function unionReceiver(Dekking|Other $a, Dekking|Both $b, Dekking|Both|null $c): void
{
	assertNativeType('*ERROR*', $a->amount);
	assertNativeType('float|string', $b->amount);
	assertNativeType('*ERROR*', $c->amount);
	assertNativeType('*ERROR*', $a::$total);
}

function nullsafeChain(?Dekking $d): void
{
	assertNativeType('float|null', $d?->amount);
	assertNativeType('float|null', $d?->self->amount);
	assertNativeType('float|null', $d?->self->self->amount);
	assertNativeType('float|null', $d?->self::$total);
}

function narrowedNullableReceiver(?Dekking $d): void
{
	if ($d->amount) {
	} else {
		assertNativeType('0.0|null', $d->amount);
	}

	if ($d->amount === null) {
	}
	assertNativeType("'x'|float", $d->amount ?? 'x');
	if (isset($d->amount)) {
		assertNativeType('float', $d->amount);
	}
	if (!empty($d->amount)) {
		assertNativeType('float', $d->amount);
	}
}

function narrowedNullsafeChain(Dekking $d): void
{
	if ($d->next->amount === null) {
	}
	assertNativeType('float|null', $d->next?->amount);
	assertNativeType("'x'|float", $d->next?->amount ?? 'x');
	if (isset($d->next?->amount)) {
		assertNativeType('float', $d->next?->amount);
	}
}

function ensuredNullsafeChain(?Dekking $d): void
{
	assertNativeType("'x'|float", $d?->next?->amount ?? 'x');
	assertNativeType("'x'|float", $d?->next->amount ?? 'x');
	if (isset($d?->next?->amount)) {
		assertNativeType('float', $d?->next?->amount);
	}
}

function narrowedThenReceiverNotNull(?Dekking $d): void
{
	if ($d->amount === 1.0) {
	}
	if ($d !== null) {
		assertNativeType('float', $d->amount);
	}
}

function narrowedThenUnionReceiverNotNull(Dekking|Other|null $c): void
{
	if ($c->amount) {
	} else {
		assertNativeType('0.0|null', $c->amount);
		if ($c !== null) {
			// Other has no $amount, so the fetch can still give null
			assertNativeType('0.0|null', $c->amount);
		}
	}
}

function narrowedThenEarlyReturn(?Dekking $d): void
{
	if ($d->amount) {
	} else {
		assertNativeType('0.0|null', $d->amount);
		if ($d === null) {
			return;
		}
		assertNativeType('0.0', $d->amount);
	}
}

function narrowedThenEnsured(?Dekking $d): void
{
	if ($d->amount) {
	} else {
		$self = $d->self ?? $d;
		$isSet = isset($d->self);
		assertNativeType('0.0|null', $d->amount);
	}
}

function nullableNarrowedProperty(?Dekking $d): void
{
	if ($d->next === null) {
	}
	if ($d !== null) {
		assertNativeType('Bug15424Types\\Dekking|null', $d->next);
	}
}

function deepNullsafeCoalesce(Dekking $d): void
{
	assertNativeType("'x'|float", $d->next?->next->next?->amount ?? 'x');
}

function narrowedThenAsserted(?Dekking $d): void
{
	if ($d->amount === 1.0) {
	}
	assert($d instanceof Dekking);
	assertNativeType('float', $d->amount);
}

function narrowedThenInstanceof(?Dekking $d): void
{
	if ($d->amount === 1.0) {
	}
	if ($d instanceof Dekking) {
		assertNativeType('float', $d->amount);
	}
}

function assignedThenNarrowed(?Dekking $d, int $i): void
{
	$d->amount = $i;
	if ($d !== null) {
		assertNativeType('int', $d->amount);
	}
}

function narrowedThroughUntrackedLink(?Dekking $d): void
{
	if ($d->self->amount) {
	} else {
		assertNativeType('0.0|null', $d->self->amount);
		if ($d !== null) {
			assertNativeType('0.0', $d->self->amount);
		}
	}
}

final class Loose
{
	public mixed $value = null;
}

function mixedPropertyNarrowedToNull(?Loose $l): void
{
	if ($l->value !== null) {
		return;
	}
	if ($l === null) {
		return;
	}
	assertNativeType('null', $l->value);
}
