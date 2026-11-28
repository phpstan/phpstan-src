<?php

namespace TemplateDefaultForwardReference;

/**
 * @template T = U
 * @template U = int
 */
class Forward
{
}

/**
 * @template A
 * @template B = A
 * @template C = array<B, A>
 */
class Backward
{
}

/**
 * @template A = list<C>|D
 * @template B = A
 * @template C = int
 * @template D = string
 */
class TwoLater
{
}

/**
 * @template T = U
 * @template U = T
 */
class Cycle
{
}

/**
 * @template T of int = U
 * @template U of int = 5
 * @param T $t
 * @param U $u
 */
function forward($t, $u): void
{
}

/**
 * @template T of int
 * @template U of int = T
 * @param T $t
 * @param U $u
 */
function backward($t, $u): void
{
}
