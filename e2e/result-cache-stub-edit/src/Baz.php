<?php

namespace ResultCacheE2EStubEdit;

class Baz
{

	/** @return mixed */
	public function get()
	{
		return 1;
	}

	public function run(): int
	{
		return $this->helper();
	}

	/** @return mixed */
	private function helper()
	{
		return 1;
	}

}
