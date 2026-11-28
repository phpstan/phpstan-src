<?php declare(strict_types = 1);

namespace Bug12674;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TResult
 */
abstract class Relation {}

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TResult = ?TRelatedModel
 * @extends Relation<TRelatedModel, TDeclaringModel, TResult>
 */
class BelongsTo extends Relation{}

abstract class Model
{
	/**
	 * @template TRelatedModel of Model
	 * @param class-string<TRelatedModel> $model
	 * @return BelongsTo<TRelatedModel, $this>
	 */
	protected function belongsTo(string $model): BelongsTo
	{
		return new BelongsTo(); // @phpstan-ignore return.type
	}
	
	/**
	 * @template T of Model
	 * @param class-string<T> $model
	 * @return BelongsTo<T, $this>
	 */
	protected function belongsTo2(string $model): BelongsTo
	{
		return new BelongsTo(); // @phpstan-ignore return.type
	}
}

class User extends Model {}


class Car extends Model
{
	/** @return BelongsTo<User, $this> */
	public function owner(): BelongsTo
	{
		return $this->belongsTo(User::class);
	}

	/** @return BelongsTo<User, $this> */
	public function owner2(): BelongsTo
	{
		return $this->belongsTo2(User::class);
	}
}
