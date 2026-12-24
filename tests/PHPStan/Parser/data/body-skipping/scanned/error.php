<?php

namespace BodiesOutsideOfAnalysis;

class WithInvalidName
{

	public function doFoo(): void
	{
		new namespace\self();
	}

}
