<?php declare(strict_types = 1);

namespace CovariantBoundTypeArguments;

class Entity {}

class SubEntity extends Entity {}

/** @template TElement of Entity */
class EntityCollection {}

/**
 * @template TElement of Entity
 * @extends EntityCollection<TElement>
 */
class EntitySearchResult extends EntityCollection {}

/** @template-covariant TElement of Entity */
class CovariantCollection {}

/** @template TEntityCollection of EntityCollection */
class EntityRepository {}

/**
 * @param EntityCollection<*> $star
 * @param EntitySearchResult<*> $searchResult
 * @param CovariantCollection<*> $covariantStar
 */
function doFoo(object $repository, EntityCollection $star, EntitySearchResult $searchResult, CovariantCollection $covariantStar, EntityCollection $raw): void
{
	assert($repository instanceof EntityRepository);
	anyRepository($repository);
	anyCollection($star);
	anyCollection($searchResult);
	anyCovariantCollection($covariantStar);
	anyCollection($raw);

	invariantCollection($star);
	subEntityCollection($star);
}

/** @param EntityRepository<covariant EntityCollection<covariant Entity>> $repository */
function anyRepository(EntityRepository $repository): void {}

/** @param EntityCollection<covariant Entity> $collection */
function anyCollection(EntityCollection $collection): void {}

/** @param CovariantCollection<Entity> $collection */
function anyCovariantCollection(CovariantCollection $collection): void {}

/** @param EntityCollection<Entity> $collection */
function invariantCollection(EntityCollection $collection): void {}

/** @param EntityCollection<covariant SubEntity> $collection */
function subEntityCollection(EntityCollection $collection): void {}
