<?php declare(strict_types = 1);

namespace ClosureTypeCappedWalk;

use function PHPStan\Testing\assertType;

final class Seat
{

	public static function create(): self
	{
		return new self();
	}

}

function doFoo(): void
{
	// invoking $group walks its body, array_map() walks its callback per element, and the
	// callbacks inside are answered by the depth guard - pricing the returns again must not
	// read the types the capped walk remembered on its scopes
	$group = static fn (string $seats): array => array_map(
		static fn (string $part): array => array_filter(
			array_map(
				static fn (string $seat): ?Seat => $seat === '' ? null : Seat::create(),
				explode(' ', $part),
			),
			static fn (?Seat $seat): bool => $seat !== null,
		),
		explode('|', $seats),
	);

	assertType('array{array{0?: ClosureTypeCappedWalk\Seat}}', $group('a'));
	assertType('array{array{0?: ClosureTypeCappedWalk\Seat}, array{1?: ClosureTypeCappedWalk\Seat}}', $group('a | a  '));
}
