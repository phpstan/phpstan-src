<?php declare(strict_types = 1);

namespace Bug16020;

abstract class Base
{
	public int $a = 0;
}

final class Child extends Base
{
	private int $p1 = 0;
	private int $p2 = 0;
	private int $p3 = 0;
	private int $p4 = 0;
	private int $p5 = 0;
	private int $p6 = 0;
	private int $p7 = 0;
	private int $p8 = 0;
	private int $p9 = 0;
	private int $p10 = 0;
	private int $p11 = 0;
	private int $p12 = 0;
	private int $p13 = 0;
	private int $p14 = 0;
	private int $p15 = 0;

	public function dump(): void
	{
		$body = [];
		foreach ((array) $this as $key => $value) {
			$body[$key] = $value;
		}
	}
}
