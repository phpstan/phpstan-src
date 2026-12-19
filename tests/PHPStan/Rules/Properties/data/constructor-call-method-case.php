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

class StaticCallOtherCase
{

	private int $x;

	public function __construct()
	{
		self::SHOW();
		static::Show();
		$this->x = 1;
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class AdditionalConstructorSameCaseNested
{

	private int $x;

	public function __construct()
	{
		$this->setUp();
		$this->x = 1;
	}

	public function setUp(): void
	{
		$this->show();
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class AdditionalConstructorOtherCaseNested
{

	private int $x;

	public function __construct()
	{
		$this->setUp();
		$this->x = 1;
	}

	public function setUp(): void
	{
		$this->show();
	}

	private function show(): void
	{
		echo $this->x;
	}

}

class AdditionalConstructorOtherCaseReadsFirst
{

	private int $x;

	public function setUp(): void
	{
		echo $this->x;
		$this->x = 1;
	}

}

class ParentSameCase
{

	public function __construct()
	{
	}

	public function show(): void
	{
	}

}

class ParentOtherCase
{

	public function __Construct()
	{
	}

	public function Show(): void
	{
	}

}

class ParentCallSameCase extends ParentSameCase
{

	private int $x;

	public function __construct()
	{
		parent::__construct();
		parent::show();
		$this->x = 1;
		$this->show();
	}

	public function show(): void
	{
		echo $this->x;
	}

}

class ParentCallOtherCase extends ParentOtherCase
{

	private int $x;

	public function __construct()
	{
		parent::__construct();
		parent::show();
		$this->x = 1;
		$this->show();
	}

	public function show(): void
	{
		echo $this->x;
	}

}
