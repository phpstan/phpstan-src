<?php // lint >= 8.2

declare(strict_types = 1);

namespace Bug11587;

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
 *
 * @param class-string<Message<TResult>> $message
 * @param callable(Message<TResult>): TResult $handler
 */
function registerHandler(string $message, callable $handler): void {}

registerHandler(
	GetSmth::class,
	static fn (Message $message) => 'shold complain',
);

