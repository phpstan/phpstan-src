<?php declare(strict_types = 1);

namespace Bug3136;

interface TypeAorB {}

class TypeA implements TypeAorB {}

class TypeB implements TypeAorB {}

/** @template T of TypeAorB */
class Container {
	/** @var T */
	public $value;
	/** @param T $value */
	public function __construct(TypeAorB $value) { $this->value = $value; }
}

/**
 * @template T of TypeAorB
 * @param Container<T> $container
 */
function run(Container $container): void {
	var_dump($container->value);
}

$a = new Container(new TypeA);
$b = new Container(new TypeB);

run($a); // ok
run($b); // ok

foreach ([$a, $b] as $item){
	run($item); // error
}
