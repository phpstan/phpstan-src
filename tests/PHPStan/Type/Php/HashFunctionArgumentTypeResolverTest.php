<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPUnit\Framework\TestCase;

class HashFunctionArgumentTypeResolverTest extends TestCase
{

	public function testUncertainConstantArray(): void
	{
		$never = new NeverType(true);
		$array = new ConstantArrayType(
			[new ConstantIntegerType(0)],
			[new ConstantBooleanType(false)],
			unsealed: [$never, $never],
		);
		$type = $this->createStub(Type::class);
		$type->method('getConstantArrays')->willReturn([$array]);
		$type->method('isConstantArray')->willReturn(TrinaryLogic::createMaybe());
		$scope = $this->createStub(Scope::class);
		$scope->method('getType')->willReturn($type);

		$this->assertNull(HashFunctionArgumentTypeResolver::resolve(
			[new Arg(new Variable('args'), unpack: true)],
			$scope,
			0,
		));
	}

	public function testUncertainArraySealing(): void
	{
		$array = BleedingEdgeToggle::withBleedingEdge(false, static fn (): ConstantArrayType => new ConstantArrayType(
			[new ConstantIntegerType(0)],
			[new ConstantBooleanType(false)],
		));
		$scope = $this->createStub(Scope::class);
		$scope->method('getType')->willReturn($array);

		$this->assertNull(HashFunctionArgumentTypeResolver::resolve(
			[new Arg(new Variable('args'), unpack: true)],
			$scope,
			0,
		));
	}

}
