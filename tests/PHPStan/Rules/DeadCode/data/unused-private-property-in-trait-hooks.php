<?php // lint >= 8.4

declare(strict_types = 1);

namespace UnusedPrivatePropertyInTraitHooks;

trait Hooked
{

	private int $onlyReadable { // error
		get => 1;
	}

	private int $readByOneClass {
		get => 2;
	}

	private int $onlyWritable { // error
		set (int $value) {
			echo $value;
		}
	}

}

class UserOne
{

	use Hooked;

	public function run(): int
	{
		return $this->readByOneClass;
	}

}

class UserTwo
{

	use Hooked;

}
