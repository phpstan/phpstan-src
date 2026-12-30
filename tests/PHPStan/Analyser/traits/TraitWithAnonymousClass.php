<?php

namespace AnalyseTraits;

trait TraitWithAnonymousClass
{

	public function create(): object
	{
		return new class {

			public function doFoo(): int
			{
				return 'foo';
			}

			public function doBar(): int
			{
				return 'bar'; // @phpstan-ignore return.type
			}

		};
	}

}
