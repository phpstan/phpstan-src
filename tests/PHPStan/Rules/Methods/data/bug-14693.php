<?php declare(strict_types = 1);

namespace Bug14693\Definitions;

interface IdentityContract
{
}

/** @deprecated */
class Identity implements IdentityContract
{
}

namespace Bug14693\App;

use Bug14693\Definitions\Identity as Archived;
use Bug14693\Definitions\IdentityContract as Identity;

class Handler
{

	public function handle(Identity $identity): Identity
	{
		return $identity;
	}

	public function archive(Archived $identity): Archived
	{
		return $identity;
	}

}
