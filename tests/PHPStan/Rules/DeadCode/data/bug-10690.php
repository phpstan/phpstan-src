<?php // lint >= 8.2

declare(strict_types = 1);

namespace Bug10690;

trait Shared
{

	private const URL = 'x';

}

class UsesIt
{

	use Shared;

	public function run(): string
	{
		return self::URL;
	}

}

class DoesNotUseIt
{

	use Shared;

}
