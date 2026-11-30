<?php declare(strict_types = 1);

namespace Bug15886ReadonlyPhpDoc;

class Foo
{

	/**
	 * @readonly
	 * @var list<string>
	 */
	private array $cache;

	/** @param list<string> $c */
	public function __construct(array &$c)
	{
		$this->cache = &$c;
	}

	/** @return list<string> */
	public function get(): array
	{
		return $this->cache;
	}

}
