<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Node\Variable\VariableWrite;
use PHPStan\Reflection\Php\PhpPropertyReflection;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_pop;
use function in_array;
use function is_string;
use function spl_object_id;
use function str_starts_with;

/** Compose variable flow for assignment targets and arguments. */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/VariableFlowBuilder.cpp')]
final class VariableFlowBuilder
{

	/**
	 * What evaluating $expr does once its operands are evaluated.
	 *
	 * @param InternalThrowPoint[] $throwPoints
	 * @param bool $readsProperties whether it runs code that can read any property
	 */
	public static function effects(Expr $expr, array $throwPoints, bool $readsProperties, MutatingScope $scope): ?VariableFlow
	{
		// only a class writes its private properties, see findOwnProperty()
		$isInClass = $scope->isInClass();
		$readsProperties = $readsProperties && $isInClass;
		// a callback the callee invokes immediately throws through the call -
		// its throw points are re-created on the callback argument node
		$callbackArguments = [];
		if ($expr instanceof Expr\CallLike && !$expr->isPartialFunctionApplication()) {
			foreach ($expr->getArgs() as $arg) {
				if (!$arg->value instanceof Expr\Closure && !$arg->value instanceof Expr\ArrowFunction) {
					continue;
				}
				$callbackArguments[] = $arg->value;
			}
		}
		$throws = [];
		foreach ($throwPoints as $throw) {
			if (
				$throw->getNode() !== $expr
				&& !in_array($throw->getNode(), $callbackArguments, true)
				&& ($throw->getNode()->getStartFilePos() !== $expr->getStartFilePos() || $throw->getNode()->getEndFilePos() !== $expr->getEndFilePos())
			) {
				continue;
			}

			$throws[] = VariableFlow::throwing($throw->getType(), true, $throw->canContainAnyThrowable(), $readsProperties || $throw->isExplicit());
		}
		if ($readsProperties) {
			$throws[] = VariableFlow::all(VariableFlow::READ_PROPERTIES);
		} elseif ($isInClass && ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\StaticPropertyFetch)) {
			$throws[] = self::propertyRead($expr);
		}

		return VariableFlow::sequence(...$throws);
	}

	public static function isThis(Expr $expr): bool
	{
		return $expr instanceof Expr\Variable && $expr->name === 'this';
	}

	private static function propertyRead(Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $fetch): ?VariableFlow
	{
		$name = self::propertyName($fetch);

		return $name !== null ? VariableFlow::read($name) : VariableFlow::all(VariableFlow::READ_PROPERTIES);
	}

	/**
	 * The name a property is accessed under, the same for every object and class
	 * because two expressions can hold the same object. Null for a dynamic name.
	 */
	private static function propertyName(Expr $fetch): ?string
	{
		if ($fetch instanceof Expr\PropertyFetch || $fetch instanceof Expr\NullsafePropertyFetch) {
			return $fetch->name instanceof Node\Identifier ? '->' . $fetch->name->name : null;
		}
		if ($fetch instanceof Expr\StaticPropertyFetch) {
			return $fetch->name instanceof Node\Identifier ? '::' . $fetch->name->name : null;
		}

		return null;
	}

	public static function isPropertyName(string $name): bool
	{
		return str_starts_with($name, '->') || str_starts_with($name, '::');
	}

	public static function arguments(Expr\CallLike $call, ArgsResult $argsResult, ExpressionResultStorage $storage): ?VariableFlow
	{
		$flows = [];
		foreach ($call->getArgs() as $arg) {
			$result = $argsResult->findArgResult($arg->value) ?? $storage->findExpressionResult($arg->value);
			$flows[] = $result?->getVariableFlow();
			if (!$arg->byRef && !$argsResult->isPassedByReference($arg->value)) {
				continue;
			}

			$flows[] = self::escapeRoot($arg->value);
		}
		return VariableFlow::sequence(...$flows);
	}

	public static function child(?Node $node, ExpressionResultStorage $storage): ?VariableFlow
	{
		if ($node instanceof Expr) {
			$result = $storage->findExpressionResult($node);
			return $result?->getVariableFlow();
		}
		return null;
	}

	public static function targetRead(Expr $target, ExpressionResultStorage $storage, bool $read, ?int $targetId = null): ?VariableFlow
	{
		if ($target instanceof Expr\Variable) {
			return is_string($target->name) ? ($read ? VariableFlow::read($target->name, $targetId) : null) : self::child($target->name, $storage);
		}
		if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
			return null;
		}
		if ($target instanceof Expr\ArrayDimFetch) {
			if ($target->var instanceof Expr\Variable && is_string($target->var->name)) {
				$dimResult = $target->dim !== null ? $storage->findExpressionResult($target->dim) : null;
				return VariableFlow::sequence(VariableFlow::read($target->var->name, $targetId, !$read, $read && $dimResult !== null ? VariableWriteOffset::fromType($dimResult->getType()) : null), self::child($target->dim, $storage));
			}
			return VariableFlow::sequence(self::targetRead($target->var, $storage, true, $targetId), self::child($target->dim, $storage));
		}
		if ($target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch) {
			return VariableFlow::sequence(self::child($target->var, $storage), self::child($target->name, $storage), $read ? self::propertyRead($target) : null);
		}
		if ($target instanceof Expr\StaticPropertyFetch) {
			return VariableFlow::sequence(self::child($target->class, $storage), self::child($target->name, $storage), $read ? self::propertyRead($target) : null);
		}
		return self::child($target, $storage);
	}

	/**
	 * The writes to variables in a flow composed only of accesses and
	 * sequences - an assignment target or a loop head.
	 *
	 * @return list<VariableWrite>
	 */
	public static function writes(?VariableFlow $flow): array
	{
		if ($flow === null) {
			return [];
		}
		if ($flow instanceof VariableAccessFlow) {
			return $flow->write !== null && !self::isPropertyName($flow->name) ? [$flow->write] : [];
		}
		if (!$flow instanceof VariableSequenceFlow) {
			return [];
		}
		$writes = [];
		foreach ($flow->children as $child) {
			foreach (self::writes($child) as $write) {
				$writes[] = $write;
			}
		}

		return $writes;
	}

	/**
	 * The variables written anywhere in a flow, including the arguments passed
	 * by reference. A write to a variable whose name is not known is not in the flow.
	 *
	 * @return array<string, true>
	 */
	public static function writtenVariableNames(?VariableFlow $flow): array
	{
		$names = [];
		$flows = [$flow];
		while ($flows !== []) {
			$flow = array_pop($flows);
			if ($flow instanceof VariableAccessFlow) {
				if (in_array($flow->kind, [VariableFlow::WRITE, VariableFlow::DEFINE, VariableFlow::DISCARD, VariableFlow::ESCAPE], true)) {
					$names[$flow->name] = true;
				}
				continue;
			}
			if ($flow instanceof VariableSequenceFlow) {
				foreach ($flow->children as $child) {
					$flows[] = $child;
				}
				continue;
			}
			if (!$flow instanceof VariableControlFlow) {
				continue;
			}

			foreach ($flow->children as $child) {
				$flows[] = $child;
			}
			foreach ($flow->catches as [, $catchFlow]) {
				$flows[] = $catchFlow;
			}
			foreach ($flow->cases as [$caseCondition, $caseBody]) {
				$flows[] = $caseCondition;
				$flows[] = $caseBody;
			}
			foreach ($flow->bindings as $write) {
				$names[$write->getVariableName()] = true;
			}
			foreach ($flow->ownWrites as $write) {
				$names[$write->getVariableName()] = true;
			}
		}

		return $names;
	}

	/** @param VariableWrite::KIND_* $kind */
	public static function targetWrite(Expr $target, int $kind, MutatingScope $scope, ExpressionResultStorage $storage, ?Type $redundant = null): ?VariableFlow
	{
		if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
			$writes = [];
			foreach ($target->items as $item) {
				if ($item === null) {
					continue;
				}
				$writes[] = VariableFlow::sequence(self::child($item->key, $storage), self::targetRead($item->value, $storage, false), self::targetWrite($item->value, VariableWrite::KIND_LIST_ITEM, $scope, $storage), $item->byRef ? self::escapeRoot($item->value) : null);
			}
			return VariableFlow::sequence(...$writes);
		}
		if ($target instanceof Expr\PropertyFetch || $target instanceof Expr\StaticPropertyFetch) {
			return self::propertyWrite($target, $kind, $scope, $storage);
		}
		$write = self::writeSite($target, $kind, $scope, $storage);
		if ($write === null) {
			return null;
		}
		$flow = VariableFlow::write($write, $redundant);
		$name = $write->getVariableName();
		if (
			!$write->isOffsetWrite()
			&& !$scope->hasVariableType($name)->no()
			&& self::holdsDestructibleObject($scope->getVariableType($name))
		) {
			// the destructor observes the value when the variable releases it -
			// overwritten, unset or going out of scope - so a variable holding
			// the object keeps it alive on purpose (a scope guard)
			return VariableFlow::sequence($flow, VariableFlow::escape($name));
		}

		return $flow;
	}

	/** @param VariableWrite::KIND_* $kind */
	private static function propertyWrite(Expr\PropertyFetch|Expr\StaticPropertyFetch $target, int $kind, MutatingScope $scope, ExpressionResultStorage $storage): ?VariableFlow
	{
		$property = self::findOwnProperty($target, $scope);
		if ($property === null) {
			$objectType = $target instanceof Expr\PropertyFetch ? $storage->findExpressionResult($target->var)?->getType() : null;

			return $objectType !== null && self::canCallMagicMethod($objectType, '__set') ? VariableFlow::all(VariableFlow::READ_PROPERTIES) : null;
		}
		if ($property->hasHook('set')) {
			return VariableFlow::all(VariableFlow::READ_PROPERTIES);
		}
		$name = self::propertyName($target);
		if (
			$name === null
			|| $property->isReadOnly()
			|| $property->hasHook('get')
			|| in_array($kind, [VariableWrite::KIND_FOREACH_KEY, VariableWrite::KIND_FOREACH_VALUE, VariableWrite::KIND_FOREACH_VALUE_WITH_KEY], true)
		) {
			return null;
		}
		$flow = VariableFlow::write(new VariableWrite($name, $target, spl_object_id($target), $kind));
		$type = $scope->hasExpressionType($target)->yes() ? $scope->getTrackedExpressionType($target) : $property->getReadableType();
		if (self::holdsDestructibleObject($type)) {
			// the destructor observes the value, see targetWrite()
			return VariableFlow::sequence($flow, VariableFlow::read($name));
		}

		return $flow;
	}

	/**
	 * The private property $this->p or self::$p of the current class. A write to
	 * any other one can be observed by a hook of a subclass or through an alias.
	 */
	private static function findOwnProperty(Expr\PropertyFetch|Expr\StaticPropertyFetch $fetch, MutatingScope $scope): ?PhpPropertyReflection
	{
		if (
			!$fetch->name instanceof Node\Identifier
			|| ($fetch instanceof Expr\PropertyFetch
				? !self::isThis($fetch->var)
				: !$fetch->class instanceof Node\Name || $fetch->class->toLowerString() !== 'self')
		) {
			return null;
		}
		$classReflection = $scope->getClassReflection();
		if ($classReflection === null || !$classReflection->hasNativeProperty($fetch->name->name)) {
			return null;
		}
		$property = $classReflection->getNativeProperty($fetch->name->name);

		return $property->isPrivate()
			&& $property->isStatic() === ($fetch instanceof Expr\StaticPropertyFetch)
			&& $property->getDeclaringClass()->getName() === $classReflection->getName()
			? $property
			: null;
	}

	/** Whether an access to a property of $type can run its __get() or __set(). An object of an unknown class can have any. */
	public static function canCallMagicMethod(Type $type, string $methodName): bool
	{
		$classReflections = TypeCombinator::removeNull($type)->getObjectClassReflections();
		foreach ($classReflections as $classReflection) {
			if ($classReflection->hasNativeMethod($methodName)) {
				return true;
			}
		}

		return $classReflections === [];
	}

	private static function holdsDestructibleObject(Type $type): bool
	{
		if ($type->isObject()->no()) {
			return false;
		}
		foreach (TypeCombinator::removeNull($type)->getObjectClassReflections() as $classReflection) {
			if ($classReflection->hasNativeMethod('__destruct')) {
				return true;
			}
		}

		return false;
	}

	/** @param VariableWrite::KIND_* $kind */
	public static function writeSite(Expr $target, int $kind, MutatingScope $scope, ExpressionResultStorage $storage): ?VariableWrite
	{
		if ($target instanceof Expr\Variable && is_string($target->name)) {
			if ($target->name === 'this' || in_array($target->name, Scope::SUPERGLOBAL_VARIABLES, true)) {
				return null;
			}
			return new VariableWrite($target->name, $target, spl_object_id($target), $kind);
		}
		if (!$target instanceof Expr\ArrayDimFetch) {
			return null;
		}
		$first = $target;
		while ($first->var instanceof Expr\ArrayDimFetch) {
			$first = $first->var;
		}
		$root = $first->var;
		if (!$root instanceof Expr\Variable || !is_string($root->name) || $root->name === 'this' || in_array($root->name, Scope::SUPERGLOBAL_VARIABLES, true)) {
			return null;
		}
		if (!$scope->hasVariableType($root->name)->no()) {
			$type = $scope->getVariableType($root->name);
			if (!$type->isArray()->yes() && !$type->isString()->yes()) {
				return null;
			}
		}
		$dimResult = $first->dim !== null ? $storage->findExpressionResult($first->dim) : null;
		$offset = $dimResult !== null ? VariableWriteOffset::fromType($dimResult->getType()) : null;
		return new VariableWrite($root->name, $target, spl_object_id($target), $kind, true, $offset, replacesOffset: $first === $target);
	}

	public static function escapeRoot(Expr $expr): ?VariableFlow
	{
		while ($expr instanceof Expr\ArrayDimFetch) {
			$expr = $expr->var;
		}
		$name = $expr instanceof Expr\Variable && is_string($expr->name) ? $expr->name : self::propertyName($expr);

		return $name !== null ? VariableFlow::escape($name) : null;
	}

}
