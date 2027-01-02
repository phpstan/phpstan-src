<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PhpParser\Node\Identifier;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\TrivialParametersAcceptor;
use PHPStan\Rules\Arrays\AllowedArrayKeysTypes;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\Generic\TemplateMixedType;
use PHPStan\Type\Generic\TemplateStrictMixedType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\ArrayTypeTrait;
use PHPStan\Type\Traits\MaybeCallableTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\NonObjectTypeTrait;
use PHPStan\Type\Traits\UndecidedBooleanTypeTrait;
use PHPStan\Type\Traits\UndecidedComparisonTypeTrait;
use PHPStan\Type\Traverser\UnsafeArrayStringKeyCastingTraverser;
use function array_map;
use function array_merge;
use function count;
use function in_array;
use function spl_object_id;
use function sprintf;
use function strtolower;
use function strtoupper;
use const CASE_LOWER;
use const CASE_UPPER;
use const PHP_INT_MAX;

/** @api */
#[InstanceofDeprecated(insteadUse: 'Type::isArray() or Type::getArrays()')]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ArrayType.cpp')]
class ArrayType implements Type
{

	use ArrayTypeTrait;
	use MaybeCallableTypeTrait;
	use NonObjectTypeTrait;
	use UndecidedBooleanTypeTrait;
	use UndecidedComparisonTypeTrait;
	use NonGeneralizableTypeTrait;

	private const TRUNCATE_ACCESSORIES_LIMIT = 8;

	private Type $keyType;

	private ?Type $cachedIterableKeyType = null;

	private ?TrinaryLogic $isList = null;

	/** The template the key declares for itself, false when it declares none. */
	private TemplateType|false|null $keyTemplate = null;

	private ?self $boundForm = null;

	/** @api */
	public function __construct(Type $keyType, private Type $itemType)
	{
		// Only a BenevolentUnionType describes with the surrounding parentheses of
		// '(int|string)' / '(int|non-decimal-int-string)' (a plain union has no outer
		// parens), so skip the expensive describe() call for every other key type.
		if ($keyType instanceof BenevolentUnionType && in_array($keyType->describe(VerbosityLevel::value()), ['(int|string)', '(int|non-decimal-int-string)'], true)) {
			$keyType = new MixedType();
		}
		if ($keyType instanceof StrictMixedType && !$keyType instanceof TemplateStrictMixedType) {
			$keyType = (new UnionType([new StringType(), new IntegerType()]))->toArrayKey();
		}

		$this->keyType = $keyType;
	}

	/** @var array<int, Type> */
	private array $generalizedTypes = [];

	public function generalize(GeneralizePrecision $precision): Type
	{
		// Immutable, so it generalizes the same way every time - remembered
		// because a member shared by several nested types is otherwise
		// generalized once per path leading to it (see ConstantArrayType::generalize()).
		return $this->generalizedTypes[spl_object_id($precision)] ??= $this->traverse(static fn (Type $type) => $type->generalize($precision));
	}

	public function getKeyType(): Type
	{
		// the key and item types make an array of their own, which the template does not leave
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->keyType;
		}

		return $this->keyType;
	}

	public function getItemType(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->itemType;
		}

		return $this->itemType;
	}

	/**
	 * The template the key type declares for itself, as the K of array<K of key-of<Config>, Config[K]>
	 * or the T of class-string-map<T of Foo, T>, the array<class-string<T>, T>. The item type is written
	 * with it: the value at each key is the item type with K standing for that key.
	 *
	 * @internal
	 */
	public function getKeyTemplate(): ?TemplateType
	{
		// most keys hold no template, which spares loading the helper for them
		$this->keyTemplate ??= ($this->keyType->hasTemplateOrLateResolvableType() ? ArrayKeyTemplateHelper::findTemplate($this->keyType) : null) ?? false;

		return $this->keyTemplate === false ? null : $this->keyTemplate;
	}

	/**
	 * For an array whose key declares a template, the array of the same keys and values
	 * with the template standing for its bound, as array<class-string<Foo>, Foo> for
	 * class-string-map<T of Foo, T>.
	 *
	 * What does not keep each key with its value, as array_values() or array_flip(), is
	 * what it is for that array.
	 */
	private function getBoundForm(): ?self
	{
		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		if ($template === null) {
			return null;
		}

		return $this->boundForm ??= new self(
			ArrayKeyTemplateHelper::resolveKeyType($this->keyType, $template),
			ArrayKeyTemplateHelper::getValueType($this->keyType, $this->itemType, $template, null),
		);
	}

	/**
	 * How the array declares the template of its key, as it is written:
	 * array<K of 'a'|'b', ...> for a key that is the template itself, and
	 * class-string-map<T of Foo, ...> for a key that is the class-string of it.
	 *
	 * @return array{'array'|'class-string-map', TemplateType}|null
	 */
	private function getKeyTemplateDeclaration(): ?array
	{
		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		if ($template === null) {
			return null;
		}

		if ($this->keyType === $template) {
			return ['array', $template];
		}

		if ($this->keyType->isClassString()->yes() && $this->keyType->getClassStringObjectType() === $template) {
			return ['class-string-map', $template];
		}

		return null;
	}

	/**
	 * The key and item types as they are written, the template the key declares in them.
	 *
	 * @internal
	 * @return array{Type, Type}
	 */
	public function getDeclaredTypes(): array
	{
		return [$this->keyType, $this->itemType];
	}

	/**
	 * Build a same-kind array with new key/item types. Subclasses
	 * (e.g. {@see TemplateArrayType}) override this to preserve their
	 * extra metadata across array-mutating operations such as offset
	 * writes and unsets.
	 */
	protected function withTypes(Type $keyType, Type $itemType): self
	{
		return new self($keyType, $itemType);
	}

	public function getReferencedClasses(): array
	{
		return array_merge(
			$this->keyType->getReferencedClasses(),
			$this->getItemType()->getReferencedClasses(),
		);
	}

	public function getConstantArrays(): array
	{
		return [];
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		if ($template !== null) {
			return ArrayKeyTemplateHelper::acceptsEntries($this, $template, $type, $strictTypes);
		}

		if ($type instanceof CompoundType) {
			return $type->isAcceptedBy($this, $strictTypes);
		}

		if ($type instanceof ConstantArrayType) {
			$result = AcceptsResult::createYes();
			$thisKeyType = $this->keyType;
			$itemType = $this->getItemType();
			foreach ($type->getKeyTypes() as $i => $keyType) {
				$valueType = $type->getValueTypes()[$i];
				$acceptsKey = $thisKeyType->accepts($keyType, $strictTypes);
				$acceptsValue = $itemType->accepts($valueType, $strictTypes);
				$result = $result->and($acceptsKey)->and($acceptsValue);
			}

			return $result;
		}

		if ($type instanceof ArrayType) {
			return $this->getItemType()->accepts($type->getItemType(), $strictTypes)
				->and($this->keyType->accepts($type->keyType, $strictTypes));
		}

		return AcceptsResult::createNo();
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		if ($template !== null) {
			return ArrayKeyTemplateHelper::isSuperTypeOfEntries($this, $template, $type);
		}

		$isGeneralArray = $type instanceof self;
		if ($isGeneralArray || $type instanceof ConstantArrayType) {
			// a subtracted mixed key type, as `mixed~'a'`, keeps its subtraction
			// against another general array: getIterableKeyType() would make it
			// every array key
			$keyType = $this->keyType;
			if ($isGeneralArray && $keyType instanceof MixedType && !$keyType instanceof TemplateMixedType && $keyType->getSubtractedType() !== null) {
				$keyResult = $keyType->isSuperTypeOf($type->getKeyType());
			} else {
				$keyResult = $this->getIterableKeyType()->isSuperTypeOf($type->getIterableKeyType());
			}
			$result = $this->getItemType()->isSuperTypeOf($type->getItemType())->and($keyResult);
			if (
				$result->no()
				&& $type->isConstantArray()->yes()
				&& !$type->isIterableAtLeastOnce()->yes()
			) {
				// A possibly-empty constant array admits `[]`, a subtype of every
				// array type, so the relationship is at worst `maybe`, never `no`.
				return IsSuperTypeOfResult::createMaybe();
			}
			return $result;
		}

		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($this);
		}

		return IsSuperTypeOfResult::createNo();
	}

	public function equals(Type $type): bool
	{
		if ($this->keyTemplate !== false && $this->getKeyTemplate() !== null) {
			// the item type is what it is for each key, so it is the one written that is compared
			return $type instanceof self
				&& $this->keyType->equals($type->keyType)
				&& $this->itemType->equals($type->itemType);
		}

		return $type instanceof self
			&& $this->getItemType()->equals($type->getIterableValueType())
			&& $this->keyType->equals($type->keyType);
	}

	public function describe(VerbosityLevel $level): string
	{
		$declaration = $this->getKeyTemplateDeclaration();
		if ($declaration !== null) {
			[$mainType, $template] = $declaration;

			return sprintf('%s<%s of %s, %s>', $mainType, $template->getName(), $template->getBound()->describe($level->isTypeOnly() ? VerbosityLevel::value() : $level), $this->itemType->describe($level));
		}

		$isMixedKeyType = MixedType::isBareMixed($this->keyType, $level) && !$this->keyType->isExplicitMixed();
		$isMixedItemType = MixedType::isBareMixed($this->itemType, $level) && !$this->itemType->isExplicitMixed();

		$valueHandler = function () use ($level, $isMixedKeyType, $isMixedItemType): string {
			if ($isMixedKeyType || $this->keyType instanceof NeverType) {
				if ($isMixedItemType || $this->itemType instanceof NeverType) {
					return 'array';
				}

				return sprintf('array<%s>', $this->itemType->describe($level));
			}

			return sprintf('array<%s, %s>', $this->keyType->describe($level), $this->itemType->describe($level));
		};

		return $level->handle(
			$valueHandler,
			$valueHandler,
			function () use ($level, $isMixedKeyType, $isMixedItemType): string {
				if ($isMixedKeyType) {
					if ($isMixedItemType) {
						return 'array';
					}

					return sprintf('array<%s>', $this->itemType->describe($level));
				}

				return sprintf('array<%s, %s>', $this->keyType->describe($level), $this->itemType->describe($level));
			},
		);
	}

	public function generalizeValues(): self
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->generalizeValues();
		}

		return new self($this->keyType, $this->itemType->generalize(GeneralizePrecision::lessSpecific()));
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->getKeysArrayFiltered($filterValueType, $strict);
		}

		return $this->getKeysArray();
	}

	public function getKeysArray(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->getKeysArray();
		}

		return TypeCombinator::intersect(new self(new IntegerType(), $this->getIterableKeyType()), new AccessoryArrayListType());
	}

	public function getValuesArray(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->getValuesArray();
		}

		return TypeCombinator::intersect(new self(new IntegerType(), $this->itemType), new AccessoryArrayListType());
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return TrinaryLogic::createMaybe();
	}

	public function getArraySize(): Type
	{
		return IntegerRangeType::fromInterval(0, null);
	}

	public function getIterableKeyType(): Type
	{
		if ($this->cachedIterableKeyType !== null) {
			return $this->cachedIterableKeyType;
		}
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $this->cachedIterableKeyType = $boundForm->getIterableKeyType();
		}

		$keyType = $this->keyType;
		if ($keyType instanceof MixedType && !$keyType instanceof TemplateMixedType) {
			$keyType = (new BenevolentUnionType([new IntegerType(), new StringType()]))->toArrayKey();
		}
		if ($keyType instanceof StrictMixedType) {
			$keyType = (new BenevolentUnionType([new IntegerType(), new StringType()]))->toArrayKey();
		}

		return $this->cachedIterableKeyType = UnsafeArrayStringKeyCastingTraverser::castKeyType($keyType);
	}

	public function getFirstIterableKeyType(): Type
	{
		return $this->getIterableKeyType();
	}

	public function getLastIterableKeyType(): Type
	{
		return $this->getIterableKeyType();
	}

	public function getIterableValueType(): Type
	{
		return $this->getItemType();
	}

	public function getFirstIterableValueType(): Type
	{
		return $this->getItemType();
	}

	public function getLastIterableValueType(): Type
	{
		return $this->getItemType();
	}

	public function isConstantArray(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isList(): TrinaryLogic
	{
		if ($this->isList === null) {
			if (IntegerRangeType::fromInterval(0, null)->isSuperTypeOf($this->getKeyType())->no()) {
				return $this->isList = TrinaryLogic::createNo();
			}

			if ($this->getKeyType()->isSuperTypeOf(new ConstantIntegerType(0))->no()) {
				return $this->isList = TrinaryLogic::createNo();
			}

			return $this->isList = TrinaryLogic::createMaybe();
		}

		return $this->isList;
	}

	public function isConstantValue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->looseCompare($type, $phpVersion);
		}

		if ($type->isInteger()->yes()) {
			return new ConstantBooleanType(false);
		}

		return new BooleanType();
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		$offsetArrayKeyType = $offsetType->toArrayKey();
		if ($offsetArrayKeyType instanceof ErrorType) {
			$allowedArrayKeys = AllowedArrayKeysTypes::getType();
			$offsetArrayKeyType = TypeCombinator::intersect($allowedArrayKeys, $offsetType)->toArrayKey();
			if ($offsetArrayKeyType instanceof NeverType) {
				return TrinaryLogic::createNo();
			}
		}
		$offsetType = $offsetArrayKeyType;

		if ($this->getKeyType()->isSuperTypeOf($offsetType)->no()
			&& ($offsetType->isString()->no() || !$offsetType->isConstantScalarValue()->no())
		) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		$offsetType = $offsetType->toArrayKey();
		if ($this->getKeyType()->isSuperTypeOf($offsetType)->no()
			&& ($offsetType->isString()->no() || !$offsetType->isConstantScalarValue()->no())
		) {
			return new ErrorType();
		}

		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		$type = $template !== null
			? ArrayKeyTemplateHelper::getValueType($this->keyType, $this->itemType, $template, $offsetType)
			: $this->getItemType();
		if ($type instanceof ErrorType) {
			return new MixedType();
		}

		return $type;
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($template !== null && $boundForm !== null) {
			$written = $offsetType !== null ? ArrayKeyTemplateHelper::writeEntry($this, $template, $offsetType, $valueType) : null;
			if ($written !== null) {
				return $written;
			}

			return $boundForm->setOffsetValueType($offsetType, $valueType, $unionValues);
		}

		if ($offsetType === null) {
			$isKeyTypeInteger = $this->keyType->isInteger();
			if ($isKeyTypeInteger->no()) {
				$offsetType = new IntegerType();
			} else {
				$integerTypes = [];
				TypeTraverser::map($this->keyType, static function (Type $type, callable $traverse) use (&$integerTypes): Type {
					if ($type instanceof UnionType) {
						return $traverse($type);
					}

					$isInteger = $type->isInteger();
					if ($isInteger->yes()) {
						$integerTypes[] = $type;
					}

					return $type;
				});
				if (count($integerTypes) === 0) {
					$offsetType = $this->keyType;
				} else {
					$integerKeyType = TypeCombinator::union(...$integerTypes);
					$offsetTypes = [$integerKeyType];
					// the appended key is one past an integer key: past the max of each interval, the rest of the interval is already a key
					$integerKeyNumbers = $integerKeyType->toNumberSet();
					foreach ($integerKeyNumbers !== null ? $integerKeyNumbers->getIntegerIntervals() : [] as [, $max]) {
						// an offset past PHP_INT_MAX cannot be assigned, so it's not a possible key
						if (in_array($max, [null, PHP_INT_MAX], true)) {
							continue;
						}

						$offsetTypes[] = new ConstantIntegerType($max + 1);
					}

					$offsetType = TypeCombinator::union(...$offsetTypes);
				}
			}
		} else {
			$offsetType = $offsetType->toArrayKey();
		}

		if ($offsetType instanceof ConstantStringType || $offsetType instanceof ConstantIntegerType) {
			if ($offsetType->isSuperTypeOf($this->keyType)->yes()) {
				$builder = ConstantArrayTypeBuilder::createEmpty();
				$builder->setOffsetValueType($offsetType, $valueType);
				return $builder->getArray();
			}

			return new IntersectionType([
				$this->withTypes(
					$this->unionKeyTypeWithConstantOffset($offsetType),
					TypeCombinator::union($this->itemType, $valueType),
				),
				new HasOffsetValueType($offsetType, $valueType),
				new NonEmptyArrayType(),
			]);
		}

		return new IntersectionType([
			$this->withTypes(
				TypeCombinator::union($this->keyType, $offsetType),
				TypeCombinator::union($this->itemType, $valueType),
			),
			new NonEmptyArrayType(),
		]);
	}

	/**
	 * The key type with a constant offset written into the array.
	 *
	 * A key union that already holds the offset is handed back as it is. Unioning would
	 * rebuild the same members, and an array keyed by a union of a few hundred literals
	 * pays that rebuild for every key written. The array type - and its key union - lives
	 * on across the writes, so the membership check pays for the union's finite value
	 * index once; asking it of every union TypeCombinator sees would build that index for
	 * short-lived unions that are never asked again.
	 */
	private function unionKeyTypeWithConstantOffset(Type $offsetType): Type
	{
		if (
			$this->keyType instanceof UnionType
			&& !$this->keyType instanceof BenevolentUnionType
			&& !$this->keyType instanceof TemplateType
			&& $this->keyType->isSuperTypeOf($offsetType)->yes()
		) {
			return $this->keyType;
		}

		return TypeCombinator::union($this->keyType, $offsetType);
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		$template = $this->keyTemplate !== false ? $this->getKeyTemplate() : null;
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($template !== null && $boundForm !== null) {
			return ArrayKeyTemplateHelper::writeEntry($this, $template, $offsetType, $valueType)
				?? $boundForm->setExistingOffsetValueType($offsetType, $valueType);
		}

		if ($this->itemType->isConstantArray()->yes() && $valueType->isConstantArray()->yes()) {
			$newItemTypes = [];

			foreach ($valueType->getConstantArrays() as $constArray) {
				if ($constArray->getOptionalKeys() !== []) {
					// A written shape with optional keys is not all-or-nothing: each
					// optional key may or may not be present on its own, so it is
					// written into each item shape as optional, instead of once with
					// every key required and once with every optional key unset. Like
					// a key written without optional keys, a key the written shape has
					// is required, and one it may have is optional, such as one an
					// offset was unset from; only one entry is written, so the value
					// unions with what the key held.
					foreach ($this->itemType->getConstantArrays() as $itemConstantArray) {
						$builder = ConstantArrayTypeBuilder::createFromConstantArray(new ConstantArrayType([], [], unsealed: $itemConstantArray->getUnsealedTypes()));
						$itemValueTypes = $itemConstantArray->getValueTypes();
						foreach ($itemConstantArray->getKeyTypes() as $i => $keyType) {
							$hasOffset = $constArray->hasOffsetValueType($keyType);
							if ($hasOffset->no()) {
								$builder->setOffsetValueType($keyType, $itemValueTypes[$i], $itemConstantArray->isOptionalKey($i));
								continue;
							}
							$builder->setOffsetValueType(
								$keyType,
								TypeCombinator::union($itemValueTypes[$i], $constArray->getOffsetValueType($keyType)),
								$hasOffset->maybe(),
							);
						}
						foreach ($constArray->getKeyTypes() as $i => $keyType) {
							if (!$itemConstantArray->hasOffsetValueType($keyType)->no()) {
								continue;
							}
							$builder->setOffsetValueType($keyType, $constArray->getOffsetValueType($keyType), $constArray->isOptionalKey($i));
						}
						$newItemTypes[] = TypeCombinator::intersect($builder->getArray(), ...TypeUtils::getAccessoryTypes($this->itemType));
					}
					continue;
				}

				$newItemType = $this->itemType;
				$optionalKeyTypes = [];
				foreach ($constArray->getKeyTypes() as $i => $keyType) {
					$offsetValueType = $constArray->getOffsetValueType($keyType);
					if (!$newItemType->hasOffsetValueType($keyType)->no()) {
						// Only one entry of the general array is written, so the
						// other entries keep what the key held before.
						$offsetValueType = TypeCombinator::union($newItemType->getOffsetValueType($keyType), $offsetValueType);
					}
					$newItemType = $newItemType->setExistingOffsetValueType($keyType, $offsetValueType);

					if (!$constArray->isOptionalKey($i)) {
						continue;
					}

					$optionalKeyTypes[] = $keyType;
				}
				$newItemTypes[] = $newItemType;

				// Updating the values key by key keeps the old order. Include the
				// written shape when that order cannot describe every entry.
				foreach ($newItemType->getConstantArrays() as $shape) {
					if ($shape->isKeyOrderKnown() && !$shape->sharesKeyOrderWith($constArray)) {
						$newItemTypes[] = $constArray;
						break;
					}
				}

				if ($optionalKeyTypes === []) {
					continue;
				}

				foreach ($optionalKeyTypes as $keyType) {
					$newItemType = $newItemType->unsetOffset($keyType);
				}
				$newItemTypes[] = $newItemType;
			}

			$newItemType = TypeCombinator::union(...$newItemTypes);
			if ($newItemType !== $this->itemType) {
				return new self(
					$this->keyType,
					$newItemType,
				);
			}
		}

		return new self(
			$this->keyType,
			TypeCombinator::union($this->itemType, $valueType),
		);
	}

	public function unsetOffset(Type $offsetType): Type
	{
		// what is left of the array is still what it was
		if ($this->keyTemplate !== false && $this->getKeyTemplate() !== null) {
			return $this;
		}

		$offsetType = $offsetType->toArrayKey();

		if (
			($offsetType instanceof ConstantIntegerType || $offsetType instanceof ConstantStringType)
			&& !$this->keyType->isSuperTypeOf($offsetType)->no()
		) {
			$keyType = TypeCombinator::remove($this->keyType, $offsetType);
			if ($keyType instanceof NeverType) {
				return new ConstantArrayType([], []);
			}

			return new self($keyType, $this->itemType);
		}

		return $this;
	}

	public function fillKeysArray(Type $valueType): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->fillKeysArray($valueType);
		}

		$itemType = $this->getItemType();
		if ($itemType->isInteger()->no()) {
			$stringKeyType = $itemType->toString();
			if ($stringKeyType instanceof ErrorType) {
				return $stringKeyType;
			}

			return new ArrayType($stringKeyType->toArrayKey(), $valueType);
		}

		return new ArrayType($itemType->toArrayKey(), $valueType);
	}

	public function flipArray(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->flipArray();
		}

		return new self($this->getIterableValueType()->toArrayKey(), $this->getIterableKeyType());
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->intersectKeyArray($otherArraysType);
		}

		$isKeySuperType = $otherArraysType->getIterableKeyType()->isSuperTypeOf($this->getIterableKeyType());
		if ($isKeySuperType->no()) {
			return ConstantArrayTypeBuilder::createEmpty()->getArray();
		}

		if ($isKeySuperType->yes()) {
			return $this;
		}

		$constantArrays = $otherArraysType->getConstantArrays();
		if (count($constantArrays) > 0) {
			// When the other operand is one or more array shapes with a known
			// sealedness, the result is a (possibly unsealed) array shape too:
			// it can only contain the keys present in those shapes, each
			// optional because the general first array may or may not have it.
			$allSealednessKnown = true;
			foreach ($constantArrays as $constantArray) {
				if ($constantArray->isUnsealed()->maybe()) {
					$allSealednessKnown = false;
					break;
				}
			}

			if ($allSealednessKnown) {
				$results = [];
				foreach ($constantArrays as $constantArray) {
					$results[] = $this->intersectConstantArrayShape($constantArray);
				}

				return TypeCombinator::union(...$results);
			}
		}

		return $this->withTypes($otherArraysType->getIterableKeyType(), $this->getIterableValueType());
	}

	private function intersectConstantArrayShape(ConstantArrayType $constantArray): Type
	{
		$builder = ConstantArrayTypeBuilder::createEmpty();
		if ($constantArray->isKeyOrderKnown()) {
			$builder->makeKeyOrderKnown();
		}

		$valueType = $this->getIterableValueType();
		$keyType = $this->getIterableKeyType();
		foreach ($constantArray->getKeyTypes() as $shapeKeyType) {
			if (TypeCombinator::intersect($shapeKeyType, $keyType) instanceof NeverType) {
				continue;
			}
			$builder->setOffsetValueType($shapeKeyType, $valueType, true);
		}

		$unsealed = $constantArray->getUnsealedTypes();
		if ($constantArray->isUnsealed()->yes() && $unsealed !== null) {
			$narrowedUnsealedKey = TypeCombinator::intersect($unsealed[0], $keyType);
			if (!$narrowedUnsealedKey instanceof NeverType) {
				$builder->makeUnsealed($narrowedUnsealedKey, $valueType);
			}
		}

		return $builder->getArray();
	}

	public function popArray(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->popArray();
		}

		return $this;
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->reverseArray($preserveKeys);
		}

		return $this;
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->searchArray($needleType, $strict);
		}

		$strict ??= TrinaryLogic::createMaybe();
		if ($strict->yes() && $this->getIterableValueType()->isSuperTypeOf($needleType)->no()) {
			return new ConstantBooleanType(false);
		}

		return TypeCombinator::union($this->getIterableKeyType(), new ConstantBooleanType(false));
	}

	public function shiftArray(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->shiftArray();
		}

		return $this;
	}

	public function shuffleArray(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->shuffleArray();
		}

		return new IntersectionType([$this->withTypes(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $this->itemType), new AccessoryArrayListType()]);
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->sliceArray($offsetType, $lengthType, $preserveKeys);
		}

		if ((new ConstantIntegerType(0))->isSuperTypeOf($lengthType)->yes()) {
			return new ConstantArrayType([], []);
		}

		if ($preserveKeys->no() && $this->keyType->isInteger()->yes()) {
			return new IntersectionType([$this->withTypes(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $this->itemType), new AccessoryArrayListType()]);
		}

		return $this;
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->spliceArray($offsetType, $lengthType, $replacementType);
		}

		$replacementArrayType = $replacementType->toArray();
		$replacementArrayTypeIsIterableAtLeastOnce = $replacementArrayType->isIterableAtLeastOnce();

		if ((new ConstantIntegerType(0))->isSuperTypeOf($offsetType)->yes() && $lengthType->isNull()->yes() && $replacementArrayTypeIsIterableAtLeastOnce->no()) {
			return new ConstantArrayType([], []);
		}

		$existingArrayKeyType = $this->getIterableKeyType();
		$keyType = TypeTraverser::map($existingArrayKeyType, static function (Type $type, callable $traverse): Type {
			if ($type instanceof UnionType) {
				return $traverse($type);
			}

			if ($type->isInteger()->yes()) {
				return IntegerRangeType::createAllGreaterThanOrEqualTo(0);
			}

			return $type;
		});

		$arrayType = $this->withTypes(
			TypeCombinator::union($keyType, $replacementArrayType->getKeysArray()->getIterableKeyType()),
			TypeCombinator::union($this->getIterableValueType(), $replacementArrayType->getIterableValueType()),
		);

		$accessories = [];
		if ($replacementArrayTypeIsIterableAtLeastOnce->yes()) {
			$accessories[] = new NonEmptyArrayType();
		}
		if ($existingArrayKeyType->isInteger()->yes()) {
			$accessories[] = new AccessoryArrayListType();
		}
		if (count($accessories) > 0) {
			$accessories[] = $arrayType;

			return new IntersectionType($accessories);
		}

		return $arrayType;
	}

	public function makeListMaybe(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->makeListMaybe();
		}

		// `ArrayType` doesn't carry list-ness on its own — that's an
		// `AccessoryArrayListType` in an enclosing `IntersectionType`.
		return $this;
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->truncateListToSize($sizeType);
		}

		[$min, $max] = ConstantArrayType::extractTruncateListBounds($sizeType);

		// `isList()` is deliberately NOT checked here — see the matching
		// note on `ConstantArrayType::truncateListToSize`. The call site
		// has already established outer list-ness.
		if (
			$min === null
			|| $min >= ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT
			|| !$this->getKeyType()->isSuperTypeOf(IntegerRangeType::fromInterval(0, ($max ?? $min) - 1))->yes()
		) {
			return TypeCombinator::intersect($this, new NonEmptyArrayType());
		}

		if ($max !== null) {
			// Bounded range — `ArrayType` doesn't carry per-offset types, so
			// rebuild via the same CAT builder logic as `ConstantArrayType`.
			// The values come from `$this->getOffsetValueType()` (which on a
			// general `ArrayType` collapses to the iterable value type).
			if ($max - $min > ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT) {
				return TypeCombinator::intersect($this, new NonEmptyArrayType());
			}

			$builder = ConstantArrayTypeBuilder::createEmpty();
			for ($i = 0; $i < $min; $i++) {
				$offsetType = new ConstantIntegerType($i);
				$builder->setOffsetValueType($offsetType, $this->getOffsetValueType($offsetType), false);
			}
			for ($i = $min; $i < $max; $i++) {
				$offsetType = new ConstantIntegerType($i);
				$builder->setOffsetValueType($offsetType, $this->getOffsetValueType($offsetType), true);
			}

			$builtArray = $builder->getArray();
			if (!$builder->isList()) {
				$constantArrays = $builtArray->getConstantArrays();
				if (count($constantArrays) === 1) {
					$builtArray = $constantArrays[0]->makeList();
				}
			}

			return $builtArray;
		}

		// Unbounded max on a general `ArrayType` list: we can't enumerate the
		// trailing entries, so anchor the lower bound with
		// `HasOffsetValueType` accessories (skipping offset 0 — already
		// implied by `NonEmptyArrayType`).
		$intersection = [$this, new NonEmptyArrayType()];
		$zero = new ConstantIntegerType(0);
		$added = 0;
		for ($i = 0; $i < $min; $i++) {
			$offsetType = new ConstantIntegerType($i);
			if ($zero->isSuperTypeOf($offsetType)->yes()) {
				continue;
			}
			if ($added > self::TRUNCATE_ACCESSORIES_LIMIT) {
				break;
			}

			$intersection[] = new HasOffsetValueType($offsetType, $this->getOffsetValueType($offsetType));
			$added++;
		}

		return TypeCombinator::intersect(...$intersection);
	}

	public function mapValueType(callable $cb): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->mapValueType($cb);
		}

		return $this->withTypes($this->keyType, $cb($this->getItemType()));
	}

	public function mapKeyType(callable $cb): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->mapKeyType($cb);
		}

		return $this->withTypes($cb($this->keyType), $this->getItemType());
	}

	public function makeAllArrayKeysOptional(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->makeAllArrayKeysOptional();
		}

		// `ArrayType` already models arbitrary key subsets.
		return $this;
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->changeKeyCaseArray($case);
		}

		$newKeyType = TypeTraverser::map($this->keyType, static function (Type $type, callable $traverse) use ($case): Type {
			if ($type instanceof UnionType) {
				return $traverse($type);
			}

			$constantStrings = $type->getConstantStrings();
			if (count($constantStrings) > 0) {
				return TypeCombinator::union(
					...array_map(
						static fn (ConstantStringType $type): Type => self::foldConstantStringKeyCase($type, $case),
						$constantStrings,
					),
				);
			}

			if ($type->isString()->yes()) {
				$types = [new StringType()];
				if ($type->isNonFalsyString()->yes()) {
					$types[] = new AccessoryNonFalsyStringType();
				} elseif ($type->isNonEmptyString()->yes()) {
					$types[] = new AccessoryNonEmptyStringType();
				}
				if ($type->isNumericString()->yes()) {
					$types[] = new AccessoryNumericStringType();
				}
				if ($case === CASE_LOWER) {
					$types[] = new AccessoryLowercaseStringType();
				} elseif ($case === CASE_UPPER) {
					$types[] = new AccessoryUppercaseStringType();
				}

				if (count($types) === 1) {
					return $types[0];
				}
				return new IntersectionType($types);
			}

			return $type;
		});

		return $this->withTypes($newKeyType, $this->getItemType());
	}

	public function filterArrayRemovingFalsey(): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->filterArrayRemovingFalsey();
		}

		$falseyTypes = StaticTypeFactory::falsey();
		$valueType = TypeCombinator::remove($this->getItemType(), $falseyTypes);
		if ($valueType instanceof NeverType) {
			return new ConstantArrayType([], []);
		}

		return $this->withTypes($this->keyType, $valueType);
	}

	private static function foldConstantStringKeyCase(ConstantStringType $type, ?int $case): Type
	{
		if ($case === CASE_LOWER) {
			return new ConstantStringType(strtolower($type->getValue()));
		}
		if ($case === CASE_UPPER) {
			return new ConstantStringType(strtoupper($type->getValue()));
		}

		return TypeCombinator::union(
			new ConstantStringType(strtolower($type->getValue())),
			new ConstantStringType(strtoupper($type->getValue())),
		);
	}

	public function isCallable(): TrinaryLogic
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->isCallable();
		}

		if (!$this->itemType->isString()->no()) {
			return TrinaryLogic::createMaybe();
		}

		// StrictMixedType denies isString() even though it is a supertype of
		// string, so a value of that item type can still be the method name
		// of a callable array.
		if ((new StringType())->isSuperTypeOf($this->itemType)->maybe()) {
			return TrinaryLogic::createMaybe();
		}

		return TrinaryLogic::createNo();
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->getCallableParametersAcceptors($scope);
		}

		if ($this->isCallable()->no()) {
			throw new ShouldNotHappenException();
		}

		return [new TrivialParametersAcceptor()];
	}

	public function toInteger(): Type
	{
		return new UnionType([
			new ConstantIntegerType(0),
			new ConstantIntegerType(1),
		]);
	}

	public function toFloat(): Type
	{
		return new UnionType([
			new ConstantFloatType(0.0),
			new ConstantFloatType(1.0),
		]);
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->inferTemplateTypes($receivedType);
		}

		if ($receivedType instanceof UnionType || $receivedType instanceof IntersectionType) {
			return $receivedType->inferTemplateTypesOn($this);
		}

		if ($receivedType->isArray()->yes()) {
			$keyTypeMap = $this->getIterableKeyType()->inferTemplateTypes($receivedType->getIterableKeyType());
			$itemTypeMap = $this->getItemType()->inferTemplateTypes($receivedType->getIterableValueType());

			return $keyTypeMap->union($itemTypeMap);
		}

		return TemplateTypeMap::createEmpty();
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->getReferencedTemplateTypes($positionVariance);
		}

		$variance = $positionVariance->compose(TemplateTypeVariance::createCovariant());

		return array_merge(
			$this->getIterableKeyType()->getReferencedTemplateTypes($variance),
			$this->getItemType()->getReferencedTemplateTypes($variance),
		);
	}

	public function traverse(callable $cb): Type
	{
		$keyType = $cb($this->keyType);
		$itemType = $cb($this->itemType);

		if ($keyType !== $this->keyType || $itemType !== $this->itemType) {
			if ($keyType instanceof NeverType && $itemType instanceof NeverType) {
				return new ConstantArrayType([], []);
			}

			return $this->withTypes($keyType, $itemType);
		}

		return $this;
	}

	public function toPhpDocNode(): TypeNode
	{
		$declaration = $this->getKeyTemplateDeclaration();
		if ($declaration !== null) {
			[$mainType, $template] = $declaration;

			return new GenericTypeNode(
				new IdentifierTypeNode($mainType),
				[
					new TemplateDeclarationTypeNode($template->getName(), $template->getBound()->toPhpDocNode()),
					$this->itemType->toPhpDocNode(),
				],
				[GenericTypeNode::VARIANCE_INVARIANT, GenericTypeNode::VARIANCE_INVARIANT],
			);
		}

		$isMixedKeyType = MixedType::isBareMixed($this->keyType, VerbosityLevel::value()) && !$this->keyType->isExplicitMixed();
		$isMixedItemType = MixedType::isBareMixed($this->itemType, VerbosityLevel::value()) && !$this->itemType->isExplicitMixed();

		if ($isMixedKeyType) {
			if ($isMixedItemType) {
				return new IdentifierTypeNode('array');
			}

			return new GenericTypeNode(
				new IdentifierTypeNode('array'),
				[
					$this->itemType->toPhpDocNode(),
				],
			);
		}

		return new GenericTypeNode(
			new IdentifierTypeNode('array'),
			[
				$this->keyType->toPhpDocNode(),
				$this->itemType->toPhpDocNode(),
			],
		);
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->toNativePhpTypeNode($position);
		}

		return $position->isArrayAllowed() ? new Identifier('array') : null;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->traverseSimultaneously($right, $cb);
		}

		$keyType = $cb($this->keyType, $right->getIterableKeyType());
		$itemType = $cb($this->itemType, $right->getIterableValueType());

		if ($keyType !== $this->keyType || $itemType !== $this->itemType) {
			if ($keyType instanceof NeverType && $itemType instanceof NeverType) {
				return new ConstantArrayType([], []);
			}

			return $this->withTypes($keyType, $itemType);
		}

		return $this;
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		$boundForm = $this->keyTemplate !== false ? $this->getBoundForm() : null;
		if ($boundForm !== null) {
			return $boundForm->tryRemove($typeToRemove);
		}

		if ($typeToRemove->isSuperTypeOf(new ConstantArrayType([], []))->yes()) {
			return TypeCombinator::intersect($this, new NonEmptyArrayType());
		}

		if ($typeToRemove instanceof NonEmptyArrayType) {
			return new ConstantArrayType([], []);
		}

		if ($typeToRemove instanceof HasOffsetType) {
			return $this->unsetOffset($typeToRemove->getOffsetType());
		}

		if (
			$typeToRemove instanceof HasOffsetValueType
			&& $typeToRemove->getValueType()->isSuperTypeOf($this->itemType)->yes()
		) {
			return $this->unsetOffset($typeToRemove->getOffsetType());
		}

		return null;
	}

	public function getFiniteTypes(): array
	{
		return [];
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return $this->keyType->hasTemplateOrLateResolvableType() || $this->itemType->hasTemplateOrLateResolvableType();
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return $this->keyType->hasUnresolvedTemplateArgumentType() || $this->itemType->hasUnresolvedTemplateArgumentType();
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return null;
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return ArrayAlgebra::tryIntersectArray($this, $otherType);
	}

}
