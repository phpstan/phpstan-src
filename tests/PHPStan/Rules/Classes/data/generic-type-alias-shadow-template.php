<?php declare(strict_types = 1);

namespace GenericTypeAliasShadowTemplate;

/**
 * @template T
 * @template U of int
 * @phpstan-type Shadows<T> array{T}
 * @phpstan-type ShadowsBounded<V, U> array{V, U}
 * @phpstan-type Fine<V> array{T, V}
 * @phpstan-type NotGeneric array{T}
 */
class Foo
{

}

/**
 * @template T
 * @phpstan-type Shadows<T> array{T}
 */
trait FooTrait
{

}

/**
 * @phpstan-type NoClassTemplates<T> array{T}
 */
class Bar
{

}
