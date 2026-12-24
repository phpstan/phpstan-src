<?php declare(strict_types = 1);

namespace PHPStan\DependencyInjection\Nette;

use Closure;
use Nette\DI\Compiler;
use Override;
use function is_string;
use function serialize;

final class ContainerLoader extends \Nette\DI\ContainerLoader
{

	/**
	 * Same as the parent with a faster implementation of the dependency checker.
	 *
	 * @param callable(): mixed $generator called with the Compiler
	 * @return array{string, string}
	 */
	#[Override]
	protected function generate(string $class, callable $generator): array
	{
		$compiler = new Compiler();
		Closure::bind(static function (Compiler $compiler): void {
			$compiler->dependencies = new ContainerDependencyChecker();
		}, null, Compiler::class)($compiler);
		$compiler->setClassName($class);
		$code = $generator($compiler); // @phpstan-ignore arguments.count (Nette does not document the argument)
		if (!is_string($code) || $code === '') {
			$code = $compiler->compile();
		}

		return [
			"<?php\n" . $code,
			serialize($compiler->exportDependencies()),
		];
	}

}
