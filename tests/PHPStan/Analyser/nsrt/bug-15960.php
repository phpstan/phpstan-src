<?php // lint >= 8.3

declare(strict_types = 1);

namespace Bug15960;

use function PHPStan\Testing\assertType;

final class Job
{
	public function __construct(public bool $done) {}

	public function isDone(): bool
	{
		return $this->done;
	}
}

interface Queue
{
	/** @phpstan-impure */
	public function next(): Job;

	/**
	 * @phpstan-impure
	 * @return array{ok: bool, value: int}
	 */
	public function poll(): array;
}

function run(Queue $queue): void
{
	if (!$queue->next()->done) {
		assertType('bool', $queue->next()->done);
		if ($queue->next()->done) {
			echo 'second job done';
		}
	}

	if (!$queue->next()->isDone()) {
		assertType('bool', $queue->next()->isDone());
		if ($queue->next()->isDone()) {
			echo 'second job done';
		}
	}

	if ($queue->poll()['ok'] === false) {
		assertType('bool', $queue->poll()['ok']);
		if ($queue->poll()['ok'] === true) {
			echo 'retried';
		}
	}

	if ($queue->poll()['value'] === 0) {
		assertType('int', $queue->poll()['value']);
		if ($queue->poll()['value'] === 1) {
			echo 'retried';
		}
	}

	if (gc_status()['running']) {
		assertType('bool', gc_status()['running']);
		if (!gc_status()['running']) {
			echo 'finished';
		}
	}
}

function rememberedReceiver(Queue $queue): void
{
	$job = $queue->next();
	if (!$job->done) {
		assertType('false', $job->done);
	}
	if (!$job->isDone()) {
		assertType('false', $job->isDone());
	}

	$poll = $queue->poll();
	if ($poll['ok'] === false) {
		assertType('false', $poll['ok']);
	}
}

final class Flag
{

	public bool $on = false;

	public function __construct(public Flag $next)
	{
	}

}

function nullsafeReceiver(?Flag $flag): void
{
	if ($flag?->next->on) {
		assertType('Bug15960\Flag', $flag);
	}

	// null !== false, so the chain may have short-circuited
	if ($flag?->next->on !== false) {
		assertType('Bug15960\Flag|null', $flag);
	}
}
