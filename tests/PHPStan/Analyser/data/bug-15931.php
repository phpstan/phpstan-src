<?php // lint >= 8.0

namespace Bug15931;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

/**
 * @property-read mixed $file
 * @property-read mixed $parent
 */
class Order
{

	/** @var mixed */
	public static $default;

	/** @var array<string, mixed> */
	public $options = [];

	public function __get(string $name): mixed
	{
		return null;
	}

	/** @return mixed */
	public function getFile()
	{
		return null;
	}

	/** @phpstan-assert-if-true !null $this->getFile() */
	public function hasFile(): bool
	{
		return true;
	}

	/** @phpstan-assert-if-true !null $this->file */
	public function hasFileProperty(): bool
	{
		return true;
	}

}

function check(Order $order): void
{
	assertType('string|null', $order->file);

	if (is_string($order->file)) {
		assertType('string', $order->file);
	}

	if ($order->file !== null) {
		assertType('string', $order->file);
		assertNativeType('string', $order->file);
	} else {
		assertType('null', $order->file);
	}

	if ($order->file) {
		assertType('non-falsy-string', $order->file);
	} else {
		assertType("''|'0'|null", $order->file);
	}

	if (isset($order->file)) {
		assertType('string', $order->file);
	}
}

function unknownToReflection(Order $order): void
{
	if ($order->unknown !== null) {
		assertType('string', $order->unknown);
	}

	if ($order->unknown) {
		assertType('non-falsy-string', $order->unknown);
	}
}

function otherExpressions(Order $order, ?Order $nullable): void
{
	if (Order::$default !== null) {
		assertType('string', Order::$default);
	}

	if ($order->options['file'] !== null) {
		assertType('string', $order->options['file']);
	}

	if ($order->getFile() !== null) {
		assertType('string', $order->getFile());
	}

	if ($order->hasFile()) {
		assertType('string', $order->getFile());
	}

	if ($order->hasFileProperty()) {
		assertType('string', $order->file);
	}

	if ($nullable?->file !== null) {
		assertType('string', $nullable->file);
		assertType('string', $nullable?->file);
	}
}

function chain(Order $order, ?Order $nullable): void
{
	if ($nullable !== null && $nullable->file !== null) {
		assertType('string', $nullable->file);
		assertNativeType('string', $nullable->file);
	}

	if ($order->parent !== null && $order->parent->file !== null) {
		assertType('Bug15931\Order', $order->parent);
		assertType('string', $order->parent->file);
		assertNativeType('string', $order->parent->file);
	}

	if ($nullable !== null && $nullable->parent !== null && $nullable->parent->file !== null) {
		assertType('Bug15931\Order', $nullable);
		assertType('string', $nullable->parent->file);
		assertNativeType('string', $nullable->parent->file);
	}
}

/** @param array{x: int|null, kind: 'a', value: string|null}|array{x: int|null, kind: 'b', value: float|null} $row */
function typeDerivedFromNarrowedVariable(array $row): void
{
	if (($row['x'] !== null && $row['kind'] === 'a' && $row['value'] !== null) === true) {
		assertType('string', $row['value']);
	}
}
