<?php declare(strict_types = 1);

namespace Bug9214;

/**
 * @return \Generator<int, int, mixed, void>
 */
function generate(): \Generator
{
	yield 1;
}

function (): void {
	$callable = static function (array $values): \Generator {
		foreach ($values as $value) {
			yield $value * 2;
		}
	};

	$a = static fn (): \Generator => $callable([1, 2, 3]);
	$b = static fn (): \Generator => generate();
	$c = static fn (): iterable => generate();
	$d = static fn (): \Traversable => generate();
	$e = static fn (): iterable => yield 1;
	$f = static fn (): string => static function () {
		yield 1;
	};
	$g = static fn (): string => new class {
		public function foo(): \Generator
		{
			yield 1;
		}
	};
	$h = static fn (): iterable => (int) (yield 1);
	$i = static fn (): \Iterator => [yield 1];
	$j = static fn (): iterable => (int) (yield from [1, 2]);
};
