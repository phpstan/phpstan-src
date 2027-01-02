<?php // lint >= 8.0

declare(strict_types = 1);

namespace UnusedPrivatePropertyInTrait;

trait Properties
{

	private int $usedByOneClass = 0;

	private int $unused; // error

	private static int $staticUnused; // error

	private int $onlyWrittenByAll; // error

	/** @var int */
	private $onlyReadByAll; // error

	private int $writtenByOneReadByOther;

	private int $first = 1, // error
		$second = 2; // error

	/**
	 * @get
	 * @set
	 */
	private int $tagged;

}

class UserOne
{

	use Properties;

	public function run(): int
	{
		$this->onlyWrittenByAll = 1;
		$this->writtenByOneReadByOther = 1;

		return $this->usedByOneClass + $this->onlyReadByAll;
	}

}

class UserTwo
{

	use Properties;

	public function run(): int
	{
		$this->onlyWrittenByAll = 2;

		return $this->writtenByOneReadByOther;
	}

}

trait Promoted
{

	public function __construct(
		private int $promotedRead,
		private int $promotedNeverRead, // error
	)
	{
	}

}

class ReadsPromoted
{

	use Promoted;

	public function run(): int
	{
		return $this->promotedRead;
	}

}

class DoesNotReadPromoted
{

	use Promoted;

}

trait AccessedDynamically
{

	private int $dynamic = 1;

}

class AccessesDynamically
{

	use AccessedDynamically;

	public function run(string $name): mixed
	{
		return $this->$name;
	}

}

trait UsesItself
{

	private int $usedByTrait = 0;

	public function increase(): int
	{
		return ++$this->usedByTrait;
	}

}

class UsesUsesItself
{

	use UsesItself;

}

trait Redeclared
{

	private int $redeclared = 1;

	private int $redeclaredUnused = 1; // error

}

class Redeclares
{

	use Redeclared;

	private int $redeclared = 1;

	private int $redeclaredUnused = 1; // error in class

	public function run(): int
	{
		return $this->redeclared;
	}

}
