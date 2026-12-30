<?php // lint >= 8.0

declare(strict_types = 1);

namespace UnusedPrivatePropertyInTraitUninitialized;

trait Uninitialized
{

	private int $reportedAsUninitialized;

	/** @var int|null */
	private $withoutType;

	public function read(): int
	{
		return $this->reportedAsUninitialized + (int) $this->withoutType;
	}

}

class UsesUninitialized
{

	use Uninitialized;

}
