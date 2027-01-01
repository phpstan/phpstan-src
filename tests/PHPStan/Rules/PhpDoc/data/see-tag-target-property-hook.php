<?php // lint >= 8.4

namespace SeeTagTargetPropertyHook;

class Foo
{

	public int $value {
		/** @see self::existing() */
		get => 1;
		/** @see self::missingInHook() */
		set {
		}
	}

	public function existing(): void
	{
	}

}
