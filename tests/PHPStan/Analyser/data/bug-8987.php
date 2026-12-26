<?php declare(strict_types = 1);

namespace Bug8987;

use function PHPStan\Testing\assertType;

class Foo {
	private bool $condition;
	
	public function __construct() {
		$this->fOne();
	}
	
	private function fOne(): void {
		$array = [1,2,3];
		
		$this->condition = false;
		

		
		foreach($array as $num) {
			$this->fTwo($num);
		}
		
		assertType('bool', $this->condition);
		if(!$this->condition) {
			// do something
		} 
	}
	
	private function fTwo (int $num): void {
		if (!$this->condition && $num >= 2) { 
			$this->condition = true;
		}
	}
}
