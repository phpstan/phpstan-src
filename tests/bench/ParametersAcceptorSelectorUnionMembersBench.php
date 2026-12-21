<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\FunctionVariant;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\UnionType;
use PHPStan\Type\VoidType;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\ScratchDirectory;

final class ParametersAcceptorSelectorUnionMembersBench
{

	/** @var list<ParametersAcceptor> */
	private array $acceptors = [];

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function members(): iterable
	{
		foreach ([4, 16] as $members) {
			yield 'members-' . $members => [$members];
		}
	}

	#[Before]
	public function boot(int $members): void
	{
		BenchContainer::create($this->scratch);
		// the members of a union are combined for every one of them only with bleeding edge
		BleedingEdgeToggle::setBleedingEdge(true);
		// without the turbo extension, TypeCombinator memoizes nothing, so this only loads the classes
		ParametersAcceptorSelector::combineUnionMemberAcceptors(self::acceptors(2));

		$this->acceptors = self::acceptors($members);
	}

	/**
	 * The variants of a method called on a union of objects of one class, such as
	 * QueryBuilder<A>|QueryBuilder<B>: every member declares the same parameter types.
	 */
	#[DataProvider(method: 'members')]
	#[ExpectedFor(dataSet: 'members-4', instructions: '420.0K', cycles: '849.5K', memory: '7.313KiB')]
	#[ExpectedFor(dataSet: 'members-16', instructions: '1.654M', cycles: '2.475M', memory: '9.188KiB')]
	public function benchCombineUnionMemberAcceptors(int $members): ExtendedParametersAcceptor
	{
		return ParametersAcceptorSelector::combineUnionMemberAcceptors($this->acceptors);
	}

	/**
	 * @return list<ParametersAcceptor> equal parameter types created anew for each member, as each member's reflection does
	 */
	private static function acceptors(int $members): array
	{
		$acceptors = [];
		for ($i = 0; $i < $members; $i++) {
			$types = [
				new UnionType([new StringType(), new ObjectType('stdClass')]),
				new ArrayType(new StringType(), new MixedType()),
				new UnionType([new IntegerType(), new NullType()]),
				new UnionType([new StringType(), new NullType()]),
			];
			$parameters = [];
			foreach ($types as $j => $type) {
				$parameters[] = new NativeParameterReflection('p' . $j, false, $type, PassedByReference::createNo(), false, null);
			}
			$acceptors[] = new FunctionVariant(TemplateTypeMap::createEmpty(), null, $parameters, false, new VoidType());
		}

		return $acceptors;
	}

}
