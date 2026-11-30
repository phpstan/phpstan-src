<?php // lint >= 8.2

declare(strict_types = 1);

namespace Bug14571;

/** @template BoundT of array */
final readonly class Binder
{
	/**
	 * @param BoundT $bindShape
	 */
	public function __construct(array $bindShape) {}

	/** @param array<key-of<BoundT>, int> $vals */
	public function bindInts(array $vals): void {}
}

final readonly class Example
{
	/** @return Binder<array{id: int, hp: int}> */
	private static function getMyBinder(): Binder {
		return new Binder(['id' => 9000, 'hp' => 9001]);
	}

	public static function example(): void {
		$binder = self::getMyBinder();
		$binder->bindInts(['id' => 123, 'hp' => 1]);
		$binder->bindInts(['bogus' => 123, 'hp' => 1]);
	}
}
