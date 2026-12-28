<?php // lint >= 8.4

declare(strict_types = 1);

namespace Bug14507;

class ExpressionGetter
{
	public bool $expensive {
		get => $this->expensive ??= $this->load();
	}

	private function load(): bool
	{
		return true;
	}
}

class BlockGetter
{
	public bool $expensive {
		get {
			return $this->expensive ??= true;
		}
	}
}

class DirectRead
{
	public bool $expensive {
		get => $this->expensive;
	}
}

class ConditionalInitialization
{
	public bool $expensive {
		get {
			if (rand(0, 1) === 0) {
				return $this->expensive ??= true;
			}

			return $this->expensive;
		}
	}
}

class SelfReadingInitializer
{
	public bool $expensive {
		get => $this->expensive ??= !$this->expensive;
	}
}
