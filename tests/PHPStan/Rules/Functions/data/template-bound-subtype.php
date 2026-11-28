<?php declare(strict_types = 1);

namespace TemplateBoundSubtype;

interface Animal {}
class Dog implements Animal {}

/**
 * @template T
 * @template U of T
 * @param U $u
 * @return T
 */
function upcast($u) { return $u; }

/**
 * @template T
 * @template U of T
 * @template V of U
 * @param V $v
 * @return T
 */
function upcastTwoLevels($v) { return $v; }

/**
 * @template T of Animal
 * @template U of T
 * @param U $u
 * @return T
 */
function upcastBounded($u) { return $u; }

/**
 * @template T
 * @template U of T
 * @param T $t
 * @return U
 */
function downcast($t) { return $t; }

/**
 * @template T
 * @template U of T
 * @param U $u
 * @return T|null
 */
function upcastIntoUnion($u) { return $u; }

/**
 * @template T
 * @template U of T|int
 * @param U $u
 * @return T
 */
function boundWiderThanTarget($u) { return $u; }

/**
 * @template T
 * @template U of T
 * @param U $u
 * @return list<T>
 */
function upcastWrapped($u) { return [$u]; }

/**
 * @template T of Animal
 * @param T $t
 * @return Animal
 */
function toBound($t) { return $t; }
