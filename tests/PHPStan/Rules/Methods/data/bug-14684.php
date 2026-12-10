<?php

namespace Bug14684;

class X {
	static public function publicFoo():void {}

	final static private function privateFoo():void {}
}

/** @param class-string<X> $row */
function testClassString(string $row): void
{
	if (method_exists($row, 'publicFoo')) {
		$row::publicFoo();
	}

	if (method_exists($row, 'privateFoo')) {
		$row::privateFoo();
	}
}
