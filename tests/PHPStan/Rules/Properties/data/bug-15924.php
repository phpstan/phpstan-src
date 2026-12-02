<?php declare(strict_types = 1);

namespace Bug15924;

interface UserInterface {}

class User implements UserInterface {}

class T
{
	/** @var User|false */
	protected $webUser = false;

	/** @var string */
	protected $key = '';

	/** @param list<UserInterface> $users */
	public function run(array $users): void
	{
		foreach ($users as $this->webUser) {
		}
	}

	/** @param list<UserInterface> $users */
	public function runWithKey(array $users): void
	{
		foreach ($users as $this->key => $user) {
		}
	}

	/** @param list<array{UserInterface}> $users */
	public function runWithList(array $users): void
	{
		foreach ($users as [$this->webUser]) {
		}
	}
}
