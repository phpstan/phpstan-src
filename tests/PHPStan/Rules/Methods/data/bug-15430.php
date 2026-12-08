<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15430Rule;

/** @template T */
final class Box
{
	/** @param T $value */
	public function __construct(private mixed $value)
	{
	}

	/** @return T */
	public function get(): mixed
	{
		return $this->value;
	}

	/** @param T $value */
	public function set(mixed $value): void
	{
		$this->value = $value;
	}
}

/** @param callable(): void $callback */
function repeat(int $times, callable $callback): void
{
	for ($i = 0; $i < $times; $i++) {
		$callback();
	}
}

function test(): void
{
	$count = new Box(0);

	repeat(5, function () use ($count): void {
		$count->set($count->get() + 1);
	});

	if ($count->get() === 5) {
		echo 'reached at runtime';
	}
}

function loop(): void
{
	$count = new Box(0);
	for ($i = 0; $i < 5; $i++) {
		$count->set($count->get() + 1);
	}
}

/** @template T */
final class Coll
{
	/** @param list<T> $items */
	public function __construct(private array $items = [])
	{
	}

	/** @param T ...$values */
	public function push(...$values): void
	{
		foreach ($values as $value) {
			$this->items[] = $value;
		}
	}

	/** @return list<T> */
	public function all(): array
	{
		return $this->items;
	}
}

final class Drafts
{
	/** @param list<array{sha: string, committedAt: string}> $commits */
	public function draft(array $commits): void
	{
	}
}

/** @return array{commits: list<array{sha: string, committedAt: string}>, olderBefore: string|null} */
function changelog(?string $before): array
{
	return ['commits' => [], 'olderBefore' => $before];
}

function pushedInLoop(Drafts $drafts): void
{
	$commits = new Coll();
	$before = null;
	do {
		$changelog = changelog($before);
		$commits->push(...$changelog['commits']);
		$before = $changelog['olderBefore'];
	} while ($before !== null);

	$drafts->draft($commits->all());
}
