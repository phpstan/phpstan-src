<?php declare(strict_types = 1);

namespace Bug10714;

/**
 * @param array<string, string> $info
 */
function issueLayout(array $info, string $other): string
{
	return strtolower(
		($info['test'] ?? 'default') . '-' .
		$other ?? 'other'
	);
}

function operatorStartsTheLine(string $a): string
{
	return $a
		?? 'b';
}

function operatorEndsTheLine(string $a): string
{
	return $a ??
		'b';
}

function singleLine(string $a): string
{
	return $a ?? 'b';
}

function assignOperatorStartsTheLine(string $a): string
{
	$a
		??= 'b';

	return $a;
}

/**
 * @param array{k: string} $s
 */
function assignOperatorAfterMultiLineLeftSide(array $s): string
{
	$s[
		'k'
	] ??= 'b';

	return $s['k'];
}

/**
 * @param array{k: string|null} $s
 */
function unnecessaryCoalesceAfterMultiLineLeftSide(array $s): ?string
{
	return $s[
		'k'
	] ?? null;
}

class PropertyOnMultiLineLeftSide
{

	private string $p = '';

	public function get(): string
	{
		return $this
			->p ?? 'x';
	}

}

/**
 * @param array{k: string} $s
 */
function missingOffsetOnMultiLineLeftSide(array $s): string
{
	return $s[
		'missing'
	] ?? 'x';
}

class NullsafeOnMultiLineLeftSide
{

	public string $p = '';

	public function get(self $o): string
	{
		return $o
			?->p ?? 'x';
	}

}

function undefinedVariableInsideOffsetChain(): string
{
	return $undefined[
		'k'
	]['j'] ?? 'x';
}

function undefinedVariableUnderPropertyChain(): string
{
	return $undefinedObject
		->a
		->b ?? 'x';
}

class NullsafeNeverNullOnMultiLineLeftSide
{

	public ?string $p = null;

	public function named(self $o): string
	{
		return $o
			?->p ?? 'x';
	}

	public function dynamic(self $o, string $name): string
	{
		return $o
			?->{$name} ?? 'x';
	}

}

/**
 * @param array{k: string} $s
 */
function missingOffsetUnderOffsetChain(array $s): string
{
	return $s[
		'missing'
	]['j'] ?? 'x';
}

class InitializedPropertyOnMultiLineLeftSide
{

	private string $p;

	public function __construct()
	{
		$this->p = 'x';
	}

	public function get(): string
	{
		return $this
			->p ?? 'x';
	}

}

class PropertyChainOnMultiLineLeftSide
{

	public PropertyChainOnMultiLineLeftSide $a;

	public string $b = '';

	public function __construct()
	{
		$this->a = $this;
	}

	public function get(): string
	{
		return $this
			->a
			->b ?? 'x';
	}

}

class OffsetOnInitializedPropertyOnMultiLineLeftSide
{

	/** @var array{k: string} */
	private array $p;

	public function __construct()
	{
		$this->p = ['k' => 'x'];
	}

	public function get(): string
	{
		return $this
			->p['k'] ?? 'x';
	}

}

class OffsetOnPropertyChainOnMultiLineLeftSide
{

	public OffsetOnPropertyChainOnMultiLineLeftSide $a;

	/** @var array{k: string} */
	public array $b = ['k' => ''];

	public function __construct()
	{
		$this->a = $this;
	}

	public function get(): string
	{
		return $this
			->a
			->b['k'] ?? 'x';
	}

}
