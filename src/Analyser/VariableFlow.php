<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PHPStan\Node\Variable\VariableWrite;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Type;
use function array_slice;
use function count;
use function in_array;

/**
 * Immutable source execution fragment, composed with expression and statement
 * results. Liveness is resolved at the body boundary, independently of types.
 *
 * A property is accessed under a name no variable has, see
 * VariableFlowBuilder::propertyName(). Code outside of the function can read it
 * too, whenever it runs: READ_PROPERTIES marks such a place.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/VariableFlow.cpp')]
abstract class VariableFlow
{

	public const SEQUENCE = 'sequence';
	public const CHOICE = 'choice';
	public const LOOP = 'loop';
	public const TRY_CATCH = 'try';
	public const SWITCH = 'switch';
	public const READ = 'read';
	public const WRITE = 'write';
	public const DEFINE = 'define';
	public const DISCARD = 'discard';
	public const ESCAPE = 'escape';
	public const MENTION = 'mention';
	public const READ_ALL = 'readAll';
	public const MENTION_ALL = 'mentionAll';
	public const READ_PROPERTIES = 'readProperties';
	public const OPAQUE = 'opaque';
	public const RETURN = 'return';
	public const BREAK = 'break';
	public const CONTINUE = 'continue';
	public const THROW = 'throw';
	public const STOP = 'stop';
	public const ARROW = 'arrow';
	public const LOOP_STATEMENT = 'loopStatement';

	/** @param self::* $kind */
	protected function __construct(public readonly string $kind)
	{
	}

	public static function sequence(?self ...$flows): ?self
	{
		$nonEmpty = [];
		foreach ($flows as $flow) {
			if ($flow === null) {
				continue;
			}
			$nonEmpty[] = $flow;
		}
		if (count($nonEmpty) === 0) {
			return null;
		}
		if (count($nonEmpty) === 1) {
			return $nonEmpty[0];
		}

		return new VariableSequenceFlow(self::SEQUENCE, $nonEmpty);
	}

	/** @no-named-arguments */
	public static function choice(?self ...$branches): ?self
	{
		if (count($branches) === 0) {
			return null;
		}
		if (count($branches) === 1 || (count($branches) === 2 && $branches[0] === $branches[1])) {
			return $branches[0];
		}
		if (count($branches) === 2) {
			// Both branches start with the same flow, like a `?->` and its short circuit that
			// both evaluate the receiver: it runs once before the choice of the rest, or the
			// receiver of a chain N links deep would be walked 2^N times.
			foreach ([[$branches[0], $branches[1]], [$branches[1], $branches[0]]] as [$longer, $prefix]) {
				if (
					$prefix !== null
					&& $longer instanceof VariableSequenceFlow
					&& $longer->kind === self::SEQUENCE
					&& $longer->children[0] === $prefix
				) {
					return self::sequence($prefix, new VariableSequenceFlow(self::CHOICE, [self::sequence(...array_slice($longer->children, 1)), null]));
				}
			}
		}

		return new VariableSequenceFlow(self::CHOICE, $branches);
	}

	public static function arrow(ArrowFunction $arrow, ?self $body, ?self $outputs): self
	{
		return new VariableControlFlow(self::ARROW, [$body, $outputs], arrow: $arrow);
	}

	/** @param int|string|null $offset */
	public static function read(string $name, ?int $targetId = null, bool $container = false, $offset = null): ?self
	{
		if ($name === 'this' || in_array($name, Scope::SUPERGLOBAL_VARIABLES, true)) {
			return null;
		}

		return new VariableAccessFlow(self::READ, $name, targetId: $targetId, container: $container, offset: $offset);
	}

	public static function conditional(?self $condition, ?self $if, ?self $else): ?self
	{
		return self::sequence($condition, self::choice($if, $else));
	}

	/** @param list<array{self|null, self|null, bool}> $cases */
	public static function switch(?self $condition, array $cases, bool $exhaustive): self
	{
		return new VariableControlFlow(self::SWITCH, [$condition], canExit: !$exhaustive, cases: $cases);
	}

	public static function write(VariableWrite $write, ?Type $redundantType = null): self
	{
		return new VariableAccessFlow($write->getParentId() === null ? self::WRITE : self::DEFINE, $write->getVariableName(), $write, $redundantType);
	}

	public static function discard(VariableWrite $write): self
	{
		return new VariableAccessFlow(self::DISCARD, $write->getVariableName(), $write);
	}

	/** The enclosing expression consumes a write's inputs, without reading its target. */
	public static function inputs(int $writeId, ?int $targetId): self
	{
		return new VariableInputFlow($writeId, $targetId);
	}

	public static function escape(string $name): self
	{
		return new VariableAccessFlow(self::ESCAPE, $name);
	}

	public static function mention(string $name): self
	{
		return new VariableAccessFlow(self::MENTION, $name);
	}

	/** @param self::READ_ALL|self::MENTION_ALL|self::READ_PROPERTIES|self::OPAQUE $kind */
	public static function all(string $kind): self
	{
		return new VariableControlFlow($kind);
	}

	/** @param self::RETURN|self::BREAK|self::CONTINUE|self::STOP $kind */
	public static function exit(string $kind, int $level = 1, ?string $name = null): self
	{
		return new VariableControlFlow($kind, name: $name, level: $level);
	}

	/**
	 * Code that can throw can also read any property, unless it is a pure
	 * built-in function, whose exceptions nobody expects outside of a try.
	 */
	public static function throwing(Type $type, bool $canContinue, bool $canContainAnyThrowable = false, bool $readsProperties = true): self
	{
		return new VariableControlFlow(self::THROW, type: $type, canExit: $canContinue, canContainAnyThrowable: $canContainAnyThrowable, readsProperties: $readsProperties);
	}

	public static function loop(?self $condition, ?self $body, ?self $update, bool $atLeastOnce, bool $canExit, bool $canRepeat = true): self
	{
		return new VariableControlFlow(self::LOOP, [$condition, $body, $update], atLeastOnce: $atLeastOnce, canExit: $canExit, canRepeat: $canRepeat);
	}

	/**
	 * A loop statement whose head binds variables - a foreach key/value or
	 * a for-loop initial assignment. The bindings are checked for reusing a
	 * variable that is assigned before the statement and read after it;
	 * the statement's own writes (the bindings and a for-loop update) are
	 * the only assignments allowed in between.
	 *
	 * @param list<VariableWrite> $bindings
	 * @param list<VariableWrite> $ownWrites
	 */
	public static function loopStatement(Foreach_|For_ $stmt, ?self $flow, array $bindings, array $ownWrites): ?self
	{
		if ($bindings === []) {
			return $flow;
		}

		return new VariableControlFlow(self::LOOP_STATEMENT, [$flow], stmt: $stmt, bindings: $bindings, ownWrites: $ownWrites);
	}

	/**
	 * A catch without a type is one no throw point reaches: its usages count
	 * as if it were entered from anywhere in the try block.
	 *
	 * @param list<array{Type|null, self|null}> $catches
	 */
	public static function tryCatch(?self $body, array $catches, ?self $finally): self
	{
		return new VariableControlFlow(self::TRY_CATCH, [$body, $finally], catches: $catches);
	}

}
