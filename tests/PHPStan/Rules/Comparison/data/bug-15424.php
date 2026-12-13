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

function narrowedNullableReceiver(?Dekking $data): ?string
{
	if ($data->amount) {
		return 'x';
	} else {
		if ($data->amount === null) {
			return null;
		}
	}

	return 'y';
}

function narrowedNullableStaticReceiver(?Totals $totals): ?string
{
	// `null::$total` throws, so $totals is not null in the else branch
	if ($totals::$total) {
		return 'x';
	} else {
		if ($totals::$total === null) {
			return null;
		}
	}

	return 'y';
}

function issetAfterNarrowing(?Dekking $data): ?string
{
	if ($data->amount === null) {
	}
	if (isset($data->amount)) {
		if ($data->amount === null) {
			return null;
		}
	}
	if (!empty($data->amount)) {
		if ($data->amount === null) {
			return null;
		}
	}

	return 'x';
}

function narrowedThenReceiverNotNull(?Dekking $data): ?string
{
	if ($data->amount === 1.0) {
		return 'x';
	}
	if ($data !== null) {
		if ($data->amount === null) {
			return null;
		}
	}

	return 'y';
}

function narrowedThenEnsured(?Dekking $data): ?string
{
	if ($data->amount) {
		return 'x';
	} else {
		$fallback = $data->amount ?? 1.0;
		if ($data->amount === null) {
			return null;
		}
	}

	return 'z';
}
