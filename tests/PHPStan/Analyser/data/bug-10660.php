<?php

namespace Bug10660;

class Flags1
{
    public const A = 1;
}

class Flags2
{
    public const A = 1;
    public const B = 2;
}

class Flags3
{
    public const A = 1;
    public const B = 4;
}

interface MyInterface
{
    /**
     * @template TFlags1 of int-mask-of<Flags1::*>
     * @template TFlags2 of int-mask-of<Flags2::*>
     * @template TFlags3 of int-mask-of<Flags3::*>
     *
     * @param TFlags1 $flags1
     * @param TFlags2 $flags2
     * @param TFlags3 $flags3
     */
    public function doSomething(int $flags1, int $flags2, int $flags3): void;
}
