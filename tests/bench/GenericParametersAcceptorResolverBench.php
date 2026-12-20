<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\Reflection\FunctionVariant;
use PHPStan\Reflection\GenericParametersAcceptorResolver;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\ScratchDirectory;

final class GenericParametersAcceptorResolverBench
{

	private ?ParametersAcceptor $acceptor = null;

	/** @var list<Type> */
	private array $argTypes = [];

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	/**
	 * @return iterable<string, array{int, bool}>
	 */
	public static function parameters(): iterable
	{
		foreach ([2, 16] as $parameters) {
			yield 'parameters-' . $parameters => [$parameters, false];
		}
		// a constant string passed for a parameter without a template could name a callable function
		yield 'string-parameters-16' => [16, true];
	}

	#[Before]
	public function boot(int $parameters, bool $strings): void
	{
		BenchContainer::create($this->scratch);
		[$acceptor, $argTypes] = self::call(2, $strings, 'warmup');
		GenericParametersAcceptorResolver::resolve($argTypes, $acceptor);

		[$this->acceptor, $this->argTypes] = self::call($parameters, $strings, 'p');
	}

	/**
	 * A variant that is not an ExtendedParametersAcceptor, such as one an extension returns, is
	 * resolved into an extended one with all of its parameters copied.
	 */
	#[DataProvider(method: 'parameters')]
	#[ExpectedFor(dataSet: 'parameters-2', instructions: '92.05K', cycles: '298.2K', memory: '3.891KiB')]
	#[ExpectedFor(dataSet: 'parameters-16', instructions: '953.1K', cycles: '1.380M', memory: '10.73KiB')]
	#[ExpectedFor(dataSet: 'string-parameters-16', instructions: '340.7K', cycles: '557.8K', memory: '10.37KiB')]
	public function benchResolve(int $parameters, bool $strings): ParametersAcceptor
	{
		if ($this->acceptor === null) {
			throw new LogicException('boot() did not run.');
		}

		return GenericParametersAcceptorResolver::resolve($this->argTypes, $this->acceptor);
	}

	/**
	 * @return array{ParametersAcceptor, list<Type>} function f<T>(T $p0, T $p1, ...): T called with integers,
	 *                                               or f<T>(T $p0, string $p1, ...): T called with an integer and constant strings
	 */
	private static function call(int $parameters, bool $strings, string $prefix): array
	{
		$template = TemplateTypeFactory::create(TemplateTypeScope::createWithFunction('f'), 'T', null, TemplateTypeVariance::createInvariant());
		$params = [];
		$argTypes = [];
		for ($i = 0; $i < $parameters; $i++) {
			if ($strings && $i > 0) {
				$params[] = new NativeParameterReflection('p' . $i, false, new StringType(), PassedByReference::createNo(), false, null);
				$argTypes[] = new ConstantStringType($prefix . $i);
				continue;
			}
			$params[] = new NativeParameterReflection('p' . $i, false, $template, PassedByReference::createNo(), false, null);
			$argTypes[] = new ConstantIntegerType($i);
		}

		return [new FunctionVariant(new TemplateTypeMap(['T' => $template]), null, $params, false, $template), $argTypes];
	}

}
