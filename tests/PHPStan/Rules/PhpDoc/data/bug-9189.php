<?php declare(strict_types = 1);

namespace Bug9189;

class HelloWorld
{
	public function sayHello(): void
	{
		/** @var class-string $superclass */
        $superclass = 'UnknownClass';

		/** @var class-string<object> $superclass */
        $superclass = 'UnknownClass';
	}
}
