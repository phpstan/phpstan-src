<?php declare(strict_types = 1);

namespace Bug9773;

class Abc {
	
}

class HelloWorld
{
	/**
	 * @param class-string $value
	 */
	public function sayHello(string $value): void
	{
		var_dump($value === 'Abcd');
		var_dump($value === 'Bug9773\Abc');
	}
}

class HelloWorld2
{
	/**
	 * @param class-string $value
	 */
	public function sayHello(string $value): void
	{
		var_dump(class_exists('Abcd') && $value === 'Abcd');
	}
}
