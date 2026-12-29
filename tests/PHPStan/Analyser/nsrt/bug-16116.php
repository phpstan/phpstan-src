<?php // lint >= 8.5

declare(strict_types = 1);

namespace Bug16116;

use Attribute;
use Closure;
use function PHPStan\Testing\assertType;

#[Attribute]
final class Attr
{
	public function __construct(public Closure $closure)
	{
	}
}

final class Foo
{
	public const C = static function (string $class): void {
		/** @var class-string $class */
		assertType('class-string', $class);
	};

	public Closure $property = static function (string $class): void {
		/** @var class-string $class */
		assertType('class-string', $class);
	};

	#[Attr(static function (string $class): void {
		/** @var class-string $class */
		assertType('class-string', $class);
	})]
	public function inAttribute(): void
	{
	}

	public function inParameterDefault(
		Closure $closure = static function (string $class): void {
			/** @var class-string $class */
			assertType('class-string', $class);
		},
	): void
	{
	}

	public function inMethodBody(): void
	{
		static function (string $class): void {
			/** @var class-string $class */
			assertType('class-string', $class);
		};
	}
}

trait FooTrait
{
	#[Attr(static function (string $class): void {
		/** @var class-string $class */
		assertType('class-string', $class);
	})]
	public function inTraitAttribute(): void
	{
	}
}

final class UsesFooTrait
{
	use FooTrait;
}
