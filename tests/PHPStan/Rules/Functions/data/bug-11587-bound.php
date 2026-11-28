<?php // lint >= 8.2

declare(strict_types = 1);

namespace Bug11587Bound;

/**
 * @template TResult
 */
interface Message {}

/**
 * @implements Message<int>
 */
final readonly class GetSmth implements Message {}

/**
 * @template TResult
 * @template TMessage of Message<TResult>
 * @param class-string<TMessage> $message
 * @param callable(TMessage): TResult $handler
 */
function registerHandler(string $message, callable $handler): void {}

registerHandler(
	GetSmth::class,
	static fn (GetSmth $message) => 'shold complain',
);

