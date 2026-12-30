<?php

namespace TraitMethodAliases;

use function PHPStan\Testing\assertType;

trait Permissions
{

	/** @return list<int> */
	public function permissions(): array
	{
		return [];
	}

}

trait Roles
{

	use Permissions {
		permissions as rolePermissions;
	}

	/** @return list<string> */
	public function roles(): array
	{
		return [];
	}

}

class User
{

	use Roles {
		permissions as userPermissions;
		rolePermissions as userRolePermissions;
		roles as userRoles;
	}

}

function (User $user): void {
	assertType('list<int>', $user->permissions());
	assertType('list<int>', $user->rolePermissions());
	assertType('list<int>', $user->userPermissions());
	assertType('list<int>', $user->userRolePermissions());
	assertType('list<string>', $user->roles());
	assertType('list<string>', $user->userRoles());
};
