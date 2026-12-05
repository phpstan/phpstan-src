<?php

namespace DependentVariableCertaintyBranchGuards;

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertType;
use function PHPStan\Testing\assertVariableCertainty;

// a holder only one branch of a merge has survives with a guard only that branch satisfies
function (bool $b, bool $c): void {
	if ($b) {
		if ($c) {
			$foo = 'bla';
		}
	}

	if ($b && $c) {
		assertVariableCertainty(TrinaryLogic::createYes(), $foo);
		assertType('\'bla\'', $foo);
	}
};

// a holder keeps its own guard on an expression the branch guard is about, as the other branch can produce it too
function (bool $b, bool $c): void {
	if ($b) {
		$y = $c ? 1 : 2;
		if ($y === 2) {
			$foo = 'bla';
		}
	} else {
		$y = $c ? 2 : 3;
	}

	if ($y === 2) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
	}
};

// a holder with several guards matches when the scope already satisfies the guards the narrowing does not specify
function (bool $b, bool $c): void {
	if ($b) {
		if ($c) {
			$foo = 'bla';
		}
	}

	if ($b) {
		if ($c) {
			assertVariableCertainty(TrinaryLogic::createYes(), $foo);
		} else {
			assertVariableCertainty(TrinaryLogic::createNo(), $foo);
		}
	}

	if ($c) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
	}
};

// several holders for one expression match, some through guards only the scope satisfies
function (bool $b, bool $c): void {
	if ($b) {
		$d = true;
		if ($c) {
			$foo = 'bla';
		}
	} else {
		$d = false;
	}

	if ($b) {
		if ($c) {
			assertVariableCertainty(TrinaryLogic::createYes(), $foo);
		}
	}
};

// no single variable tells the branches of `$b && $c` apart, the other branch's holders rule out their combination
function (bool $b, bool $c): void {
	if ($b && $c) {
		$foo = 'bla';
	}

	if ($b) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
		if ($c) {
			assertVariableCertainty(TrinaryLogic::createYes(), $foo);
			assertType('\'bla\'', $foo);
		} else {
			assertVariableCertainty(TrinaryLogic::createNo(), $foo);
		}
	}
};

// the guard set also keeps the holders only that branch has
function (bool $b, bool $c, bool $d): void {
	if ($b && $c) {
		if ($d) {
			$foo = 'bla';
		}
	}

	if ($b && $c && $d) {
		assertVariableCertainty(TrinaryLogic::createYes(), $foo);
	}
};

// a holder of the other branch the branch does not contradict does not tell them apart
function (bool $b, bool $c): void {
	if ($b && $c) {
		$foo = 'bla';
	} elseif ($b) {
		$foo = 'ble';
	}

	if ($b) {
		assertVariableCertainty(TrinaryLogic::createYes(), $foo);
		assertType('\'bla\'|\'ble\'', $foo);
	}
};

// a variable only the other branch defines is undefined under the guard set
function (bool $b, bool $c): void {
	if ($b && $c) {
	} else {
		$foo = 'bla';
	}

	if ($b) {
		if ($c) {
			assertVariableCertainty(TrinaryLogic::createNo(), $foo);
		}
	}
};

// an other-branch holder whose consequent the branch agrees with does not tell the branches apart
function (bool $b, bool $c, bool $d): void {
	if ($d) {
		$b = true;
		$c = true;
		$foo = 'bla';
	} else {
		if ($b) {
			$c = true;
		}
	}

	if ($b && $c) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
	}
};

// an other-branch holder whose guards the branch does not satisfy does not tell the branches apart
function (bool $b, bool $c): void {
	if ($b && $c) {
		$foo = 'bla';
		if (rand(0, 1)) {
			$b = !$b;
		}
	}

	if ($c) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
	}
};

class Foo
{

	public ?int $p = null;

}

// an expression other than a variable that only the other branch tracks is not undefined under the guard set
function (bool $b, bool $c, Foo $o): void {
	if ($b && $c) {
	} elseif ($o->p === null) {
		return;
	}

	if ($o->p !== null) {
		if ($b && $c) {
			assertType('int', $o->p);
		}
	}
};

// the holders matched together combine as a meet: undefined wins over possibly undefined
function (bool $b, bool $c, bool $d): void {
	if ($b) {
		if ($c) {
			$foo = 'bla';
		}
	}
	if ($d) {
		$foo = 'ble';
	}
	if (!$b && !$c) {
		if (!$d) {
		}
	}

	if (!$d) {
		if (!$c) {
			if (!$b) {
				assertVariableCertainty(TrinaryLogic::createNo(), $foo);
			}
		}
	}
};

// a holder matched later does not define again a variable an earlier one made undefined
function (bool $b, bool $c, bool $d): void {
	if ($b) {
		if ($c) {
			$foo = 'bla';
		}
	}
	if ($d) {
		$foo = 'ble';
	}
	if (!$b && !$c) {
		if (!$d) {
		}
	}

	if (!$d) {
		if (!$b) {
			if (!$c) {
				assertVariableCertainty(TrinaryLogic::createNo(), $foo);
			}
		}
	}
};

// a holder matched by a later narrowing does not define again a variable an earlier one made undefined
function (bool $b, bool $c): void {
	if ($b) {
		$foo = 'bla';
	}
	if ($c) {
		if ($b) {
			$foo = 'ble';
		}
	}

	if (!$b) {
		if ($c) {
			assertVariableCertainty(TrinaryLogic::createNo(), $foo);
		}
	}
};

// a holder only one branch has joins the other branch's state of its target
function (bool $b, bool $d): void {
	if ($b) {
		$foo = 'bla';
	}
	if ($d) {
		$foo = 'ble';
	}

	if ($b) {
		assertVariableCertainty(TrinaryLogic::createYes(), $foo);
		assertType('\'bla\'|\'ble\'', $foo);
	} else {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
		assertType('\'ble\'', $foo);
	}
};

// a variable the other branch does not define keeps a holder that it is undefined
function (bool $b, bool $c): void {
	if ($b) {
		$foo = 'bla';
	}
	if ($c) {
		unset($foo);
	}

	if (!$b) {
		assertVariableCertainty(TrinaryLogic::createNo(), $foo);
	}
};

// a variable the other branch does not define makes a holder's consequent possibly undefined
function (bool $b, bool $c): void {
	if ($b) {
		$foo = 'bla';
	} else {
		$foo = 'ble';
	}
	if ($c) {
		unset($foo);
	}

	if ($b) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $foo);
		assertType('\'bla\'', $foo);
	}
};

// an expression other than a variable the other branch does not track is unknown there, not undefined
function (bool $b, bool $c, Foo $o): void {
	if ($c) {
		if ($b) {
			$o->p = 1;
		} else {
			$o->p = 2;
		}
	}

	if ($b) {
		assertType('int|null', $o->p);
	}
};

// a holder keeps getting guards as it survives enclosing merges, up to a limit
function (bool $a, bool $b, bool $c, bool $d, bool $e): void {
	if ($a) {
		if ($b) {
			if ($c) {
				if ($d) {
					$foo = 'bla';
				}
			}
		}
	}

	if ($a && $b && $c && $d) {
		assertVariableCertainty(TrinaryLogic::createYes(), $foo);
	}

	if ($a) {
		if ($b) {
			if ($c) {
				if ($d) {
					if ($e) {
						$bar = 'bla';
					}
				}
			}
		}
	}

	if ($a && $b && $c && $d && $e) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $bar);
	}
};

// a guard on a variable the other branch does not define cannot hold on its paths
function (bool $a, bool $b): void {
	if ($a) {
		if ($b) {
			$x = 1;
			$y = 'one';
		} else {
			$x = 2;
			$y = 'two';
		}
	} else {
		$y = 'other';
	}

	if (isset($x) && $x === 1) {
		assertType("'one'", $y);
	}
};

class Baz
{

	public ?int $p = null;

}

// any other expression the other branch does not track may still have the guarded type there
function (Baz $o, bool $a): void {
	if ($a) {
		if ($o->p !== null) {
			$x = 1;
		}
	}

	if ($o->p !== null) {
		assertVariableCertainty(TrinaryLogic::createMaybe(), $x);
	}
};
