<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug10897;

use Generator;
use Iterator;
use IteratorAggregate;
use function PHPStan\Testing\assertType;

/**
 * @template Tk
 * @template Tv
 *
 * @param Generator<Tk, Tv, mixed, mixed> $generator
 *
 * @return iterable<Tk, Tv>
 */
function rewindable(Generator $generator): iterable
{
	// ignore
    return new Iterator($generator);
}

class ToString {
	public function toString(){return '';}
	
}
/** @implements IteratorAggregate<string> */
final class Foo implements IteratorAggregate
{
    /** @param iterable<ToString> $commands */
    private function __construct(private iterable $commands)
    {
    }

    /** @return Generator<int, string> */
    public function getIterator(): Generator
    {
		assertType('iterable<Bug10897\\ToString>', $this->commands);
        $commands = $this->commands instanceof Generator ? rewindable($this->commands) : $this->commands;
		assertType('iterable<Bug10897\\ToString>', $commands);

        foreach ($commands as $command) {
            yield $command->toString();
        }
    }
}
