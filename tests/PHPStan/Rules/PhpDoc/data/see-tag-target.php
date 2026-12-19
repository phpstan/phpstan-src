<?php // lint >= 8.1

namespace SeeTagTarget;

use SeeTagTarget\Sub\Imported;
use SeeTagTarget\Sub\Imported as ImportedAlias;
use SeeTagTarget\Sub\Unknown;
use SeeTagTarget\Sub\NotThere as DateTimeInterface;
use function SeeTagTarget\Sub\importedFunction;
use function strlen as len;
use function SeeTagTarget\Sub\{groupedFunction, importedFunction as aliasedFunction};
use SeeTagTarget\Sub\{function mixedGroupFunction};

const SOME_CONST = 1;

function existingFunction(): void
{
}

/**
 * @see existingFunction()
 * @see missingFunction()
 * @see Foo::bar()
 * @see Foo::missing()
 * @see https://example.com/docs
 * @see the documentation
 */
function documentedFunction(): void
{
}

/**
 * Valid references.
 *
 * @see Foo
 * @see \SeeTagTarget\Foo
 * @see Imported
 * @see ImportedAlias
 * @see Sub\Imported
 * @see \DateTimeImmutable
 * @see Foo::bar()
 * @see Foo::$prop
 * @see Foo::$staticProp
 * @see Foo::CONSTANT
 * @see Foo::bar
 * @see Foo::CONSTANT
 * @see Foo::class
 * @see Suit::Hearts
 * @see self::baz()
 * @see static::baz()
 * @see baz()
 * @see existingFunction()
 * @see \SeeTagTarget\existingFunction()
 * @see strlen()
 * @see SOME_CONST
 * @see PHP_EOL
 * @see Foo.
 * @see https://example.com/Foo::bar()
 * @see http://example.com
 * @see mailto:someone@example.com
 * @see src/Foo.php
 * @see Foo.php
 * @see README
 * @see the documentation below
 * @see above
 * @see Foo<int>
 * @see {@see Foo} and {@see Foo::bar()}
 * @see Section 3 of the manual
 * @see iPhone
 * @see eBay listing
 * @see Symfony documentation
 * @see PHPUnit
 * @see Missing
 * @see importedFunction()
 * @see groupedFunction()
 * @see aliasedFunction()
 * @see mixedGroupFunction()
 * @see \SeeTagTarget
 * @see \SeeTagTarget\Sub
 * @see SOME_CONST
 * @see len()
 * @see eval()
 * @see isset()
 * @see Array
 * @see namespace\Foo
 * @see namespace\Foo::bar()
 * @see {@see
 *     Foo::bar()}
 *
 * ```php
 * // @see MissingInExample
 * ```
 *
 * <CODE>
 * @see MissingInCode
 * </CODE>
 *
 * @deprecated use {@see Foo::bar()} instead
 */
class Valid
{

	public function baz(): void
	{
	}

}

/**
 * Invalid references.
 *
 * @see \Missing\Fully\Qualified
 * @see Imported\Nested
 * @see Foo::missing()
 * @see Foo::$missing
 * @see Foo::MISSING
 * @see Foo::nothing
 * @see Suit::Spades
 * @see self::missing()
 * @see missingMethod()
 * @see missingSymbol
 * @see Missing::bar()
 * @see MissingClass
 * @see Unknown
 * @see namespace\Missing
 * @see {@see
 *     Foo::missingMultiline()}
 * @see DateTimeImmutable::modify()
 * @see SeeTagTarget\Foo
 * @see MISSING_CONST
 * @see DateTimeInterface::format()
 * @see Sub\missingFunction()
 * @deprecated use {@see Integration\Missing} instead
 */
class Invalid
{

	/**
	 * @see self::nothere()
	 * @see Foo::bar()
	 */
	public const CONSTANT = 1;

	/**
	 * @see self::nothere()
	 * @see Foo::bar()
	 */
	public int $prop = 1;

	/**
	 * @param int $promoted {@see self::nothere()}
	 */
	public function __construct(
		/** @see Foo::nope() */
		public int $promoted,
	)
	{
	}

	/**
	 * @see self::nothere()
	 * @see self::__construct()
	 * @deprecated {@see getSomething}
	 */
	public function method(): void
	{
	}

}

class Foo
{

	public const CONSTANT = 1;

	public int $prop = 1;

	public static int $staticProp = 1;

	public function bar(): void
	{
	}

}

enum Suit
{

	case Hearts;

	/**
	 * @see self::Hearts
	 * @see self::Clubs
	 */
	public const Wild = self::Hearts;

}

/**
 * @see self::traitMethod()
 * @see self::missingInTrait()
 */
trait SomeTrait
{

	/**
	 * @see self::traitMethod()
	 * @see self::missingInTraitMethod()
	 */
	public function traitMethod(): void
	{
	}

}

class UsesTrait
{

	use SomeTrait;

}

/**
 * @see parent::bar()
 * @see parent::missingParent()
 */
class Child extends Foo
{

}

/** @see Foo::missingInGlobalConst() */
const GLOBAL_CONST = 1;

function closures(): void
{
	/** @see Foo::missingInStatement() */
	$closure = function (): void {
	};

	$closure = /** @see Foo::missingInClosure() */ function (): void {
	};

	$arrow = /** @see Foo::missingInArrowFunction() */ fn () => 1;

	array_map(/** @see Foo::missingInArgument() */ fn ($x) => $x, []);

	/** @see Foo::missingInIf() */
	if (rand(0, 1) === 1) {
	}

	/** @see Foo::missingInForeach() */
	foreach ([] as $item) {
	}

	/** @see Foo::missingInReturn() */
	return;
}

class UsesTraitToo
{

	use SomeTrait;

}

/**
 * @see Foo::missingBeforeUnclosedFence()
 *
 * ```php
 * @see MissingInUnclosedFence
 */
function unclosedFence(): void
{
}
