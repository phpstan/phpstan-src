<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeUnsealedTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use function array_merge;
use function count;
use function in_array;
use function sprintf;

/**
 * Array shape whose keys are not known yet because at least one of them is a
 * template type: `array{TKey: int}`, or a constant of the called class:
 * `array{static::KEY: int}`. Once the keys are resolved the shape collapses
 * into a ConstantArrayType (or an ErrorType when the resolved key cannot be
 * used as an array key at all).
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/LateResolvableArrayShapeType.cpp')]
final class LateResolvableArrayShapeType implements CompoundType, LateResolvableType
{

	use LateResolvableTypeTrait;
	use NonGeneralizableTypeTrait;

	/**
	 * @param list<array{Type|null, Type, bool}> $items keyType (null for auto-index), valueType, optional
	 * @param array{Type|null, Type}|null $unsealed keyType (null when not written down), valueType
	 * @param ArrayShapeNode::KIND_* $kind
	 */
	private function __construct(
		private array $items,
		private ?array $unsealed,
		private string $kind,
	)
	{
	}

	/**
	 * Builds the array shape type, keeping it late-resolvable only for as long
	 * as some of its keys are not resolvable yet.
	 *
	 * @param list<array{Type|null, Type, bool}> $items keyType (null for auto-index), valueType, optional
	 * @param array{Type|null, Type}|null $unsealed keyType (null when not written down), valueType
	 * @param ArrayShapeNode::KIND_* $kind
	 */
	public static function create(array $items, ?array $unsealed, string $kind): Type
	{
		$self = new self($items, $unsealed, $kind);
		if ($self->isResolvable()) {
			return $self->resolve();
		}

		return $self;
	}

	public function getReferencedClasses(): array
	{
		$classes = [];
		foreach ($this->items as [$keyType, $valueType]) {
			if ($keyType !== null) {
				$classes = array_merge($classes, $keyType->getReferencedClasses());
			}
			$classes = array_merge($classes, $valueType->getReferencedClasses());
		}

		if ($this->unsealed !== null) {
			[$unsealedKeyType, $unsealedValueType] = $this->unsealed;
			if ($unsealedKeyType !== null) {
				$classes = array_merge($classes, $unsealedKeyType->getReferencedClasses());
			}
			$classes = array_merge($classes, $unsealedValueType->getReferencedClasses());
		}

		return $classes;
	}

	public function getObjectClassNames(): array
	{
		return [];
	}

	public function getObjectClassReflections(): array
	{
		return [];
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		$references = [];
		foreach ($this->items as [$keyType, $valueType]) {
			if ($keyType !== null) {
				$references = array_merge($references, $keyType->getReferencedTemplateTypes($positionVariance));
			}
			$references = array_merge($references, $valueType->getReferencedTemplateTypes($positionVariance));
		}

		if ($this->unsealed !== null) {
			[$unsealedKeyType, $unsealedValueType] = $this->unsealed;
			if ($unsealedKeyType !== null) {
				$references = array_merge($references, $unsealedKeyType->getReferencedTemplateTypes($positionVariance));
			}
			$references = array_merge($references, $unsealedValueType->getReferencedTemplateTypes($positionVariance));
		}

		return $references;
	}

	public function equals(Type $type): bool
	{
		if (!$type instanceof self) {
			return false;
		}

		if ($this->kind !== $type->kind || count($this->items) !== count($type->items)) {
			return false;
		}

		foreach ($this->items as $i => [$keyType, $valueType, $optional]) {
			[$otherKeyType, $otherValueType, $otherOptional] = $type->items[$i];
			if ($optional !== $otherOptional) {
				return false;
			}
			if (($keyType === null) !== ($otherKeyType === null)) {
				return false;
			}
			if ($keyType !== null && $otherKeyType !== null && !$keyType->equals($otherKeyType)) {
				return false;
			}
			if (!$valueType->equals($otherValueType)) {
				return false;
			}
		}

		if (($this->unsealed === null) !== ($type->unsealed === null)) {
			return false;
		}

		if ($this->unsealed !== null && $type->unsealed !== null) {
			if (($this->unsealed[0] === null) !== ($type->unsealed[0] === null)) {
				return false;
			}

			if ($this->unsealed[0] !== null && $type->unsealed[0] !== null && !$this->unsealed[0]->equals($type->unsealed[0])) {
				return false;
			}

			return $this->unsealed[1]->equals($type->unsealed[1]);
		}

		return true;
	}

	public function describe(VerbosityLevel $level): string
	{
		// a shape that can be resolved never stays late-resolvable, see create()
		return TypeNodeDescriber::describe($this->toPhpDocNode());
	}

	public function isResolvable(): bool
	{
		foreach ($this->items as [$keyType]) {
			if ($keyType === null) {
				continue;
			}

			if (!self::isKeyResolvable($keyType)) {
				return false;
			}
		}

		if (
			$this->unsealed !== null
			&& $this->unsealed[0] !== null
			&& !self::isKeyResolvable($this->unsealed[0])
			&& ArrayKeyTemplateHelper::findTemplate($this->unsealed[0]) === null
		) {
			return false;
		}

		return true;
	}

	private static function isKeyResolvable(Type $keyType): bool
	{
		$isResolvable = true;
		TypeTraverser::map($keyType, static function (Type $type, callable $traverse) use (&$isResolvable): Type {
			if ($type instanceof TemplateType || ($type instanceof LateResolvableType && !$type->isResolvable())) {
				$isResolvable = false;
			}

			return $isResolvable ? $traverse($type) : $type;
		});

		return $isResolvable;
	}

	protected function getResult(): Type
	{
		$builder = ConstantArrayTypeBuilder::createEmpty();
		$builder->disableArrayDegradation();

		$explicitKeyValues = [];
		foreach ($this->items as [$keyType, $valueType, $optional]) {
			if ($keyType !== null) {
				$keyType = $this->toArrayKeyType($keyType);
				if ($keyType instanceof ErrorType) {
					return $keyType;
				}

				foreach ($keyType->getConstantScalarValues() as $keyValue) {
					$explicitKeyValues[] = $keyValue;
				}
			}

			$builder->setOffsetValueType($keyType, $valueType, $optional);
		}

		// a shape that names its keys only says they are present, not in which order
		if ($explicitKeyValues === []) {
			$builder->makeKeyOrderKnown();
		} elseif (BleedingEdgeToggle::isBleedingEdge()) {
			$builder->forgetListKeyOrder();
		}

		$isList = in_array($this->kind, [
			ArrayShapeNode::KIND_LIST,
			ArrayShapeNode::KIND_NON_EMPTY_LIST,
		], true);

		$keyTemplate = $this->unsealed !== null && $this->unsealed[0] !== null ? ArrayKeyTemplateHelper::findTemplate($this->unsealed[0]) : null;
		if ($this->unsealed !== null && $this->unsealed[0] !== null && $keyTemplate !== null) {
			// ...<K of 'a'|'b', V>: each of the few extra keys there may be has the value V with K standing for it
			[$unsealedKeyType, $unsealedValueType] = $this->unsealed;
			$boundFiniteTypes = $keyTemplate->getBound()->toArrayKey()->getFiniteTypes();
			if (count($boundFiniteTypes) > 0) {
				foreach ($boundFiniteTypes as $boundFiniteType) {
					$finiteKeyValues = $boundFiniteType->getConstantScalarValues();
					if (count($finiteKeyValues) === 1 && in_array($finiteKeyValues[0], $explicitKeyValues, true)) {
						continue;
					}
					$builder->setOffsetValueType($boundFiniteType, ArrayKeyTemplateHelper::getValueType($unsealedKeyType, $unsealedValueType, $keyTemplate, $boundFiniteType), true);
				}
			} else {
				$builder->mergeUnsealed($unsealedKeyType, $unsealedValueType);
			}
		} elseif ($this->unsealed !== null) {
			$unsealedValueType = $this->unsealed[1];
			$unsealedKeyType = $this->toArrayKeyType($this->getUnsealedKeyType());
			$unsealedKeyFiniteTypes = $unsealedKeyType->getFiniteTypes();
			if (count($unsealedKeyFiniteTypes) > 0) {
				foreach ($unsealedKeyFiniteTypes as $unsealedKeyFiniteType) {
					// Explicit keys own their slot — the unsealed extras
					// describe entries at keys NOT in the explicit set.
					$finiteKeyValues = $unsealedKeyFiniteType->getConstantScalarValues();
					if (count($finiteKeyValues) === 1 && in_array($finiteKeyValues[0], $explicitKeyValues, true)) {
						continue;
					}
					$builder->setOffsetValueType($unsealedKeyFiniteType, $unsealedValueType, true);
				}
			} else {
				$builder->mergeUnsealed($unsealedKeyType, $unsealedValueType);
			}
		}

		$arrayType = $builder->getArray();

		$accessories = [];
		if ($isList) {
			$accessories[] = new AccessoryArrayListType();
		}

		if (in_array($this->kind, [
			ArrayShapeNode::KIND_NON_EMPTY_ARRAY,
			ArrayShapeNode::KIND_NON_EMPTY_LIST,
		], true)) {
			$accessories[] = new NonEmptyArrayType();
		}

		if (count($accessories) > 0) {
			return TypeCombinator::intersect($arrayType, ...$accessories);
		}

		return $arrayType;
	}

	/**
	 * Turns a type written down as an array shape key into the type of the key
	 * it actually creates, or an ErrorType when it cannot be an array key.
	 *
	 * Template types are resolved to their bounds: at this point they are never
	 * going to be substituted anymore, so the shape degrades into a general
	 * array keyed by the bound.
	 */
	private function toArrayKeyType(Type $keyType): Type
	{
		if ($keyType instanceof ErrorType) {
			return $keyType;
		}

		if (TypeUtils::containsTemplateType($keyType)) {
			$keyType = TemplateTypeHelper::resolveToBounds($keyType);
		}

		$arrayKeyType = $keyType->toArrayKey();
		if ($arrayKeyType instanceof ErrorType) {
			return new ErrorType(sprintf(
				'Type %s cannot be used as an array shape key.',
				$keyType->describe(VerbosityLevel::typeOnly()),
			));
		}

		return $arrayKeyType;
	}

	/**
	 * The unsealed key type as written down, or the implicit one when the
	 * shape was written as `array{...}` or `array{...<ValueType>}`.
	 */
	private function getUnsealedKeyType(): Type
	{
		if ($this->unsealed === null) {
			throw new ShouldNotHappenException();
		}

		if ($this->unsealed[0] !== null) {
			return $this->unsealed[0];
		}

		if (in_array($this->kind, [
			ArrayShapeNode::KIND_LIST,
			ArrayShapeNode::KIND_NON_EMPTY_LIST,
		], true)) {
			return IntegerRangeType::createAllGreaterThanOrEqualTo(0);
		}

		return (new BenevolentUnionType([new IntegerType(), new StringType()]))->toArrayKey();
	}

	/**
	 * @param callable(Type): Type $cb
	 */
	public function traverse(callable $cb): Type
	{
		$stillOriginal = true;
		$items = [];
		foreach ($this->items as [$keyType, $valueType, $optional]) {
			$newKeyType = $keyType !== null ? $cb($keyType) : null;
			$newValueType = $cb($valueType);
			if ($newKeyType !== $keyType || $newValueType !== $valueType) {
				$stillOriginal = false;
			}

			$items[] = [$newKeyType, $newValueType, $optional];
		}

		$unsealed = $this->unsealed;
		if ($unsealed !== null) {
			[$unsealedKeyType, $unsealedValueType] = $unsealed;
			$newUnsealedKeyType = $unsealedKeyType !== null ? $cb($unsealedKeyType) : null;
			$newUnsealedValueType = $cb($unsealedValueType);
			if ($newUnsealedKeyType !== $unsealedKeyType || $newUnsealedValueType !== $unsealedValueType) {
				$stillOriginal = false;
				$unsealed = [$newUnsealedKeyType, $newUnsealedValueType];
			}
		}

		if ($stillOriginal) {
			return $this;
		}

		return self::create($items, $unsealed, $this->kind);
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if (!$right instanceof self) {
			return $this;
		}

		if (count($this->items) !== count($right->items)) {
			return $this;
		}

		$stillOriginal = true;
		$items = [];
		foreach ($this->items as $i => [$keyType, $valueType, $optional]) {
			[$rightKeyType, $rightValueType] = $right->items[$i];
			$newKeyType = $keyType !== null && $rightKeyType !== null ? $cb($keyType, $rightKeyType) : $keyType;
			$newValueType = $cb($valueType, $rightValueType);
			if ($newKeyType !== $keyType || $newValueType !== $valueType) {
				$stillOriginal = false;
			}

			$items[] = [$newKeyType, $newValueType, $optional];
		}

		$unsealed = $this->unsealed;
		if ($unsealed !== null && $right->unsealed !== null) {
			[$unsealedKeyType, $unsealedValueType] = $unsealed;
			$newUnsealedKeyType = $unsealedKeyType !== null && $right->unsealed[0] !== null
				? $cb($unsealedKeyType, $right->unsealed[0])
				: $unsealedKeyType;
			$newUnsealedValueType = $cb($unsealedValueType, $right->unsealed[1]);
			if ($newUnsealedKeyType !== $unsealedKeyType || $newUnsealedValueType !== $unsealedValueType) {
				$stillOriginal = false;
				$unsealed = [$newUnsealedKeyType, $newUnsealedValueType];
			}
		}

		if ($stillOriginal) {
			return $this;
		}

		return self::create($items, $unsealed, $this->kind);
	}

	public function toPhpDocNode(): TypeNode
	{
		$items = [];
		foreach ($this->items as [$keyType, $valueType, $optional]) {
			$items[] = new ArrayShapeItemNode(
				$keyType !== null ? self::keyNameNode($keyType) : null,
				$optional,
				$valueType->toPhpDocNode(),
			);
		}

		if ($this->unsealed === null) {
			return ArrayShapeNode::createSealed($items, $this->kind);
		}

		[$unsealedKeyType, $unsealedValueType] = $this->unsealed;
		if ($unsealedKeyType === null && $this->isImplicitMixed($unsealedValueType)) {
			return ArrayShapeNode::createUnsealed($items, null, $this->kind);
		}

		return ArrayShapeNode::createUnsealed($items, new ArrayShapeUnsealedTypeNode(
			$unsealedValueType->toPhpDocNode(),
			$unsealedKeyType?->toPhpDocNode(),
		), $this->kind);
	}

	private function isImplicitMixed(Type $type): bool
	{
		return $type instanceof MixedType
			&& !$type->isExplicitMixed()
			&& $type->getSubtractedType() === null;
	}

	/**
	 * @return ConstExprIntegerNode|ConstExprStringNode|ConstFetchNode|IdentifierTypeNode
	 */
	private static function keyNameNode(Type $keyType)
	{
		$node = $keyType->toPhpDocNode();
		if ($node instanceof IdentifierTypeNode) {
			return $node;
		}

		if ($node instanceof ConstTypeNode) {
			$constExpr = $node->constExpr;
			if ($constExpr instanceof ConstExprStringNode && ConstantArrayType::isValidIdentifier($constExpr->value)) {
				return new IdentifierTypeNode($constExpr->value);
			}

			if (
				$constExpr instanceof ConstExprIntegerNode
				|| $constExpr instanceof ConstExprStringNode
				|| $constExpr instanceof ConstFetchNode
			) {
				return $constExpr;
			}
		}

		return new IdentifierTypeNode($keyType->describe(VerbosityLevel::precise()));
	}

}
