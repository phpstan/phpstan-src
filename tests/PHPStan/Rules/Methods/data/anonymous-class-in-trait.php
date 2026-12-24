<?php

namespace AnonymousClassInTrait;

trait Foo
{

	public function create(): object
	{
		return new class ([]) {

			/** @param list<int> $ids */
			public function __construct(array $ids)
			{
			}

			public function createNested(): object
			{
				return new class ([]) {

					/** @param list<int> $ids */
					public function __construct(array $ids)
					{
					}

				};
			}

		};
	}

}
