<?php // lint >= 8.4

namespace Bug16061ChildInitialization;

class Base
{

	public function __construct(public readonly string $type)
	{
	}

}

class InitializesInChild extends Base
{

	public function __construct()
	{
		$this->type = 'child';
	}

}

class InitializesInChildOnOtherPath extends Base
{

	public function __construct(bool $callParent)
	{
		if ($callParent) {
			parent::__construct('parent');
			return;
		}

		$this->type = 'child';
	}

}
