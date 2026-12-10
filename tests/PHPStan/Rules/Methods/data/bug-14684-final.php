<?php

namespace Bug14684Final;

class X {
	static public function publicFoo():void {}

	static private function privateFoo():void {}
}

final class SubX extends X {
	static private function privateFoo():void {}	
}

/** @param class-string<SubX> $row */
function testClassString(string $row): void
{
	if (method_exists($row, 'publicFoo')) {
		$row::publicFoo();
	}

	if (method_exists($row, 'privateFoo')) {
		$row::privateFoo();
	}
}
