<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\ScratchDirectory;

final class SelectFromArgsBench
{

	private ?MutatingScope $scope = null;

	/** @var list<ParametersAcceptor> */
	private array $variants = [];

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	#[Before]
	public function boot(): void
	{
		$container = BenchContainer::create($this->scratch);
		$this->scope = BenchScope::analyse($container, $this->scratch, 'counted', '<?php function test(string $str, int $i): void { marker(); }')->scope('marker');
		$this->variants = $container->getByType(ReflectionProvider::class)->getFunction(new Name('str_repeat'), null)->getVariants();
		$this->select();
	}

	/**
	 * A call of an ordinary function: none of its parameters has a type depending on the other
	 * arguments, like the callback of array_map() has.
	 */
	#[Expected(instructions: '13.80K', cycles: '64.34K', memory: '784B')]
	public function benchOrdinaryFunction(): ParametersAcceptor
	{
		return $this->select();
	}

	private function select(): ParametersAcceptor
	{
		if ($this->scope === null) {
			throw new LogicException('boot() did not run.');
		}

		return ParametersAcceptorSelector::selectFromArgs($this->scope, [new Arg(new Variable('str')), new Arg(new Variable('i'))], $this->variants);
	}

}
