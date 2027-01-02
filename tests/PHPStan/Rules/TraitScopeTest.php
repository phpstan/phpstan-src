<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PHPStan\Analyser\Scope;
use PHPStan\TrinaryLogic;
use PHPStan\Type\NeverType;
use PHPUnit\Framework\TestCase;

class TraitScopeTest extends TestCase
{

	public function testPossiblyUndefinedThisDoesNotMakeBranchUnreachable(): void
	{
		$scope = $this->createStub(Scope::class);
		$scope->method('isInTrait')->willReturn(true);
		$scope->method('hasVariableType')->willReturn(TrinaryLogic::createMaybe());
		$scope->method('getVariableType')->willReturn(new NeverType());

		$this->assertFalse(TraitScope::isUnreachable($scope));
	}

}
