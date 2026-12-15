<?php

namespace Bug16024;

trait CallerFirst
{
	private function initialize(): void
	{
		$this->assignValue();
	}

	private function assignValue(): void
	{
		$this->value = 'initialized';
	}
}

final class WithCallerFirst
{
	use CallerFirst;

	public string $value;

	public function __construct()
	{
		$this->initialize();
	}
}

trait CalleeFirst
{
	private function assignValue(): void
	{
		$this->value = 'initialized';
	}

	private function initialize(): void
	{
		$this->assignValue();
	}
}

final class WithCalleeFirst
{
	use CalleeFirst;

	public string $value;

	public function __construct()
	{
		$this->initialize();
	}
}

final class WithoutTrait
{
	public string $value;

	public function __construct()
	{
		$this->initialize();
	}

	private function initialize(): void
	{
		$this->assignValue();
	}

	private function assignValue(): void
	{
		$this->value = 'initialized';
	}
}

trait NestedInitializer
{
	private function assignValue(): void
	{
		$this->value = 'initialized';
	}
}

trait WithNestedInitializer
{
	private function otherCaller(): void
	{
		$this->initialize();
	}

	use NestedInitializer;

	private function initialize(): void
	{
		$this->assignValue();
	}
}

final class WithNestedTrait
{
	use WithNestedInitializer;

	public string $value;

	public function __construct()
	{
		$this->initialize();
	}
}

trait CallsAliasedInitializer
{
	private function otherCaller(): void
	{
		$this->initialize();
	}

	private function assignValue(): void
	{
		$this->value = 'initialized';
	}

	private function initialize(): void
	{
		$this->assignAliasedValue();
	}
}

final class WithAliasedInitializer
{
	use CallsAliasedInitializer {
		assignValue as private assignAliasedValue;
	}

	public string $value;

	public function __construct()
	{
		$this->initialize();
	}
}
