<?php declare(strict_types = 1);

namespace ArrowFunctionGenerators;

function generate(): \Generator
{
	yield 1;
}

function test(): void
{
	$a = static fn (): \Generator => generate();
	$b = static fn (): iterable => (int) (yield 1);
	$c = static fn (): callable => static fn (): iterable => yield 1;
	$d = static fn (): callable => static function () {
		yield 1;
	};
	$e = static fn (): object => new class {
		public function foo(): \Generator {
			yield 1;
		}
	};
	$f = static fn (): iterable => true ? 1 : (yield 1);
	$g = static fn (): iterable => throw (yield new \Exception());
	$h = static fn (): iterable => new class(yield 1) {};
	$i = static fn (): iterable => (int) (yield from [1, 2]);
	$j = static fn (): iterable => false && (yield 1);
	$k = static fn (): iterable => match (1) { 1 => 1, default => (yield 1) };
}
