<?php declare(strict_types = 1);

namespace PHPStan\Type\Constant;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_float;
use function is_int;
use function max;
use function min;
use function usort;

/**
 * @api
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ConstantArrayTypeBuilder.cpp')]
final class ConstantArrayTypeBuilder
{

	public const ARRAY_COUNT_LIMIT = 256;
	private const CLOSURES_COUNT_LIMIT = 32;

	private bool $degradeToGeneralArray = false;

	private bool $disableArrayDegradation = false;

	private ?bool $degradeClosures = null;

	private bool $oversized = false;

	private TrinaryLogic $isNonEmpty;

	/** An empty builder does not know in which order its keys come until makeKeyOrderKnown() says so. */
	private bool $keyOrderKnown = false;

	/**
	 * @param list<Type> $keyTypes
	 * @param array<int, Type> $valueTypes
	 * @param list<int> $nextAutoIndexes
	 * @param array<int> $optionalKeys
	 * @param array{Type, Type}|null $unsealed
	 */
	private function __construct(
		private array $keyTypes,
		private array $valueTypes,
		private array $nextAutoIndexes,
		private array $optionalKeys,
		private TrinaryLogic $isList,
		private ?array $unsealed,
	)
	{
		$this->isNonEmpty = TrinaryLogic::createNo();
	}

	/** @var array{array{Type, Type}|null, array{Type, Type}}|null */
	private ?array $unsealedDeclaration = null;

	/**
	 * @return array{Type, Type}|null
	 */
	private function getUnsealedForArray(): ?array
	{
		if ($this->unsealedDeclaration !== null && $this->unsealedDeclaration[0] === $this->unsealed) {
			return $this->unsealedDeclaration[1];
		}

		return $this->unsealed;
	}

	public static function createEmpty(): self
	{
		$unsealed = null;
		if (BleedingEdgeToggle::isBleedingEdge()) {
			$never = new NeverType(true);
			$unsealed = [$never, $never];
		}
		return new self([], [], [0], [], TrinaryLogic::createYes(), $unsealed);
	}

	public static function createFromConstantArray(ConstantArrayType $startArrayType): self
	{
		$builder = new self(
			$startArrayType->getKeyTypes(),
			$startArrayType->getValueTypes(),
			$startArrayType->getNextAutoIndexes(),
			$startArrayType->getOptionalKeys(),
			$startArrayType->isList(),
			$startArrayType->getUnsealedTypes(),
		);
		$builder->isNonEmpty = $startArrayType->isIterableAtLeastOnce();
		$builder->keyOrderKnown = $startArrayType->isKeyOrderKnown();

		// an array built on keeps the unsealed key that declares a template for as long as its extras stay as they are
		$unsealedEntryTypes = ($startArrayType->isUnsealed()->yes() ? $startArrayType->getUnsealedDeclaredTypes() : null);
		if ($unsealedEntryTypes !== null && $unsealedEntryTypes !== $builder->unsealed) {
			$builder->unsealedDeclaration = [$builder->unsealed, $unsealedEntryTypes];
		}

		if (count($startArrayType->getKeyTypes()) > self::ARRAY_COUNT_LIMIT) {
			$builder->degradeToGeneralArray(true);
		}

		return $builder;
	}

	/** The keys come in the order they are set, as in a literal array. */
	public function makeKeyOrderKnown(): void
	{
		$this->keyOrderKnown = true;
	}

	/** The array is built without the order of its keys, as a PHPDoc shape that lists them. */
	public function forgetKeyOrder(): void
	{
		$this->keyOrderKnown = false;
	}

	/**
	 * The keys come in any order, so the array can be a list when they could come in ascending
	 * order, but does not surely come as one.
	 */
	public function forgetListKeyOrder(): void
	{
		// a builder that degrades has keys without a value to sort them by
		if ($this->degradeToGeneralArray) {
			$this->isList = $this->isList->and(TrinaryLogic::createMaybe());
			return;
		}

		/** @var list<ConstantIntegerType|ConstantStringType> $keyTypes */
		$keyTypes = $this->keyTypes;
		$indices = array_keys($keyTypes);
		usort($indices, static fn (int $a, int $b): int => [!is_int($keyTypes[$a]->getValue()), $keyTypes[$a]->getValue()] <=> [!is_int($keyTypes[$b]->getValue()), $keyTypes[$b]->getValue()]);

		$sorted = self::createEmpty();
		foreach ($indices as $i) {
			$sorted->setOffsetValueType($keyTypes[$i], $this->valueTypes[$i], in_array($i, $this->optionalKeys, true));
		}

		// a single key has no order to forget
		$this->isList = count($this->keyTypes) < 2 ? $sorted->isList : $sorted->isList->and(TrinaryLogic::createMaybe());
	}

	public function makeUnsealed(Type $keyType, Type $valueType): void
	{
		$this->setUnsealed([$keyType, $valueType]);
	}

	/**
	 * Keeps the bound form of extras whose key declares a template, and the declared ones for the array it builds.
	 *
	 * @param array{Type, Type} $unsealed
	 */
	private function setUnsealed(array $unsealed): void
	{
		$boundUnsealed = $unsealed[0]->hasTemplateOrLateResolvableType() ? ArrayKeyTemplateHelper::getBoundEntryTypes($unsealed) : $unsealed;
		$this->unsealed = $boundUnsealed;
		$this->unsealedDeclaration = $boundUnsealed !== $unsealed ? [$boundUnsealed, $unsealed] : null;
	}

	/**
	 * Adds unsealed extras on top of the ones the builder already collected
	 * instead of replacing them.
	 *
	 * Offsets the builder could not give a slot of their own (a non-constant
	 * key like `string`) end up in the unsealed extras, so overwriting them
	 * would drop their value type.
	 */
	public function mergeUnsealed(Type $keyType, Type $valueType): void
	{
		if (!$keyType instanceof NeverType) {
			// the keys of the extras do not have to continue the list
			$this->isList = $this->isList->and(TrinaryLogic::createMaybe());
		}

		if ($this->unsealed === null || ($this->unsealed[0] instanceof NeverType && $this->unsealed[0]->isExplicit())) {
			$this->setUnsealed([$keyType, $valueType]);
			return;
		}

		// without a template either side declares, the extras are the union of both
		if ($this->unsealedDeclaration === null && !$keyType->hasTemplateOrLateResolvableType()) {
			$this->unsealed = [
				TypeCombinator::union($this->unsealed[0], $keyType),
				TypeCombinator::union($this->unsealed[1], $valueType),
			];
			return;
		}

		$this->setUnsealed(ArrayKeyTemplateHelper::unionEntryTypes($this->getUnsealedForArray() ?? $this->unsealed, [$keyType, $valueType]));
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $optional = false): void
	{
		if ($offsetType !== null) {
			$offsetType = $offsetType->toArrayKey();
		}

		if ($offsetType === null && count($this->nextAutoIndexes) === 0) {
			return;
		}

		if (!$optional) {
			$this->isNonEmpty = TrinaryLogic::createYes();
		}

		if (!$this->degradeToGeneralArray) {
			if (
				$valueType instanceof ClosureType
				&& $this->degradeClosures !== false
				&& !$this->disableArrayDegradation
			) {
				$numClosures = 1;
				foreach ($this->valueTypes as $innerType) {
					if (!($innerType instanceof ClosureType)) {
						continue;
					}

					$numClosures++;
				}

				if ($numClosures >= self::CLOSURES_COUNT_LIMIT) {
					$this->degradeClosures = true;
					$this->degradeToGeneralArray = true;
					$this->oversized = true;
				}
			}

			if ($offsetType === null) {
				$indexes = count($this->optionalKeys) > 0 ? $this->getPossibleNextAutoIndexes() : $this->nextAutoIndexes;
				$newAutoIndexes = $optional ? $indexes : [];
				$max = max($indexes);
				$min = $max;

				// the indexes below the greatest one that are not a key yet, like 0 in `$a[] = 1` on `array{5?: int}`
				$missingIndexes = [];
				$greatestKey = $max;
				$hasOptional = false;
				if (count($indexes) > 1) {
					$min = min($indexes);
					$greatestKey = $min;
					$missingIndexes = array_fill_keys($indexes, true);
					unset($missingIndexes[$max]);
					foreach ($this->keyTypes as $keyType) {
						if (!$keyType instanceof ConstantIntegerType) {
							continue;
						}

						unset($missingIndexes[$keyType->getValue()]);
						$greatestKey = max($greatestKey, $keyType->getValue());
					}
					$hasOptional = count($missingIndexes) > 0;
				}

				foreach ($this->keyTypes as $i => $keyType) {
					if (!$keyType instanceof ConstantIntegerType) {
						continue;
					}

					if (!in_array($keyType->getValue(), $indexes, true)) {
						continue;
					}

					$this->valueTypes[$i] = TypeCombinator::union($this->valueTypes[$i], $valueType);

					// the item gets this key when it is missing, unless there might be a greater one
					if (!$optional && $keyType->getValue() === $min && ($this->isList->yes() || $min === $greatestKey)) {
						$this->optionalKeys = array_values(array_filter($this->optionalKeys, static fn (int $index): bool => $index !== $i));
					}

					/** @var int|float $newAutoIndex */
					$newAutoIndex = $keyType->getValue() + 1;
					if (!is_float($newAutoIndex)) {
						$newAutoIndexes[] = $newAutoIndex;
					}

					$hasOptional = true;
				}

				foreach (array_keys($missingIndexes) as $index) {
					$this->keyTypes[] = new ConstantIntegerType($index);
					$this->valueTypes[] = $valueType;
					$this->optionalKeys[] = count($this->keyTypes) - 1;
					$newAutoIndexes[] = $index + 1;
				}

				$this->keyTypes[] = new ConstantIntegerType($max);
				$this->valueTypes[] = $valueType;

				/** @var int|float $newAutoIndex */
				$newAutoIndex = $max + 1;
				if (!is_float($newAutoIndex)) {
					$newAutoIndexes[] = $newAutoIndex;
				}

				$this->nextAutoIndexes = array_values(array_unique($newAutoIndexes));

				if ($optional || $hasOptional) {
					$this->optionalKeys[] = count($this->keyTypes) - 1;
				}

				if (
					!$this->disableArrayDegradation
					&& count($this->keyTypes) > self::ARRAY_COUNT_LIMIT
				) {
					$this->degradeToGeneralArray = true;
					$this->oversized = true;
				}

				return;
			}

			if ($offsetType instanceof ConstantIntegerType || $offsetType instanceof ConstantStringType) {
				/** @var ConstantIntegerType|ConstantStringType $keyType */
				foreach ($this->keyTypes as $i => $keyType) {
					if ($keyType->getValue() !== $offsetType->getValue()) {
						continue;
					}

					if ($optional) {
						$valueType = TypeCombinator::union($valueType, $this->valueTypes[$i]);
					}

					$this->valueTypes[$i] = $valueType;

					if (!$optional) {
						$this->optionalKeys = array_values(array_filter($this->optionalKeys, static fn (int $index): bool => $index !== $i));
						if ($keyType instanceof ConstantIntegerType) {
							$this->nextAutoIndexes = array_values(array_filter($this->nextAutoIndexes, static fn (int $index) => $index > $keyType->getValue()));
						}
					}
					return;
				}

				$this->keyTypes[] = $offsetType;
				$this->valueTypes[] = $valueType;

				if ($offsetType instanceof ConstantIntegerType) {
					if (count($this->nextAutoIndexes) > 0) {
						$min = min($this->nextAutoIndexes);
						$max = max($this->nextAutoIndexes);
						$offsetValue = $offsetType->getValue();
						if ($offsetValue >= 0) {
							if ($offsetValue > $max) {
								$this->markNonListKey($optional);
							} elseif ($offsetValue > $min) {
								$this->isList = $this->isList->and(TrinaryLogic::createMaybe());
							} elseif ($min !== $max) {
								// a key after the set one, like `$a[1]` on `array{0: int, 2?: int}`, is there only when
								// the array is not a list; with one next index, every key is below it
								foreach ($this->keyTypes as $keyType) {
									if ($keyType instanceof ConstantIntegerType && $keyType->getValue() <= $offsetValue) {
										continue;
									}
									$this->isList = $this->isList->and(TrinaryLogic::createMaybe());
									break;
								}
							}
						} else {
							$this->markNonListKey($optional);
						}

						if ($offsetValue >= $max) {
							/** @var int|float $newAutoIndex */
							$newAutoIndex = $offsetValue + 1;
							if (is_float($newAutoIndex)) {
								if (!$optional) {
									$this->nextAutoIndexes = [];
								}
							} elseif (!$optional) {
								$this->nextAutoIndexes = [$newAutoIndex];
							} else {
								$this->nextAutoIndexes[] = $newAutoIndex;
							}
						}
					} else {
						$this->markNonListKey($optional);
					}
				} else {
					$this->markNonListKey($optional);
				}

				if ($optional) {
					$this->optionalKeys[] = count($this->keyTypes) - 1;
				}

				if (
					!$this->disableArrayDegradation
					&& count($this->keyTypes) > self::ARRAY_COUNT_LIMIT
				) {
					$this->degradeToGeneralArray = true;
					$this->oversized = true;
				}

				return;
			}

			$scalarTypes = $offsetType->toArrayKey()->getConstantScalarTypes();
			if (count($scalarTypes) === 0) {
				$integerRanges = TypeUtils::getIntegerRanges($offsetType);
				if (count($integerRanges) > 0) {
					foreach ($integerRanges as $integerRange) {
						$finiteTypes = $integerRange->getFiniteTypes();
						if (count($finiteTypes) === 0) {
							break;
						}

						foreach ($finiteTypes as $finiteType) {
							$scalarTypes[] = $finiteType;
						}
					}
				}
			}
			if (count($scalarTypes) > 0 && count($scalarTypes) < self::ARRAY_COUNT_LIMIT) {
				$valueTypes = $this->valueTypes;
				$unmatchedScalars = [];
				foreach ($scalarTypes as $scalarType) {
					$offsetMatch = false;

					/** @var ConstantIntegerType|ConstantStringType $keyType */
					foreach ($this->keyTypes as $i => $keyType) {
						if ($keyType->getValue() !== $scalarType->getValue()) {
							continue;
						}

						if (!$optional && in_array($i, $this->optionalKeys, true)) {
							$valueTypes[$i] = $valueType;
						} else {
							$valueTypes[$i] = TypeCombinator::union($valueTypes[$i], $valueType);
						}
						$offsetMatch = true;
					}

					if ($offsetMatch) {
						continue;
					}

					$unmatchedScalars[] = $scalarType;
				}

				$this->valueTypes = $valueTypes;

				if (count($unmatchedScalars) === 0) {
					return;
				}

				foreach ($unmatchedScalars as $scalarType) {
					$this->keyTypes[] = $scalarType;
					$this->valueTypes[] = $valueType;
					$this->optionalKeys[] = count($this->keyTypes) - 1;

					if (!($scalarType instanceof ConstantIntegerType)) {
						continue;
					}

					if (count($this->nextAutoIndexes) === 0) {
						continue;
					}

					$max = max($this->nextAutoIndexes);
					$offsetValue = $scalarType->getValue();
					if ($offsetValue < $max) {
						continue;
					}

					/** @var int|float $newAutoIndex */
					$newAutoIndex = $offsetValue + 1;
					if (is_float($newAutoIndex)) {
						continue;
					}
					$this->nextAutoIndexes[] = $newAutoIndex;
				}

				$this->isList = TrinaryLogic::createNo();

				if (
					!$this->disableArrayDegradation
					&& count($this->keyTypes) > self::ARRAY_COUNT_LIMIT
				) {
					$this->degradeToGeneralArray = true;
					$this->oversized = true;
				}

				return;
			}

			$this->isList = TrinaryLogic::createNo();

			// If the builder is already unsealed (e.g. fresh bleeding-edge
			// builder, or a PHPDoc shape like `array{a: int, ...<int, T>}`),
			// fold the unknown offset/value into the existing unsealed
			// extras instead of dropping per-key precision by degrading to a
			// general array. The actual decision between unsealed
			// ConstantArrayType and general ArrayType is then made in
			// getArray() based on whether any constant keys ended up
			// alongside these extras.
			if ($this->unsealed !== null) {
				// Existing keys whose value the new offset could overwrite
				// must widen to a union of (existing, new) — the assignment
				// might or might not have hit them.
				$residualOffset = $offsetType;
				foreach ($this->keyTypes as $i => $keyType) {
					if ($offsetType->isSuperTypeOf($keyType)->no()) {
						continue;
					}
					$this->valueTypes[$i] = TypeCombinator::union($this->valueTypes[$i], $valueType);
					$residualOffset = TypeCombinator::remove($residualOffset, $keyType);
				}

				if ($residualOffset instanceof NeverType) {
					return;
				}

				[$existingKey, $existingValue] = $this->unsealed;
				$isExplicitNever = $existingKey instanceof NeverType && $existingKey->isExplicit();
				if ($isExplicitNever) {
					$this->unsealed = [$residualOffset, $valueType];
				} else {
					$this->unsealed = [
						TypeCombinator::union($existingKey, $residualOffset),
						TypeCombinator::union($existingValue, $valueType),
					];
				}
				return;
			}
		}

		if ($offsetType === null) {
			$offsetType = TypeCombinator::union(...array_map(static fn (int $index) => new ConstantIntegerType($index), $this->nextAutoIndexes));
		} else {
			$this->isList = TrinaryLogic::createNo();
		}

		$this->keyTypes[] = $offsetType;
		$this->valueTypes[] = $valueType;
		if ($optional) {
			$this->optionalKeys[] = count($this->keyTypes) - 1;
		}
		$this->degradeToGeneralArray = true;
	}

	/**
	 * A union of shapes keeps only one of them when it covers the others, and with it only its
	 * next indexes. So the ones that follow from leaving out the greatest optional keys are added.
	 *
	 * @return non-empty-list<int>
	 */
	private function getPossibleNextAutoIndexes(): array
	{
		$indexes = $this->nextAutoIndexes;
		if (count($indexes) === 0) {
			throw new ShouldNotHappenException();
		}

		$optionalKeys = array_fill_keys($this->optionalKeys, true);
		$integerKeys = [];
		$greatestRequired = -1;
		foreach ($this->keyTypes as $i => $keyType) {
			if (!$keyType instanceof ConstantIntegerType || $keyType->getValue() < 0) {
				continue;
			}

			$integerKeys[] = $keyType->getValue();
			if (isset($optionalKeys[$i])) {
				continue;
			}

			$greatestRequired = max($greatestRequired, $keyType->getValue());
		}

		if (count($integerKeys) === 0) {
			return $indexes;
		}

		$greatest = max($integerKeys);
		if ($greatestRequired === -1) {
			$indexes[] = 0;
		}
		foreach ($integerKeys as $key) {
			if ($key < $greatestRequired || $key === $greatest) {
				continue;
			}

			$indexes[] = $key + 1;
		}

		return array_values(array_unique($indexes));
	}

	/**
	 * Record adding a key incompatible with list ordering. A required key breaks
	 * list-ness; an optional one only degrades Yes to Maybe (No stays No), since
	 * the array is still a list when the key is absent.
	 */
	private function markNonListKey(bool $optional): void
	{
		$this->isList = $optional
			? $this->isList->and(TrinaryLogic::createMaybe())
			: TrinaryLogic::createNo();
	}

	public function degradeToGeneralArray(bool $oversized = false): void
	{
		if ($this->disableArrayDegradation) {
			throw new ShouldNotHappenException();
		}

		$this->degradeToGeneralArray = true;
		$this->oversized = $this->oversized || $oversized;
	}

	public function disableClosureDegradation(): void
	{
		$this->degradeClosures = false;
	}

	public function disableArrayDegradation(): void
	{
		$this->degradeToGeneralArray = false;
		$this->oversized = false;
		$this->disableArrayDegradation = true;
	}

	public function getArray(): Type
	{
		$keyTypesCount = count($this->keyTypes);
		$isList = $this->getListness();
		if ($keyTypesCount === 0) {
			if ($this->unsealed !== null) {
				$isExplicitNever = $this->unsealed[0] instanceof NeverType && $this->unsealed[0]->isExplicit();
				if (!$isExplicitNever) {
					[$unsealedKey, $unsealedValue] = $this->getUnsealedForArray() ?? $this->unsealed;
					$arrayType = new ArrayType($unsealedKey, $unsealedValue);
					if ($this->isNonEmpty->yes()) {
						return TypeCombinator::intersect($arrayType, new NonEmptyArrayType());
					}
					return $arrayType;
				}
			}
			return new ConstantArrayType([], [], unsealed: $this->getUnsealedForArray());
		}

		if (!$this->degradeToGeneralArray) {
			/** @var list<ConstantIntegerType|ConstantStringType> $keyTypes */
			$keyTypes = $this->keyTypes;
			$array = new ConstantArrayType($keyTypes, $this->valueTypes, $this->nextAutoIndexes, $this->optionalKeys, $isList, $this->getUnsealedForArray(), $this->keyOrderKnown);
			if ($this->isNonEmpty->yes() && !$array->isIterableAtLeastOnce()->yes()) {
				return TypeCombinator::intersect($array, new NonEmptyArrayType());
			}
			return $array;
		}

		if ($this->degradeClosures === true) {
			$itemTypes = [];
			$itemTypes[] = new CallableType();
			foreach ($this->valueTypes as $valueType) {
				if ($valueType instanceof ClosureType) {
					continue;
				}
				$itemTypes[] = $valueType;
			}
		} else {
			$itemTypes = $this->valueTypes;
		}

		$keyTypesForArray = $this->keyTypes;
		// Real unsealed extras describe additional key/value pairs that
		// belong in the degraded `ArrayType`'s key/value unions too —
		// otherwise the degraded type silently drops them.
		if ($this->unsealed !== null) {
			[$unsealedKey, $unsealedValue] = $this->unsealed;
			$isExplicitNever = $unsealedKey instanceof NeverType && $unsealedKey->isExplicit();
			if (!$isExplicitNever) {
				$keyTypesForArray[] = $unsealedKey;
				$itemTypes[] = $unsealedValue;
			}
		}

		$array = new ArrayType(
			TypeCombinator::union(...$keyTypesForArray),
			TypeCombinator::union(...$itemTypes),
		);

		$types = [];
		if ($this->isNonEmpty->yes() || count($this->optionalKeys) < $keyTypesCount) {
			$types[] = new NonEmptyArrayType();
		}

		if ($this->oversized) {
			$types[] = new OversizedArrayType();
		}

		if ($isList->yes()) {
			$types[] = new AccessoryArrayListType();
		}

		if (count($types) === 0) {
			return $array;
		}

		return new IntersectionType([$array, ...$types]);
	}

	public function isList(): bool
	{
		return $this->getListness()->yes();
	}

	private function getListness(): TrinaryLogic
	{
		// keys set in no known order do not say they come as a list, only that they can
		if (!$this->keyOrderKnown && count($this->keyTypes) > 1 && BleedingEdgeToggle::isBleedingEdge()) {
			return $this->isList->and(TrinaryLogic::createMaybe());
		}

		return $this->isList;
	}

}
