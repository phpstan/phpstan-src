<?php // lint >= 8.3

/*
 * instructions: 4.426B
 * cycles: 5.972B
 * memory: 8.716MiB
 */

declare(strict_types = 1);

namespace BenchNestedClosuresDistinctCalls;

/**
 * Invoking $group types its parameters with the constant arguments, so
 * every call walks its body anew, and with it the arrow functions nested in
 * it: array_map() prices its callback per element of a constant array, and
 * the callback's own array_map() and array_filter() callbacks are asked from
 * two walks deep, where the depth guard answers them. Only the walk that hit
 * the guard prices its returns again; the walks around it keep what they
 * stored instead of walking the nested closures once more.
 */
enum Reason
{
	case NONE;
}

final class Seat
{
	public static function adult(bool $a, bool $b): self { return new self(); }
	public static function child(int $age, bool $a, Reason $r, bool $b): self { return new self(); }
}

final class Id
{
	public static function fromString(string $id): self { return new self(); }
}

final class DataTest
{
	private const array KIND_IDS = ['A' => 'id-a', 'B' => 'id-b', 'C' => 'id-c', 'D' => 'id-d'];

	/** @return list<mixed> */
	public static function data(): array
	{
		$group = static fn (
			string $kind,
			string $seats,
		): array => [
			Id::fromString(self::KIND_IDS[$kind]),
			array_map(
				static fn (string $part): array => array_merge(
					[Seat::adult(true, true)],
					array_filter(
						array_map(
							static fn (string $seat): ?Seat => match (trim($seat)) {
								'adult' => Seat::adult(false, false),
								'child' => Seat::child(9, true, Reason::NONE, false),
								'' => null,
								default => throw new \LogicException('Unknown seat ' . trim($seat)),
							},
							explode(' ', $part),
						),
						static fn (?Seat $seat): bool => $seat !== null,
					),
				),
				explode('|', $seats),
			),
		];

		return [
			$group(kind: 'A', seats: 'adult'),
			$group(kind: 'A', seats: 'child'),
			$group(kind: 'A', seats: 'adult child'),
			$group(kind: 'A', seats: 'adult | adult'),
			$group(kind: 'A', seats: 'child | adult child'),
			$group(kind: 'A', seats: 'adult adult'),
			$group(kind: 'A', seats: 'adult '),
			$group(kind: 'A', seats: 'child '),
			$group(kind: 'A', seats: 'adult child '),
			$group(kind: 'A', seats: 'adult | adult '),
			$group(kind: 'A', seats: 'child | adult child '),
			$group(kind: 'A', seats: 'adult adult '),
			$group(kind: 'A', seats: 'adult  '),
			$group(kind: 'A', seats: 'child  '),
			$group(kind: 'A', seats: 'adult child  '),
			$group(kind: 'A', seats: 'adult | adult  '),
			$group(kind: 'A', seats: 'child | adult child  '),
			$group(kind: 'A', seats: 'adult adult  '),
			$group(kind: 'A', seats: 'adult   '),
			$group(kind: 'A', seats: 'child   '),
			$group(kind: 'A', seats: 'adult child   '),
			$group(kind: 'A', seats: 'adult | adult   '),
			$group(kind: 'A', seats: 'child | adult child   '),
			$group(kind: 'A', seats: 'adult adult   '),
			$group(kind: 'A', seats: 'adult    '),
			$group(kind: 'A', seats: 'child    '),
			$group(kind: 'A', seats: 'adult child    '),
			$group(kind: 'A', seats: 'adult | adult    '),
			$group(kind: 'A', seats: 'child | adult child    '),
			$group(kind: 'A', seats: 'adult adult    '),
		];
	}
}
