<?php declare(strict_types = 1);

namespace App;

final class Uses
{

	/** @return mixed */
	public function parts(string $csv)
	{
		// removed in PHP 7.0, still in the function signature map
		return \split(',', $csv);
	}

}
