<?php

namespace App;

trait JobDataTrait
{

	public function getStats()
	{
		return [
			0 => ['max' => -INF],
			2 => 'total',
		];
	}

}

final class JobData
{

	use JobDataTrait;

}
