<?php // lint >= 8.4

namespace BodiesOutsideOfAnalysis;

trait OutsideTrait
{

	public int $inTrait {
		set {
			new class ($value) {

				public function __construct(public int $inTrait)
				{
					$this->inTrait = 1;
				}

			};
		}
	}

	private ?int $value = null;

	/** @return static */
	public function setValue(int $value)
	{
		$this->value = $value;

		return $this;
	}

	public function many()
	{
		return \func_get_args();
	}

}
