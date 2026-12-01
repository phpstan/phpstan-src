<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use function count;
use function implode;
use function in_array;
use function sort;
use function spl_object_id;

/**
 * The shapes nested loops nest in each other, by their keys, for
 * RecursiveType::fromNestedShapes(): a shape with the keys of one at the top
 * of the value folds into the value, keeping the values where the nesting ends.
 *
 * @internal
 */
final class NestedShapeFolder
{

	/** @var array<string, true> the keys the shapes nest each other under */
	private array $nestingKeys = [];

	/**
	 * @param array<string, true> $keySets
	 */
	public function __construct(private array $keySets)
	{
	}

	public static function getKeySet(Type $type): ?string
	{
		$type = self::getShape($type);
		if ($type === null) {
			return null;
		}

		$keys = [];
		foreach ($type->getKeyTypes() as $keyType) {
			$keys[] = self::getKey($keyType);
		}
		sort($keys);

		return implode("\0", $keys);
	}

	/** Whether the type is one of the shapes, or a recursive type of them an inner loop made. */
	public function folds(Type $type): bool
	{
		if ($type instanceof RecursiveType) {
			$body = $type->getBody();
			$found = false;
			foreach ($body instanceof UnionType ? $body->getTypes() : [$body] as $member) {
				$keySet = self::getKeySet($member);
				if ($keySet === null) {
					continue;
				}
				if (!isset($this->keySets[$keySet])) {
					return false;
				}
				$found = true;
			}

			return $found;
		}

		$keySet = self::getKeySet($type);

		return $keySet !== null && isset($this->keySets[$keySet]);
	}

	public function collectNestingKeys(Type $type): void
	{
		$this->walk($type, function (string $key, Type $value): void {
			// a reference is a shape the value nests in itself
			if (!$value instanceof RecursiveTypeReference && !$this->folds($value)) {
				return;
			}

			$this->nestingKeys[$key] = true;
		});
	}

	/**
	 * The values under the nesting keys that are not shapes, at every depth.
	 *
	 * @return list<Type>
	 */
	public function getEnds(Type $type): array
	{
		$ends = [];
		if ($type instanceof RecursiveType) {
			$body = $type->getBody();
			foreach ($body instanceof UnionType ? $body->getTypes() : [$body] as $member) {
				if ($member instanceof RecursiveTypeReference || $this->folds($member) || in_array($member, $ends, true)) {
					continue;
				}
				$ends[] = $member;
			}
		}
		$this->walk($type, function (string $key, Type $value) use (&$ends): void {
			if (
				!isset($this->nestingKeys[$key])
				|| $value instanceof RecursiveTypeReference
				|| $this->folds($value)
				|| in_array($value, $ends, true)
			) {
				return;
			}

			$ends[] = $value;
		});

		return $ends;
	}

	/**
	 * The shapes in the values of the shapes in the type, at every depth, with
	 * a recursive type an inner loop made unfolded, so that its references stay bound.
	 *
	 * @return list<Type>
	 */
	public function getNestedShapes(Type $type): array
	{
		$shapes = [];
		$visited = [];
		$this->collectShapes($type, false, $shapes, $visited);

		return $shapes;
	}

	/**
	 * @param list<Type> $shapes
	 * @param array<int, true> $visited the recursive types already unfolded
	 */
	private function collectShapes(Type $type, bool $nested, array &$shapes, array &$visited): void
	{
		if ($type instanceof RecursiveType) {
			if (isset($visited[spl_object_id($type)])) {
				return;
			}
			$visited[spl_object_id($type)] = true;
			$type = $type->unfold();
		}
		if ($type instanceof UnionType) {
			foreach ($type->getTypes() as $member) {
				$this->collectShapes($member, $nested, $shapes, $visited);
			}
			return;
		}
		$shape = self::getShape($type);
		if ($shape === null || !$this->folds($type)) {
			return;
		}
		if ($nested && !in_array($type, $shapes, true)) {
			$shapes[] = $type;
		}
		foreach ($shape->getValueTypes() as $valueType) {
			$this->collectShapes($valueType, true, $shapes, $visited);
		}
	}

	/**
	 * Calls $visit with each key and member of a value of the shapes in the type,
	 * the shapes in their values too, and the members of a recursive type there.
	 *
	 * @param callable(string, Type): void $visit
	 */
	private function walk(Type $type, callable $visit): void
	{
		$visited = [];
		$this->walkShapes($type, $visit, $visited);
	}

	/**
	 * @param callable(string, Type): void $visit
	 * @param array<int, true> $visited the recursive types already walked
	 */
	private function walkShapes(Type $type, callable $visit, array &$visited): void
	{
		if ($type instanceof RecursiveType) {
			if (isset($visited[spl_object_id($type)])) {
				return;
			}
			$visited[spl_object_id($type)] = true;
			$type = $type->getBody();
		}
		foreach ($type instanceof UnionType ? $type->getTypes() : [$type] as $member) {
			$shape = self::getShape($member);
			if ($shape === null || !$this->folds($member)) {
				continue;
			}
			foreach ($shape->getKeyTypes() as $i => $keyType) {
				$this->walkValue(self::getKey($keyType), $shape->getValueTypes()[$i], $visit, $visited);
			}
		}
	}

	/**
	 * @param callable(string, Type): void $visit
	 * @param array<int, true> $visited the recursive types already walked
	 */
	private function walkValue(string $key, Type $value, callable $visit, array &$visited): void
	{
		foreach ($value instanceof UnionType ? $value->getTypes() : [$value] as $member) {
			$visit($key, $member);
			if ($member instanceof RecursiveType) {
				if (isset($visited[spl_object_id($member)])) {
					continue;
				}
				$visited[spl_object_id($member)] = true;
				// what the recursive type holds besides its shapes is there too, like null
				$this->walkValue($key, $member->getBody(), $visit, $visited);
				continue;
			}
			$this->walkShapes($member, $visit, $visited);
		}
	}

	/** The shape the type is, but not a recursive type or its reference, which only unfold to one. */
	private static function getShape(Type $type): ?ConstantArrayType
	{
		if ($type instanceof RecursiveType || $type instanceof RecursiveTypeReference) {
			return null;
		}

		$constantArrays = $type->getConstantArrays();
		if (count($constantArrays) !== 1 || !$type->isConstantArray()->yes()) {
			return null;
		}

		return $constantArrays[0];
	}

	private static function getKey(ConstantIntegerType|ConstantStringType $keyType): string
	{
		return ($keyType instanceof ConstantIntegerType ? 'i' : 's') . $keyType->getValue();
	}

}
