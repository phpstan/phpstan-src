<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassConst;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\CollectorWithPaths;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredCollector;

/**
 * Collects the private constants of a trait once for each class that uses the trait.
 *
 * @implements CollectorWithPaths<ClassConst, array{trait: string, file: string, class: string, constants: array<string, int>}>
 */
#[RegisteredCollector(level: 4)]
final class PrivateConstantInTraitCollector implements CollectorWithPaths
{

	/**
	 * @param 'open'|'closed' $projectType
	 */
	public function __construct(
		#[AutowiredParameter]
		private string $projectType,
	)
	{
	}

	public function getNodeType(): string
	{
		return ClassConst::class;
	}

	public function processNode(Node $node, Scope $scope)
	{
		if ($this->projectType !== 'closed' || !$node->isPrivate() || !$scope->isInTrait()) {
			return null;
		}

		$classReflection = $scope->getClassReflection();
		$traitReflection = $scope->getTraitReflection();
		$file = $traitReflection->getFileName();
		if ($classReflection === null || $file === null) {
			return null;
		}

		$constants = [];
		foreach ($node->consts as $const) {
			$constants[$const->name->toString()] = $const->getStartLine();
		}

		return [
			'trait' => $traitReflection->getName(),
			'file' => $file,
			'class' => $classReflection->getName(),
			'constants' => $constants,
		];
	}

	/**
	 * @param array{trait: string, file: string, class: string, constants: array<string, int>} $data
	 * @param callable(string): string $transformPath
	 * @return array{trait: string, file: string, class: string, constants: array<string, int>}
	 */
	public static function transformCollectedDataPaths($data, callable $transformPath)
	{
		$data['file'] = $transformPath($data['file']);

		return $data;
	}

}
