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

class ParentSameCase
{

	public function setup(): void
	{
	}

}

class ParentOtherCase
{

	public function Setup(): void
	{
	}

}

class ParentCallAfterChildWrites extends ParentSameCase
{

	private readonly int $x;

	public function __construct()
	{
		$this->setup();
		parent::setup();
	}

	public function setup(): void
	{
		$this->x = 1;
	}

	public function getX(): int
	{
		return $this->x;
	}

}

class ParentCallAfterChildWritesOtherCase extends ParentOtherCase
{

	private readonly int $x;

	public function __construct()
	{
		$this->setup();
		parent::setup();
	}

	public function setup(): void
	{
		$this->x = 1;
	}

	public function getX(): int
	{
		return $this->x;
	}

}
