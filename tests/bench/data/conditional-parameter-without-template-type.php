<?php declare(strict_types = 1);

/*
 * instructions: 3.956B
 * cycles: 5.133B
 * memory: 13.53MiB
 */

namespace ConditionalParameterWithoutTemplateType;

use Closure;

final class QueryBuilder
{

}

/**
 * The conditional type of $column has no template type in it once TModel is known,
 * like the one of Eloquent's Builder in Larastan.
 *
 * @template TModel of object
 */
final class Builder
{

	/**
	 * @param (Closure(($operator is null ? Builder<TModel> : QueryBuilder)): mixed)|string|array<mixed> $column
	 * @param mixed $operator
	 * @param mixed $value
	 * @return $this
	 */
	public function where($column, $operator = null, $value = null, string $boolean = 'and')
	{
		return $this;
	}

	/**
	 * @param (Closure(($operator is null ? Builder<TModel> : QueryBuilder)): mixed)|string|array<mixed> $column
	 * @param mixed $operator
	 * @param mixed $value
	 * @return $this
	 */
	public function orWhere($column, $operator = null, $value = null)
	{
		return $this;
	}

}

final class Account
{

}

final class Contact
{

}

final class Vault
{

}

final class Group
{

}

final class Reminder
{

}

final class LifeEvent
{

}

final class Label
{

}

final class Company
{

}

final class Note
{

}

final class Task
{

}

/**
 * @param Builder<Account> $query
 */
function filterAccount(Builder $query, int $id, string $name): void
{
	$query
		->where('vault_id', $id)
		->where('account_id', '>=', $id)
		->where('listed', true)
		->where('first_name', 'like', $name)
		->orWhere('last_name', $name)
		->where('nickname', '!=', $name)
		->where('created_at', '<', $id)
		->orWhere('updated_at', $id)
		->where('position', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('type', $name)->orWhere('vault_id', '!=', $id);
		})
		->where('account_id', $id)
		->where('listed', '>=', $id)
		->where('first_name', true)
		->where('last_name', 'like', $name)
		->orWhere('nickname', $name)
		->where('created_at', '!=', $name)
		->where('updated_at', '<', $id)
		->orWhere('position', $id)
		->where('type', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('vault_id', $name)->orWhere('account_id', '!=', $id);
		})
		->where('listed', $id)
		->where('first_name', '>=', $id)
		->where('last_name', true)
		->where('nickname', 'like', $name)
		->orWhere('created_at', $name)
		->where('updated_at', '!=', $name)
		->where('position', '<', $id)
		->orWhere('type', $id)
		->where('vault_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('account_id', $name)->orWhere('listed', '!=', $id);
		})
		->where('first_name', $id)
		->where('last_name', '>=', $id)
		->where('nickname', true)
		->where('created_at', 'like', $name)
		->orWhere('updated_at', $name)
		->where('position', '!=', $name)
		->where('type', '<', $id)
		->orWhere('vault_id', $id)
		->where('account_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('listed', $name)->orWhere('first_name', '!=', $id);
		})
		->where('last_name', $id)
		->where('nickname', '>=', $id)
		->where('created_at', true)
		->where('updated_at', 'like', $name)
		->orWhere('position', $name)
		->where('type', '!=', $name)
		->where('vault_id', '<', $id)
		->orWhere('account_id', $id)
		->where('listed', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('first_name', $name)->orWhere('last_name', '!=', $id);
		});
}

/**
 * @param Builder<Contact> $query
 */
function filterContact(Builder $query, int $id, string $name): void
{
	$query
		->where('account_id', $id)
		->where('listed', '>=', $id)
		->where('first_name', true)
		->where('last_name', 'like', $name)
		->orWhere('nickname', $name)
		->where('created_at', '!=', $name)
		->where('updated_at', '<', $id)
		->orWhere('position', $id)
		->where('type', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('vault_id', $name)->orWhere('account_id', '!=', $id);
		})
		->where('listed', $id)
		->where('first_name', '>=', $id)
		->where('last_name', true)
		->where('nickname', 'like', $name)
		->orWhere('created_at', $name)
		->where('updated_at', '!=', $name)
		->where('position', '<', $id)
		->orWhere('type', $id)
		->where('vault_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('account_id', $name)->orWhere('listed', '!=', $id);
		})
		->where('first_name', $id)
		->where('last_name', '>=', $id)
		->where('nickname', true)
		->where('created_at', 'like', $name)
		->orWhere('updated_at', $name)
		->where('position', '!=', $name)
		->where('type', '<', $id)
		->orWhere('vault_id', $id)
		->where('account_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('listed', $name)->orWhere('first_name', '!=', $id);
		})
		->where('last_name', $id)
		->where('nickname', '>=', $id)
		->where('created_at', true)
		->where('updated_at', 'like', $name)
		->orWhere('position', $name)
		->where('type', '!=', $name)
		->where('vault_id', '<', $id)
		->orWhere('account_id', $id)
		->where('listed', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('first_name', $name)->orWhere('last_name', '!=', $id);
		})
		->where('nickname', $id)
		->where('created_at', '>=', $id)
		->where('updated_at', true)
		->where('position', 'like', $name)
		->orWhere('type', $name)
		->where('vault_id', '!=', $name)
		->where('account_id', '<', $id)
		->orWhere('listed', $id)
		->where('first_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('last_name', $name)->orWhere('nickname', '!=', $id);
		});
}

/**
 * @param Builder<Vault> $query
 */
function filterVault(Builder $query, int $id, string $name): void
{
	$query
		->where('listed', $id)
		->where('first_name', '>=', $id)
		->where('last_name', true)
		->where('nickname', 'like', $name)
		->orWhere('created_at', $name)
		->where('updated_at', '!=', $name)
		->where('position', '<', $id)
		->orWhere('type', $id)
		->where('vault_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('account_id', $name)->orWhere('listed', '!=', $id);
		})
		->where('first_name', $id)
		->where('last_name', '>=', $id)
		->where('nickname', true)
		->where('created_at', 'like', $name)
		->orWhere('updated_at', $name)
		->where('position', '!=', $name)
		->where('type', '<', $id)
		->orWhere('vault_id', $id)
		->where('account_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('listed', $name)->orWhere('first_name', '!=', $id);
		})
		->where('last_name', $id)
		->where('nickname', '>=', $id)
		->where('created_at', true)
		->where('updated_at', 'like', $name)
		->orWhere('position', $name)
		->where('type', '!=', $name)
		->where('vault_id', '<', $id)
		->orWhere('account_id', $id)
		->where('listed', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('first_name', $name)->orWhere('last_name', '!=', $id);
		})
		->where('nickname', $id)
		->where('created_at', '>=', $id)
		->where('updated_at', true)
		->where('position', 'like', $name)
		->orWhere('type', $name)
		->where('vault_id', '!=', $name)
		->where('account_id', '<', $id)
		->orWhere('listed', $id)
		->where('first_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('last_name', $name)->orWhere('nickname', '!=', $id);
		})
		->where('created_at', $id)
		->where('updated_at', '>=', $id)
		->where('position', true)
		->where('type', 'like', $name)
		->orWhere('vault_id', $name)
		->where('account_id', '!=', $name)
		->where('listed', '<', $id)
		->orWhere('first_name', $id)
		->where('last_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('nickname', $name)->orWhere('created_at', '!=', $id);
		});
}

/**
 * @param Builder<Group> $query
 */
function filterGroup(Builder $query, int $id, string $name): void
{
	$query
		->where('first_name', $id)
		->where('last_name', '>=', $id)
		->where('nickname', true)
		->where('created_at', 'like', $name)
		->orWhere('updated_at', $name)
		->where('position', '!=', $name)
		->where('type', '<', $id)
		->orWhere('vault_id', $id)
		->where('account_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('listed', $name)->orWhere('first_name', '!=', $id);
		})
		->where('last_name', $id)
		->where('nickname', '>=', $id)
		->where('created_at', true)
		->where('updated_at', 'like', $name)
		->orWhere('position', $name)
		->where('type', '!=', $name)
		->where('vault_id', '<', $id)
		->orWhere('account_id', $id)
		->where('listed', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('first_name', $name)->orWhere('last_name', '!=', $id);
		})
		->where('nickname', $id)
		->where('created_at', '>=', $id)
		->where('updated_at', true)
		->where('position', 'like', $name)
		->orWhere('type', $name)
		->where('vault_id', '!=', $name)
		->where('account_id', '<', $id)
		->orWhere('listed', $id)
		->where('first_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('last_name', $name)->orWhere('nickname', '!=', $id);
		})
		->where('created_at', $id)
		->where('updated_at', '>=', $id)
		->where('position', true)
		->where('type', 'like', $name)
		->orWhere('vault_id', $name)
		->where('account_id', '!=', $name)
		->where('listed', '<', $id)
		->orWhere('first_name', $id)
		->where('last_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('nickname', $name)->orWhere('created_at', '!=', $id);
		})
		->where('updated_at', $id)
		->where('position', '>=', $id)
		->where('type', true)
		->where('vault_id', 'like', $name)
		->orWhere('account_id', $name)
		->where('listed', '!=', $name)
		->where('first_name', '<', $id)
		->orWhere('last_name', $id)
		->where('nickname', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('created_at', $name)->orWhere('updated_at', '!=', $id);
		});
}

/**
 * @param Builder<Reminder> $query
 */
function filterReminder(Builder $query, int $id, string $name): void
{
	$query
		->where('last_name', $id)
		->where('nickname', '>=', $id)
		->where('created_at', true)
		->where('updated_at', 'like', $name)
		->orWhere('position', $name)
		->where('type', '!=', $name)
		->where('vault_id', '<', $id)
		->orWhere('account_id', $id)
		->where('listed', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('first_name', $name)->orWhere('last_name', '!=', $id);
		})
		->where('nickname', $id)
		->where('created_at', '>=', $id)
		->where('updated_at', true)
		->where('position', 'like', $name)
		->orWhere('type', $name)
		->where('vault_id', '!=', $name)
		->where('account_id', '<', $id)
		->orWhere('listed', $id)
		->where('first_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('last_name', $name)->orWhere('nickname', '!=', $id);
		})
		->where('created_at', $id)
		->where('updated_at', '>=', $id)
		->where('position', true)
		->where('type', 'like', $name)
		->orWhere('vault_id', $name)
		->where('account_id', '!=', $name)
		->where('listed', '<', $id)
		->orWhere('first_name', $id)
		->where('last_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('nickname', $name)->orWhere('created_at', '!=', $id);
		})
		->where('updated_at', $id)
		->where('position', '>=', $id)
		->where('type', true)
		->where('vault_id', 'like', $name)
		->orWhere('account_id', $name)
		->where('listed', '!=', $name)
		->where('first_name', '<', $id)
		->orWhere('last_name', $id)
		->where('nickname', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('created_at', $name)->orWhere('updated_at', '!=', $id);
		})
		->where('position', $id)
		->where('type', '>=', $id)
		->where('vault_id', true)
		->where('account_id', 'like', $name)
		->orWhere('listed', $name)
		->where('first_name', '!=', $name)
		->where('last_name', '<', $id)
		->orWhere('nickname', $id)
		->where('created_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('updated_at', $name)->orWhere('position', '!=', $id);
		});
}

/**
 * @param Builder<LifeEvent> $query
 */
function filterLifeEvent(Builder $query, int $id, string $name): void
{
	$query
		->where('nickname', $id)
		->where('created_at', '>=', $id)
		->where('updated_at', true)
		->where('position', 'like', $name)
		->orWhere('type', $name)
		->where('vault_id', '!=', $name)
		->where('account_id', '<', $id)
		->orWhere('listed', $id)
		->where('first_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('last_name', $name)->orWhere('nickname', '!=', $id);
		})
		->where('created_at', $id)
		->where('updated_at', '>=', $id)
		->where('position', true)
		->where('type', 'like', $name)
		->orWhere('vault_id', $name)
		->where('account_id', '!=', $name)
		->where('listed', '<', $id)
		->orWhere('first_name', $id)
		->where('last_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('nickname', $name)->orWhere('created_at', '!=', $id);
		})
		->where('updated_at', $id)
		->where('position', '>=', $id)
		->where('type', true)
		->where('vault_id', 'like', $name)
		->orWhere('account_id', $name)
		->where('listed', '!=', $name)
		->where('first_name', '<', $id)
		->orWhere('last_name', $id)
		->where('nickname', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('created_at', $name)->orWhere('updated_at', '!=', $id);
		})
		->where('position', $id)
		->where('type', '>=', $id)
		->where('vault_id', true)
		->where('account_id', 'like', $name)
		->orWhere('listed', $name)
		->where('first_name', '!=', $name)
		->where('last_name', '<', $id)
		->orWhere('nickname', $id)
		->where('created_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('updated_at', $name)->orWhere('position', '!=', $id);
		})
		->where('type', $id)
		->where('vault_id', '>=', $id)
		->where('account_id', true)
		->where('listed', 'like', $name)
		->orWhere('first_name', $name)
		->where('last_name', '!=', $name)
		->where('nickname', '<', $id)
		->orWhere('created_at', $id)
		->where('updated_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('position', $name)->orWhere('type', '!=', $id);
		});
}

/**
 * @param Builder<Label> $query
 */
function filterLabel(Builder $query, int $id, string $name): void
{
	$query
		->where('created_at', $id)
		->where('updated_at', '>=', $id)
		->where('position', true)
		->where('type', 'like', $name)
		->orWhere('vault_id', $name)
		->where('account_id', '!=', $name)
		->where('listed', '<', $id)
		->orWhere('first_name', $id)
		->where('last_name', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('nickname', $name)->orWhere('created_at', '!=', $id);
		})
		->where('updated_at', $id)
		->where('position', '>=', $id)
		->where('type', true)
		->where('vault_id', 'like', $name)
		->orWhere('account_id', $name)
		->where('listed', '!=', $name)
		->where('first_name', '<', $id)
		->orWhere('last_name', $id)
		->where('nickname', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('created_at', $name)->orWhere('updated_at', '!=', $id);
		})
		->where('position', $id)
		->where('type', '>=', $id)
		->where('vault_id', true)
		->where('account_id', 'like', $name)
		->orWhere('listed', $name)
		->where('first_name', '!=', $name)
		->where('last_name', '<', $id)
		->orWhere('nickname', $id)
		->where('created_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('updated_at', $name)->orWhere('position', '!=', $id);
		})
		->where('type', $id)
		->where('vault_id', '>=', $id)
		->where('account_id', true)
		->where('listed', 'like', $name)
		->orWhere('first_name', $name)
		->where('last_name', '!=', $name)
		->where('nickname', '<', $id)
		->orWhere('created_at', $id)
		->where('updated_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('position', $name)->orWhere('type', '!=', $id);
		})
		->where('vault_id', $id)
		->where('account_id', '>=', $id)
		->where('listed', true)
		->where('first_name', 'like', $name)
		->orWhere('last_name', $name)
		->where('nickname', '!=', $name)
		->where('created_at', '<', $id)
		->orWhere('updated_at', $id)
		->where('position', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('type', $name)->orWhere('vault_id', '!=', $id);
		});
}

/**
 * @param Builder<Company> $query
 */
function filterCompany(Builder $query, int $id, string $name): void
{
	$query
		->where('updated_at', $id)
		->where('position', '>=', $id)
		->where('type', true)
		->where('vault_id', 'like', $name)
		->orWhere('account_id', $name)
		->where('listed', '!=', $name)
		->where('first_name', '<', $id)
		->orWhere('last_name', $id)
		->where('nickname', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('created_at', $name)->orWhere('updated_at', '!=', $id);
		})
		->where('position', $id)
		->where('type', '>=', $id)
		->where('vault_id', true)
		->where('account_id', 'like', $name)
		->orWhere('listed', $name)
		->where('first_name', '!=', $name)
		->where('last_name', '<', $id)
		->orWhere('nickname', $id)
		->where('created_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('updated_at', $name)->orWhere('position', '!=', $id);
		})
		->where('type', $id)
		->where('vault_id', '>=', $id)
		->where('account_id', true)
		->where('listed', 'like', $name)
		->orWhere('first_name', $name)
		->where('last_name', '!=', $name)
		->where('nickname', '<', $id)
		->orWhere('created_at', $id)
		->where('updated_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('position', $name)->orWhere('type', '!=', $id);
		})
		->where('vault_id', $id)
		->where('account_id', '>=', $id)
		->where('listed', true)
		->where('first_name', 'like', $name)
		->orWhere('last_name', $name)
		->where('nickname', '!=', $name)
		->where('created_at', '<', $id)
		->orWhere('updated_at', $id)
		->where('position', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('type', $name)->orWhere('vault_id', '!=', $id);
		})
		->where('account_id', $id)
		->where('listed', '>=', $id)
		->where('first_name', true)
		->where('last_name', 'like', $name)
		->orWhere('nickname', $name)
		->where('created_at', '!=', $name)
		->where('updated_at', '<', $id)
		->orWhere('position', $id)
		->where('type', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('vault_id', $name)->orWhere('account_id', '!=', $id);
		});
}

/**
 * @param Builder<Note> $query
 */
function filterNote(Builder $query, int $id, string $name): void
{
	$query
		->where('position', $id)
		->where('type', '>=', $id)
		->where('vault_id', true)
		->where('account_id', 'like', $name)
		->orWhere('listed', $name)
		->where('first_name', '!=', $name)
		->where('last_name', '<', $id)
		->orWhere('nickname', $id)
		->where('created_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('updated_at', $name)->orWhere('position', '!=', $id);
		})
		->where('type', $id)
		->where('vault_id', '>=', $id)
		->where('account_id', true)
		->where('listed', 'like', $name)
		->orWhere('first_name', $name)
		->where('last_name', '!=', $name)
		->where('nickname', '<', $id)
		->orWhere('created_at', $id)
		->where('updated_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('position', $name)->orWhere('type', '!=', $id);
		})
		->where('vault_id', $id)
		->where('account_id', '>=', $id)
		->where('listed', true)
		->where('first_name', 'like', $name)
		->orWhere('last_name', $name)
		->where('nickname', '!=', $name)
		->where('created_at', '<', $id)
		->orWhere('updated_at', $id)
		->where('position', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('type', $name)->orWhere('vault_id', '!=', $id);
		})
		->where('account_id', $id)
		->where('listed', '>=', $id)
		->where('first_name', true)
		->where('last_name', 'like', $name)
		->orWhere('nickname', $name)
		->where('created_at', '!=', $name)
		->where('updated_at', '<', $id)
		->orWhere('position', $id)
		->where('type', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('vault_id', $name)->orWhere('account_id', '!=', $id);
		})
		->where('listed', $id)
		->where('first_name', '>=', $id)
		->where('last_name', true)
		->where('nickname', 'like', $name)
		->orWhere('created_at', $name)
		->where('updated_at', '!=', $name)
		->where('position', '<', $id)
		->orWhere('type', $id)
		->where('vault_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('account_id', $name)->orWhere('listed', '!=', $id);
		});
}

/**
 * @param Builder<Task> $query
 */
function filterTask(Builder $query, int $id, string $name): void
{
	$query
		->where('type', $id)
		->where('vault_id', '>=', $id)
		->where('account_id', true)
		->where('listed', 'like', $name)
		->orWhere('first_name', $name)
		->where('last_name', '!=', $name)
		->where('nickname', '<', $id)
		->orWhere('created_at', $id)
		->where('updated_at', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('position', $name)->orWhere('type', '!=', $id);
		})
		->where('vault_id', $id)
		->where('account_id', '>=', $id)
		->where('listed', true)
		->where('first_name', 'like', $name)
		->orWhere('last_name', $name)
		->where('nickname', '!=', $name)
		->where('created_at', '<', $id)
		->orWhere('updated_at', $id)
		->where('position', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('type', $name)->orWhere('vault_id', '!=', $id);
		})
		->where('account_id', $id)
		->where('listed', '>=', $id)
		->where('first_name', true)
		->where('last_name', 'like', $name)
		->orWhere('nickname', $name)
		->where('created_at', '!=', $name)
		->where('updated_at', '<', $id)
		->orWhere('position', $id)
		->where('type', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('vault_id', $name)->orWhere('account_id', '!=', $id);
		})
		->where('listed', $id)
		->where('first_name', '>=', $id)
		->where('last_name', true)
		->where('nickname', 'like', $name)
		->orWhere('created_at', $name)
		->where('updated_at', '!=', $name)
		->where('position', '<', $id)
		->orWhere('type', $id)
		->where('vault_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('account_id', $name)->orWhere('listed', '!=', $id);
		})
		->where('first_name', $id)
		->where('last_name', '>=', $id)
		->where('nickname', true)
		->where('created_at', 'like', $name)
		->orWhere('updated_at', $name)
		->where('position', '!=', $name)
		->where('type', '<', $id)
		->orWhere('vault_id', $id)
		->where('account_id', '>', $id)
		->where(static function (Builder $query) use ($id, $name): void {
			$query->where('listed', $name)->orWhere('first_name', '!=', $id);
		});
}
