<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug12448Consumer;

interface AI {}
interface BI {}
interface CI {}

/**
 * @template-contravariant A
 */
interface Consumer
{
	/**
	 * @param A $value
	 */
	public function consume(mixed $value): void;
}

/**
 * @return Consumer<AI>
 */
function getConsumerAI(): Consumer { throw new \RuntimeException(); }

/**
 * @return Consumer<BI>
 */
function getConsumerBI(): Consumer { throw new \RuntimeException(); }

foreach ([getConsumerAI(), getConsumerBI()] as $consumer) {
	// Possible value
	$consumer->consume(new class implements AI, BI {});

	// Also possible value
	$consumer->consume(new class implements AI, BI, CI {});

	// Must be impossible
	$consumer->consume(new class implements AI {});

	// Must be impossible too
	$consumer->consume(new class implements BI {});

	// Obviously impossible
	$consumer->consume(new class implements CI {});
}

