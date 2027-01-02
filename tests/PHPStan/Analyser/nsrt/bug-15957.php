<?php // lint >= 8.2

declare(strict_types=1);

namespace Bug15957;

use function PHPStan\Testing\assertType;

interface Metadata
{
}

final readonly class MetadataCollection
{
	/** @var list<Metadata> */
	private array $metadata;

	/** @param list<Metadata> $metadata */
	public function __construct(array $metadata)
	{
		$this->metadata = $metadata;
	}

	/** @return list<Metadata> */
	public function asArray(): array
	{
		return $this->metadata;
	}

	public function count(): int
	{
		return count($this->metadata);
	}

	/**
	 * @phpstan-assert-if-true 0 $this->count()
	 * @phpstan-assert-if-true array{} $this->asArray()
	 */
	public function isEmpty(): bool
	{
		return $this->count() === 0;
	}
}

function reproduce(MetadataCollection $metadata): Metadata
{
	if ($metadata->isEmpty()) {
		throw new \RuntimeException('Empty collection');
	}

	$array = $metadata->asArray();
	assertType('non-empty-list<Bug15957\Metadata>', $array);

	return $array[0];
}