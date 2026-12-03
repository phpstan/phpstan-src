<?php declare(strict_types = 1);

namespace Bug15908;

/** @template T */
final class Box {
	/** @var T */
	public $v;
	/** @param T $v */
	public function __construct($v) { $this->v = $v; }
}

/**
 * @param array{a: int, t: int} $r
 * @return Box<array{a: int, t: string}>
 */
function f(array $r): Box {
	$v = ['t' => (string) $r['t']] + $r;
	return new Box($v);
}

/**
 * @param array{a: int, t: int} $r
 * @return Box<array{a: int, t: int}>
 */
function differentValueType(array $r): Box {
	$v = ['t' => (string) $r['t']] + $r;
	return new Box($v);
}
