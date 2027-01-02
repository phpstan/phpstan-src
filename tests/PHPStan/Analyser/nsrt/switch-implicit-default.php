<?php

namespace SwitchImplicitDefault;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @param 'a'|'b' $type */
	public function returnBelow(string $type): string
	{
		switch ($type) {
			case 'a':
				return 'first';
			case 'b':
				return 'second';
		}

		return assertType('*NEVER*', $type);
	}

	/** @param 'a'|'b' $type */
	public function throwBelow(string $type): string
	{
		switch (true) {
			case $type === 'a':
				return 'first';
			case $type === 'b':
				return 'second';
		}

		throw new \LogicException(assertType('*NEVER*', $type));
	}

	/** @param 'a'|'b' $type */
	public function sameAsDefaultCase(string $type): void
	{
		$implicit = static function () use ($type) {
			switch ($type) {
				case 'a':
					return 1;
				case 'b':
					return 2;
			}

			return null;
		};
		$explicit = static function () use ($type) {
			switch ($type) {
				case 'a':
					return 1;
				case 'b':
					return 2;
				default:
					return null;
			}
		};

		assertType('1|2|null', $implicit());
		assertType('1|2|null', $explicit());
	}

}
