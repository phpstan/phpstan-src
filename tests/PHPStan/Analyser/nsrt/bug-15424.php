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
