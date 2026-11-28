<?php

namespace TemplateCircularBound;

/**
 * @template T of T
 * @param T $t
 */
function selfCycle($t): void {}

/**
 * @template A of B
 * @template B of A
 * @param A $a
 * @param B $b
 */
function twoCycle($a, $b): void {}

/**
 * @template A of B
 * @template B of C
 * @template C of A
 * @param A $a
 * @param B $b
 * @param C $c
 */
function threeCycle($a, $b, $c): void {}

/**
 * @template A of B|int
 * @template B of A|string
 * @param A $a
 * @param B $b
 */
function unionCycle($a, $b): void {}

/**
 * @template A of B&\Countable
 * @template B of ?A
 * @param A $a
 * @param B $b
 */
function intersectionAndNullableCycle($a, $b): void {}

/**
 * @template A of B
 * @template B of int
 * @template C of D
 * @template D of C
 * @param A $a
 * @param C $c
 * @param D $d
 */
function onlySomeOnCycle($a, $c, $d): void {}

/**
 * @template T = U
 * @template U = T
 * @param T $t
 * @param U $u
 */
function defaultCycle($t, $u): void {}

/**
 * @template T of int
 * @template U of int = T
 * @param T $t
 * @param U $u
 */
function defaultReferencingBoundIsFine($t, $u): void {}
