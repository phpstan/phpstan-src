<?php

namespace PrivateMethodUsedInSwitchImplicitDefault;

class Foo
{

	/** @param 'a'|'b' $type */
	public function doFoo(string $type): string
	{
		switch ($type) {
			case 'a':
				return 'first';
			case 'b':
				return 'second';
		}

		throw $this->createException($type);
	}

	private function createException(string $type): \LogicException
	{
		return new \LogicException($type);
	}

}
