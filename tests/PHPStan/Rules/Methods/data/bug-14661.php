<?php // lint >= 8.0

declare(strict_types=1);

namespace Bug14661;

class A
{
    public function mixedOrder(
        ?string $other = null,
        ?string $target = null,
    ): void {}

    public function sameOrder(
        ?string $other = null,
        ?string $target = null,
    ): void {}
}

class B
{
    public function mixedOrder(
        ?string $target = null,
        ?string $other = null,
    ): void {}

    public function sameOrder(
        ?string $other = null,
        ?string $target = null,
    ): void {}
}

function mixedOrder(A|B $obj): void
{
    $obj->mixedOrder(target: 'value');
}

function sameOrder(A|B $obj): void
{
    $obj->sameOrder(target: 'value');
}

$a = new A();
$b = new B();
mixedOrder($a);
mixedOrder($b);
sameOrder($a);
sameOrder($b);
$a->mixedOrder(target: 'value');
$b->mixedOrder(target: 'value');

