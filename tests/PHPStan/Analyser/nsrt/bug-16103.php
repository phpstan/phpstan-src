<?php declare(strict_types = 1);

namespace Bug16103;

use function PHPStan\Testing\assertType;
use function property_exists;

class Entity
{

}

final class Pivot
{

}

interface EntityInterface
{

}

final class MagicEntity
{

	/** @return mixed */
	public function __get(string $name)
	{
		return null;
	}

}

/** @param Entity&object{pivot?: Pivot} $entity */
function optionalIntersection(Entity $entity): ?Pivot
{
	assertType('Bug16103\Entity&object{pivot?: Bug16103\Pivot}', $entity);

	if (!isset($entity->pivot)) {
		return null;
	}

	assertType('Bug16103\Entity&object{pivot: Bug16103\Pivot}', $entity);
	assertType('Bug16103\Pivot', $entity->pivot);
	return $entity->pivot;
}

/** @param Entity&object{pivot?: Pivot} $entity */
function optionalIntersectionPropertyExists(Entity $entity): ?Pivot
{
	assertType('Bug16103\Entity&object{pivot?: Bug16103\Pivot}', $entity);

	if (!property_exists($entity, 'pivot')) {
		return null;
	}

	assertType('Bug16103\Entity&object{pivot: Bug16103\Pivot}', $entity);
	assertType('Bug16103\Pivot', $entity->pivot);
	return $entity->pivot;
}

/** @param Entity&object{pivot?: Pivot} $entity */
function optionalIntersectionCoalesce(Entity $entity): ?Pivot
{
	assertType('Bug16103\Pivot|null', $entity->pivot ?? null);
	return $entity->pivot ?? null;
}

/** @param EntityInterface&object{pivot?: Pivot} $entity */
function optionalIntersectionInterface(EntityInterface $entity): ?Pivot
{
	assertType('Bug16103\EntityInterface&object{pivot?: Bug16103\Pivot}', $entity);

	if (!isset($entity->pivot)) {
		return null;
	}

	assertType('Bug16103\EntityInterface&object{pivot: Bug16103\Pivot}', $entity);
	assertType('Bug16103\Pivot', $entity->pivot);
	return $entity->pivot;
}

/** @param MagicEntity&object{pivot?: Pivot} $entity */
function optionalIntersectionMagicFinal(MagicEntity $entity): ?Pivot
{
	assertType('Bug16103\MagicEntity&object{pivot?: Bug16103\Pivot}', $entity);

	if (!isset($entity->pivot)) {
		return null;
	}

	assertType('Bug16103\MagicEntity&object{pivot: Bug16103\Pivot}', $entity);
	assertType('Bug16103\Pivot', $entity->pivot);
	return $entity->pivot;
}
