<?php declare(strict_types = 1);

namespace GenericTypeAliasRecursion;

/**
 * @phpstan-type Growing<T> array<Growing<list<T>>>
 * @phpstan-type Swapped<A, B> array{A, list<Swapped<B, A>>}
 * @phpstan-type Circular<T> Circular<T>|int
 * @phpstan-type Fine<T> array{T, list<Fine<T>>}
 * @phpstan-type Node<T> array{value: T, next: Link<list<T>>}
 * @phpstan-type Link<T> Node<T>|null
 * @phpstan-type FineNode<T> array{value: T, next: FineLink<T>}
 * @phpstan-type FineLink<U> FineNode<U>|null
 * @phpstan-type Entry<T> array{value: T, pair: PairOf<T, int>}
 * @phpstan-type PairOf<A, B> array{A, B, list<Entry<A>>}
 * @phpstan-type GrowingThroughFixed<T> array{T, list<GrowingThroughFixed<array{T, int}>>}
 */
class Foo
{

}
