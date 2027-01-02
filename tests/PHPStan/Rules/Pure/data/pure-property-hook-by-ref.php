<?php // lint >= 8.4

declare(strict_types = 1);

namespace PurePropertyHookByRef;

final class Hooked
{

	/** @var list<int> */
	private array $backing = [3, 1, 2];

	public int $moved {
		/** @phpstan-pure */
		get {
			next($this->backing);

			return 1;
		}
	}

	public int $sorted {
		/** @phpstan-pure */
		get {
			sort($this->backing);

			return 1;
		}
	}

}
