<?php

namespace Bug16068;

class Base { public function run(): void {} }
class Other {}

trait T
{
	public function run(): void
	{
		if ($this instanceof Base) {
			parent::run();
			parent::missing();
		}

		parent::run();
	}
}

class Child extends Base { use T; }
class Unrelated extends Other { use T; }
class Standalone
{
	use T;

	public function outsideTrait(): void
	{
		if ($this instanceof Base) {
			parent::run();
		}
	}
}
