<?php

namespace TypeArgumentMixed;

/** @template T */
class Promise {}

/** @template T */
interface Queue {}

/**
 * @template T
 * @implements Queue<T>
 */
class ListQueue implements Queue {}

/**
 * @template T
 * @implements Queue<Promise<T>>
 */
class PromiseQueue implements Queue {}

/** @implements Queue<mixed> */
class MixedQueue implements Queue {}

/** @param Queue<Promise<mixed>> $promises */
function settle($promises) {}

/** @param Queue<covariant Promise<mixed>> $promises */
function settleAny($promises) {}

/** @param Queue<contravariant Promise<int>> $promises */
function enqueue($promises) {}

/** @param Queue<int>|null $numbers */
function sum($numbers) {}

/** @param Queue<mixed> $values */
function show($values) {}

/** @param \Traversable<string, int> $numbers */
function total($numbers) {}

/** @param callable(Queue<int>): void $worker */
function work($worker) {}

/**
 * @template T = mixed
 * @template TQueue of Queue<int>
 * @param PromiseQueue<mixed> $promises
 * @param Queue<Promise<mixed>> $queueOfPromises
 * @param Queue<T> $values
 * @param \Traversable<string, mixed> $traversable
 * @param callable(TQueue): void $worker
 */
function testGenerics($promises, PromiseQueue $untypedPromises, $queueOfPromises, MixedQueue $mixed, ListQueue $untyped, $values, $traversable, $worker)
{
	settle($promises);
	settle($untypedPromises);
	settleAny($queueOfPromises);
	enqueue($promises);
	sum($mixed);
	sum($untyped);
	show($values);
	total($traversable);
	work($worker);
}
