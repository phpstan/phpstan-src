<?php declare(strict_types = 1); // lint >= 8.0

namespace Bug15424;

final class Dekking
{
	public function __construct(public float $amount)
	{
	}
}

function nullableReceiver(?Dekking $data = null): ?string
{
	if ($data->amount === null) {
		return null;
	}

	return 'x';
}

function nonNullableReceiver(Dekking $data): ?string
{
	if ($data->amount === null) {
		return null;
	}

	return 'x';
}

final class Totals
{
	public static float $total = 0.0;
}

function nullableStaticReceiver(?Totals $totals): ?string
{
	if ($totals::$total === null) {
		return null;
	}

	return 'x';
}
