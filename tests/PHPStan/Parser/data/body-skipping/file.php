<?php // lint >= 8.4

namespace BodiesOutsideOfAnalysis;

class Hooked
{

	public int $readInAnonymousClass {
		get {
			$o = new class {

				private int $readInAnonymousClass = 5;

				public function get(): int
				{
					return $this->readInAnonymousClass;
				}

			};

			return $o->get();
		}
	}

	public int $readInNestedFunction {
		get {
			function nested(): void
			{
				echo $this->readInNestedFunction;
			}

			return 1;
		}
	}

	public int $virtual {
		get {
			return 1;
		}
	}

	public int $backed {
		get => $this->backed;
	}

	public function setAll(): void
	{
		$this->virtual = 1;
	}

}

class HookedConstructor
{

	public function __construct(
		public int $promoted {
			get {
				return (new class {

					public int $promoted = 1;

					public function get(): int
					{
						return $this->promoted;
					}

				})->get();
			}
		},
		private string $name = 'foo',
	)
	{
		$this->name = 'bar';
	}

	public function getName(): string
	{
		return $this->name;
	}

}

function notVariadic(int $a): int
{
	return $a + strlen('func_get_args');
}

function variadic()
{
	return func_get_args();
}

function variadicInClosure()
{
	return (function () {
		return func_num_args();
	})();
}

function generator()
{
	if (rand(0, 1) === 1) {
		yield 1;
	}
}

if (PHP_VERSION_ID >= 80000) {
	function byVersion(int $a): int
	{
		return $a;
	}
} else {
	function byVersion(string $a, string $b): string
	{
		return $a . $b;
	}
}
