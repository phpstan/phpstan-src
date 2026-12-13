<?php // lint >= 8.1

declare(strict_types = 1);

namespace ReadonlyConstructorCallMethodCase;

class OtherCase
{

	private readonly int $x;

	public function __construct()
	{
		$this->x = 1;
		$this->SETUP();
	}

	private function setup(): void
	{
		$this->x = 2;
	}

	public function getX(): int
	{
		return $this->x;
	}

}
