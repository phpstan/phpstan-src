<?php declare(strict_types = 1);

namespace ForeachWithoutPollution;

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

class Foo
{

	public ?string $name = null;

	/** @var array<string, array<int, string>> */
	public array $rows = [];

	public function clear(): void
	{
		$this->name = null;
	}

	public function forgottenProperty(): void
	{
		if ($this->name === null) {
			return;
		}

		foreach ([1, 2] as $i) {
			$this->clear();
		}

		assertType('string|null', $this->name);
	}

	public function keptProperty(): void
	{
		if ($this->name === null) {
			return;
		}

		foreach ([1, 2] as $i) {
			echo $i;
		}

		assertType('string', $this->name);
	}

	public function unsetVariable(): void
	{
		$x = 1;
		foreach ([1, 2] as $i) {
			unset($x);
		}

		assertVariableCertainty(TrinaryLogic::createNo(), $x);
	}

	public function newVariable(): void
	{
		foreach ([1, 2] as $i) {
			$y = $i;
		}

		assertVariableCertainty(TrinaryLogic::createMaybe(), $y);
		assertType('2', $y);
	}

	/** @param 1|3 $column */
	public function offsetNarrowedInLoop(string $id, int $column): void
	{
		foreach (['a', 'b'] as $class) {
			if ($this->rows[$id] === []) {
				echo $class;
			}
		}

		$cell = $this->rows[$id][$column];
		assertType('string', $cell);
	}

}
