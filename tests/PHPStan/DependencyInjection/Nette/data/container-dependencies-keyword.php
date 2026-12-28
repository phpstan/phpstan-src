<?php

namespace ContainerDependencies;

class Keyword
{

	public const NAMESPACE = 'a';

	public const USE = 'b';

	public $namespace = 'a';

	public $use = 'b';

	public $class = 'c';

	public static function namespace(): void
	{
	}

	public static function use(): void
	{
	}

	public static function named(int $namespace = 0, int $use = 0, int $class = 0): void
	{
	}

}
