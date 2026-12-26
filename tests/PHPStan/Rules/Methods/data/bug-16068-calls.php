<?php // lint >= 8.6

namespace Bug16068Calls;

class Base { public function run(int $x, int $y): void {} }
class Other {}

trait T
{
	public function check(): void
	{
		if ($this instanceof Other && parent::enabled()) {
			$callable = parent::missing(...);
			parent::run(x: 1, 2);
			$partial = parent::run(x: 1, ?);
		}

		$invalid = parent::missing(...);
	}
}

class Child extends Base { use T; }
