<?php // lint >= 8.1

namespace Bug16061;

class Base
{

	public function __construct(public readonly string $type)
	{
	}

	protected function initializeInBase(): void
	{
		$this->type = 'base';
	}

}

class SkipsParent extends Base
{

	public function __construct()
	{
	}

}

class CallsParent extends Base
{

	public function __construct()
	{
		parent::__construct('child');
	}

}

class InheritsConstructor extends Base
{

}

class CallsParentThroughHelper extends Base
{

	public function __construct()
	{
		$this->initialize();
	}

	private function initialize(): void
	{
		parent::__construct('child');
	}

}

class ThrowsBeforeConstruction extends Base
{

	public function __construct()
	{
		throw new \RuntimeException();
	}

}

class CallsInheritedInitializer extends Base
{

	public function __construct()
	{
		$this->initializeInBase();
	}

}
