<?php // lint >= 8.1

namespace Bug16061SpecializedSubclasses;

class Amount
{

	public function __construct(protected readonly int $amount)
	{
	}

	public function format(): string
	{
		return (string) $this->amount;
	}

}

class HiddenAmount extends Amount
{

	public function __construct()
	{
	}

	public function format(): string
	{
		return '***';
	}

}

#[\Attribute]
class Plugin
{

	public function __construct(public readonly string $id)
	{
	}

}

#[\Attribute]
class PluginAspect extends Plugin
{

	public function __construct(public readonly string $label)
	{
	}

}
