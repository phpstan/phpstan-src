<?php

namespace ConstructorCallMethodCase;

class SameCase
{

	private int $x;

	public function __construct()
	{
		$this->show();
		$this->x = 1;
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class OtherCase
{

	private int $x;

	public function __construct()
	{
		$this->SHOW();
		$this->x = 1;
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class OtherCaseNested
{

	private int $x;

	public function __construct()
	{
		$this->Setup();
		$this->x = 1;
	}

	private function setup(): void
	{
		$this->SHOW();
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class OtherCaseAfterInit
{

	private int $x;

	public function __construct()
	{
		$this->INIT();
		$this->Show();
	}

	private function init(): void
	{
		$this->x = 1;
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class UpperCaseConstructor
{

	private int $x;

	public function __CONSTRUCT()
	{
		$this->show();
		$this->x = 1;
	}

	private function show(): void
	{
		echo $this->x;
	}

}
