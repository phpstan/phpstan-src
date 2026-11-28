<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug9157;

use InvalidArgumentException;

/**
 * @template-covariant T
 */
class Collection
{
    /**
     * @param list<T> $items
     */
    public function __construct(
		private array $items = [],
	) {
    }

    /**
     * @template TValue of T
     * @param TValue $value
     * @return self<T>
     */
    public function replaceKey(int $key, mixed $value): self
    {
        if (! array_key_exists($key, $this->items)) {
            throw new InvalidArgumentException('Key "'.$key.'" does not exist.');
        }

        $items = $this->items;
        $items[$key] = $value;

        return new Collection($items);
    }
}
