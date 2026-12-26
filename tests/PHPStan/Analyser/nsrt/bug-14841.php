<?php // lint >= 8.3

declare(strict_types = 1);

namespace Bug14841;

use function PHPStan\Testing\assertType;

readonly class HelloWorld
{

	private ?string $foo;

	public function __construct()
	{
		$this->foo = 'bar';
		assertType("'bar'", $this->foo);
	}

	public function __clone()
	{
		$this->foo = null;
	}

	public function hasFoo(): bool
	{
		assertType('string|null', $this->foo);

		return $this->foo !== null;
	}

}

readonly class WithoutClone
{

	private ?string $foo;

	public function __construct()
	{
		$this->foo = 'bar';
	}

	public function doFoo(): void
	{
		assertType("'bar'", $this->foo);
	}

}

trait CloneTrait
{

	public function __clone()
	{
		$this->foo = null;
	}

}

final class CloneFromTrait
{

	use CloneTrait;

	private readonly ?string $foo;

	public function __construct()
	{
		$this->foo = 'bar';
	}

	public function doFoo(): void
	{
		assertType('string|null', $this->foo);
	}

}

final class StillInitialized
{

	private readonly int $foo;

	public function __construct()
	{
		$this->foo = 1;
	}

	public function __clone()
	{
		$this->foo = 2;
	}

	public function doFoo(): int
	{
		return $this->foo ?? 3;
	}

}
