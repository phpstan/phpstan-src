<?php // lint >= 8.0

namespace FunctionTypeAliases;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type BlockAttributes array{language: string, wrapLines: bool}
 * @param BlockAttributes $attributes
 */
function render_block(array $attributes, mixed $value): void
{
	assertType('array{language: string, wrapLines: bool}', $attributes);

	/** @var BlockAttributes $value */
	assertType('array{language: string, wrapLines: bool}', $value);

	$f = function (mixed $inClosure): void {
		/** @var BlockAttributes $inClosure */
		assertType('array{language: string, wrapLines: bool}', $inClosure);
	};
}

/**
 * @param BlockAttributes $attributes
 */
function after_render_block($attributes): void
{
	assertType('FunctionTypeAliases\BlockAttributes', $attributes);
}

/**
 * @template T of object
 * @phpstan-type Source array{source: T}
 * @phpstan-type Shared string
 */
class Src
{
}

/**
 * @phpstan-import-type Source from Src
 * @phpstan-import-type Source from Src as Renamed
 * @param Source $a
 * @param Renamed $b
 */
function imports($a, $b): void
{
	assertType('array{source: object}', $a);
	assertType('array{source: object}', $b);
}

/**
 * @template T of int
 * @phpstan-type Box array{T}
 * @phpstan-type Pair<A, B = A> array{A, B}
 * @template V of Box = Box
 * @param Box $box
 * @param Pair<T> $pair
 * @param V $v
 * @return V
 */
function templates(int $t, $box, $pair, $v)
{
	assertType('array{T of int (function FunctionTypeAliases\templates(), argument)}', $box);
	assertType('array{T of int (function FunctionTypeAliases\templates(), argument), T of int (function FunctionTypeAliases\templates(), argument)}', $pair);
	assertType('V of array{T of int (function FunctionTypeAliases\templates(), argument)} = array{T of int (function FunctionTypeAliases\templates(), argument)} (function FunctionTypeAliases\templates(), argument)', $v);

	return $v;
}

function (): void {
	assertType('array{1}', templates(1, [1], [1, 1], [1]));
};

/**
 * @template T of object
 * @phpstan-type ClassAlias array{class: T}
 * @phpstan-type Shared int
 */
class Foo
{

	/**
	 * @phpstan-type MethodAlias array{T, ClassAlias}
	 * @phpstan-type Tree array{value: int, children: list<Tree>}
	 * @phpstan-type Shared float
	 * @phpstan-import-type Source from Src
	 * @template U of MethodAlias
	 * @param MethodAlias $m
	 * @param Tree $tree
	 * @param U $u
	 * @param Shared $shared
	 * @param Source $source
	 */
	public function doFoo($m, $tree, $u, $shared, $source): void
	{
		assertType('array{T of object (class FunctionTypeAliases\Foo, argument), array{class: T of object (class FunctionTypeAliases\Foo, argument)}}', $m);
		assertType('array{value: int, children: list<Tree>}', $tree);
		assertType('U of array{T of object (class FunctionTypeAliases\Foo, argument), array{class: T of object (class FunctionTypeAliases\Foo, argument)}} (method FunctionTypeAliases\Foo::doFoo(), argument)', $u);
		assertType('float', $shared);
		assertType('array{source: object}', $source);

		$withPhpDoc = new
		/**
		 * @phpstan-type AnonAlias string
		 * @phpstan-type Shared bool
		 */
		class {

			/**
			 * @param AnonAlias $a
			 * @param MethodAlias $m
			 * @param Shared $shared
			 */
			public function doBar($a, $m, $shared): void
			{
				assertType('string', $a);
				assertType('array{T of object (class FunctionTypeAliases\Foo, argument), array{class: T of object (class FunctionTypeAliases\Foo, argument)}}', $m);
				assertType('bool', $shared);
			}

		};

		$withoutPhpDoc = new class {

			/**
			 * @param MethodAlias $m
			 * @param Shared $shared
			 */
			public function doBar($m, $shared): void
			{
				assertType('array{T of object (class FunctionTypeAliases\Foo, argument), array{class: T of object (class FunctionTypeAliases\Foo, argument)}}', $m);
				assertType('float', $shared);
			}

		};
	}

	/**
	 * @param MethodAlias $m
	 * @param Shared $shared
	 */
	public function afterDoFoo($m, $shared): void
	{
		assertType('FunctionTypeAliases\MethodAlias', $m);
		assertType('int', $shared);
	}

}

trait FooTrait
{

	/**
	 * @phpstan-type TraitMethodAlias array{int}
	 * @param TraitMethodAlias $a
	 */
	public function doFoo($a, mixed $b): void
	{
		assertType('array{int}', $a);

		/** @var TraitMethodAlias $b */
		assertType('array{int}', $b);
	}

}

class UsesFooTrait
{

	use FooTrait;

}
