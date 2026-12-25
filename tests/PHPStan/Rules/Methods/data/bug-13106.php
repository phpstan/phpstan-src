<?php // lint >= 8.1

namespace Bug13106;

/**
 * @template-covariant T
 */
class C
{
    /**
     * @param T $v
     */
    function __construct(public readonly mixed $v)
    {
    }

    /**
     * @template U of T
     * @param U $v
     * @return C<T>
     */
    function f($v): C
    {
        return new C($v);
    }
}
