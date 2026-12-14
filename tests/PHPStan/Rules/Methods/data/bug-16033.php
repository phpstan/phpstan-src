<?php declare(strict_types = 1);

namespace Bug16033;

class X {
	/** @param array{type: 'a', n: int<0, 100>}|array{type: 'b', n: int<0, 100>, extra?: int} $p */
	public function range(array $p): void {}

	/** @param array{type: 'a', f1: bool, f2: bool, f3: bool, f4: bool, f5: bool, f6: bool}|array{type: 'b', f1: bool, f2: bool, f3: bool, f4: bool, f5: bool, f6: bool, extra?: int} $p */
	public function flags(array $p): void {}

	/**
	 * @param 'a'|'b' $type
	 * @param int<0, 100> $n
	 */
	public function call(string $type, int $n, bool $b): void {
		$this->range(['type' => $type, 'n' => $n]);
		$this->flags(['type' => $type, 'f1' => $b, 'f2' => $b, 'f3' => $b, 'f4' => $b, 'f5' => $b, 'f6' => $b]);
	}

	/** @param array{n: int<0, 100>, type: 'a'}|array{n: int<0, 100>, type: 'b', extra?: int} $p */
	public function rangeFirst(array $p): void {}

	/**
	 * @param 'a'|'b' $type
	 * @param 'a'|'c' $otherType
	 * @param int<0, 100> $n
	 */
	public function callMore(string $type, string $otherType, int $n): void {
		$this->rangeFirst(['n' => $n, 'type' => $type]);
		$this->range(['type' => $otherType, 'n' => $n]);
	}

	/** @param array{type: 'a', n: int<0, 5>}|array{type: 'b', n: int<0, 5>, extra?: int} $p */
	public function narrow(array $p): void {}

	/**
	 * @param 'a'|'b' $type
	 */
	public function callNarrow(string $type, int $n): void {
		$this->narrow(['type' => $type, 'n' => $n]);
	}
}
