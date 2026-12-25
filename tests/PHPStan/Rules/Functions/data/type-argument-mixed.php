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

/** @implements \IteratorAggregate<mixed, mixed> */
abstract class MixedCollection implements \IteratorAggregate {}

/** @implements \IteratorAggregate<int, int> */
abstract class NumberGenerator implements \IteratorAggregate
{
	abstract function getIterator(): \Generator;
}

/** @implements \IteratorAggregate<int, mixed> */
abstract class NumberIterator implements \IteratorAggregate
{
	/** @return \ArrayIterator<int, int> */
	abstract function getIterator(): \ArrayIterator;
}

/**
 * @template T
 * @implements \IteratorAggregate<int, array<T>>
 */
abstract class BatchCollection implements \IteratorAggregate {}

/** @param iterable<int> $numbers */
function average($numbers) {}

/** @param iterable<array<int>> $batches */
function averageAll($batches) {}

/** @param iterable<int, mixed> $list */
function index($list) {}

/** @param iterable<Queue<Promise<mixed>>> $queues */
function settleAll($queues) {}

/** @param array<PromiseQueue<mixed>> $queues */
function testIterables(MixedCollection $mixed, NumberGenerator $generator, NumberIterator $iterator, \SplFixedArray $untypedArray, \SplStack $untypedStack, BatchCollection $untypedBatches, $queues)
{
	average($mixed);
	index($mixed);
	average($generator);
	average($iterator);
	average($untypedArray);
	average([$untypedStack->pop()]);
	averageAll($untypedBatches);
	settleAll($queues);
}
