<?php // lint >= 8.1

declare(strict_types = 1);

namespace IntersectionMemberSignatures;

class Entity
{
}

class CreateParams
{
}

/** @template T of Entity */
interface CreateHook
{
	/** @param T $entity */
	public function process(Entity $entity, CreateParams $params): void;
}

/** @template T of Entity */
interface SaveHook
{
	/** @param T $entity */
	public function process(Entity $entity): void;
}

/**
 * @param list<CreateHook<Entity>|SaveHook<Entity>> $hooks
 */
function processHooks(array $hooks, Entity $entity, CreateParams $params): void
{
	foreach ($hooks as $hook) {
		if ($hook instanceof SaveHook) {
			$hook->process($entity);

			continue;
		}

		$hook->process($entity, $params);
	}
}

/**
 * @param CreateHook<Entity>&SaveHook<Entity> $hook
 */
function intersection($hook, Entity $entity, CreateParams $params): void
{
	$hook->process($entity);
	$hook->process($entity, $params);
	$hook->process();
	$hook->process($params);
}

interface TakesInt
{
	public function take(int $value): void;
}

interface TakesString
{
	public function take(string $value): void;
}

function differentTypes(TakesInt&TakesString $taker): void
{
	$taker->take(1);
	$taker->take('a');
	$taker->take(1.5);
}
