<?php declare(strict_types = 1);

namespace Bug15958;

class Foo
{

	public function doFoo(): void
	{
		$tabs = [];
		$tabs['x']['icon'] = 'i';
		$tabs['x']['label'] = 'l';
		$tabs['y']['sub']['deep'] = 1;
	}

	public function doBar(): void
	{
		$s = 'a';
		$s['x']['y'] = 1;
	}

}
