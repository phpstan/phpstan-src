<?php // lint >= 8.1

declare(strict_types = 1);

namespace ContainerDependencies;

use ArrayAccess, Countable as Cnt;
use Foo\{Bar, Baz\Lorem as Ipsum, };
use function strlen;
use const PHP_INT_MAX;
use \IteratorAggregate;

/** use Commented; */
#[\Attribute(\Attribute::TARGET_CLASS)]
final
class Plain implements Cnt
{

	use Used;

	public const USE = 1;

	/** @var int */
	public int|string|null $property = 1;

	/** Doc */
	public function count(self $a = new self(), int $b = self::USE, ?Ipsum ...$c): int
	{
		return strlen('{');
	}

}

use Later\Import;

interface Second extends ArrayAccess
{

	public function doFoo(Import $import, int $max = PHP_INT_MAX): static;

}

trait Used
{

	public ?Bar $bar = null;

}

enum Suit: string
{

	case Spades = 's';

}

function doFoo(Suit $suit = Suit::Spades): ?Bar
{
	return null;
}
