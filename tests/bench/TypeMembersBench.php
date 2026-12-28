<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use Closure;
use LogicException;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ThisType;
use PHPStan\Type\UnionType;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\ScratchDirectory;

/**
 * The rules checking one call ask the type of its object for the method several times.
 */
final class TypeMembersBench
{

	/** @var (Closure(): object)|null */
	private ?Closure $getMember = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function types(): iterable
	{
		yield 'union-method' => ['union'];
		yield 'intersection-method' => ['intersection'];
		yield 'this-property' => ['this'];
	}

	#[Before]
	public function boot(string $kind): void
	{
		$container = BenchContainer::create($this->scratch);
		BenchFixtures::declare($this->scratch, <<<'PHP'
			namespace TypeMembersBench;

			class Order { public int $total = 0; public function getTotal(): int { return $this->total; } }
			class Invoice { public function getTotal(): int { return 1; } }
			interface Priced { public function getTotal(): int; }
			PHP);
		$scope = BenchScope::analyse($container, $this->scratch, 'counted', '<?php function test(): void { marker(); }')->scope('marker');
		$order = $container->getByType(ReflectionProvider::class)->getClass('TypeMembersBench\Order');
		$getMember = self::getMember($kind, $scope, new ThisType($order));
		$getMember();
		$getMember();
		$this->getMember = $getMember;
	}

	#[DataProvider(method: 'types')]
	#[ExpectedFor(dataSet: 'intersection-method', instructions: '2.077K', cycles: '19.80K', memory: '0B')]
	#[ExpectedFor(dataSet: 'this-property', instructions: '2.520K', cycles: '24.75K', memory: '0B')]
	#[ExpectedFor(dataSet: 'union-method', instructions: '2.077K', cycles: '20.21K', memory: '0B')]
	public function benchGetMemberAgain(string $kind): object
	{
		if ($this->getMember === null) {
			throw new LogicException('boot() did not run.');
		}

		return ($this->getMember)();
	}

	/**
	 * @return Closure(): object
	 */
	private static function getMember(string $kind, MutatingScope $scope, ThisType $thisType): Closure
	{
		if ($kind === 'this') {
			return static fn (): object => $thisType->getInstanceProperty('total', $scope);
		}

		$type = $kind === 'union'
			? new UnionType([new ObjectType('TypeMembersBench\Order'), new ObjectType('TypeMembersBench\Invoice')])
			: new IntersectionType([new ObjectType('TypeMembersBench\Order'), new ObjectType('TypeMembersBench\Priced')]);

		return static fn (): object => $type->getMethod('getTotal', $scope);
	}

}
