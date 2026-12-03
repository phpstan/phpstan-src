<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\NameScope;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\CollectedDataNode;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_key_exists;
use function count;

/**
 * Reports the missing return types of methods that can be overridden in a closed project
 * with a fix, see MissingReturnTypeCollector. The return type of a method that can be overridden covers what
 * the overriding methods return, so that they stay covariant. Its native type is declared only when every
 * overriding method has one or gets one with its own fix, PHP requires it.
 *
 * A method of a trait has a record in each class using it, with its types resolved in the trait,
 * so that \$this is static. Its return type covers what it returns in all of them, they share one fix.
 *
 * @phpstan-import-type ReturnInfo from MissingReturnTypeFixer
 * @phpstan-type Record array{key: string, traitMethod: string|null, class: string|null, overrides: list<string>, overridable: bool, returnInfo: array{values: string, void: bool, returnsValue: bool}|null, parentReturnType: string|false|null, parentNativeReturnType: string|false|null, nativeReturnType: string|false|null, fixedNatively: bool, errors: list<array{string, 'missingType.return'|'missingType.iterableValue', string|null}>, file: string, fileDescription: string, line: int, startPos: int, endPos: int}
 * @implements Rule<CollectedDataNode>
 */
#[RegisteredRule(level: 6)]
final class MissingReturnTypeFixRule implements Rule
{

	/** @var array<string, Record> */
	private array $records = [];

	/** @var array<string, list<string>> keys of the methods overriding the method, by its key */
	private array $overriddenBy = [];

	/** @var array<string, list<string>> keys of the records of a method of a trait in the classes using it, by the key of the trait method */
	private array $traitMethodRecords = [];

	/** @var array<string, ReturnInfo|null> */
	private array $returnInfos = [];

	/** @var array<string, (callable(ClassMethod|Function_): (ClassMethod|Function_))|false> */
	private array $fixes = [];

	private bool $isOnlyFilesAnalysis = false;

	public function __construct(
		private MissingReturnTypeFixer $fixer,
		private OverridableMemberHelper $overridableMemberHelper,
		private TypeStringResolver $typeStringResolver,
		private ReflectionProvider $reflectionProvider,
	)
	{
	}

	public function getNodeType(): string
	{
		return CollectedDataNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$collectedRecords = $node->get(MissingReturnTypeCollector::class);
		if ($collectedRecords === []) {
			return [];
		}

		$this->records = [];
		$this->overriddenBy = [];
		$this->traitMethodRecords = [];
		$this->returnInfos = [];
		$this->fixes = [];
		foreach ($collectedRecords as $fileRecords) {
			foreach ($fileRecords as $record) {
				$this->records[$record['key']] = $record;
				foreach ($record['overrides'] as $overriddenKey) {
					$this->overriddenBy[$overriddenKey][] = $record['key'];
				}
				if ($record['traitMethod'] === null) {
					continue;
				}

				$this->traitMethodRecords[$record['traitMethod']][] = $record['key'];
			}
		}

		$this->isOnlyFilesAnalysis = $node->isOnlyFilesAnalysis();

		$errors = [];
		foreach ($this->records as $key => $record) {
			if ($record['errors'] === []) {
				continue;
			}

			$fix = $this->getFix($key);
			foreach ($record['errors'] as [$message, $identifier, $tip]) {
				$builder = RuleErrorBuilder::message($message)
					->identifier($identifier)
					->file($record['file'], $record['fileDescription'])
					->line($record['line']);
				if ($tip !== null) {
					$builder->tip($tip);
				}
				if ($fix !== null) {
					$builder->fixNode(self::createFunctionNode($record), $fix, $record['file']);
				}

				$errors[] = $builder->build();
			}
		}

		return $errors;
	}

	/**
	 * @return (callable(ClassMethod|Function_): (ClassMethod|Function_))|null
	 */
	private function getFix(string $key): ?callable
	{
		// the classes using a trait share the fix of its method
		$fixKey = $this->records[$key]['traitMethod'] ?? $key;
		if (!array_key_exists($fixKey, $this->fixes)) {
			// a method whose fix depends on itself is not fixed
			$this->fixes[$fixKey] = false;
			$this->fixes[$fixKey] = $this->createFix($key) ?? false;
		}

		$fix = $this->fixes[$fixKey];

		return $fix === false ? null : $fix;
	}

	/**
	 * @return (callable(ClassMethod|Function_): (ClassMethod|Function_))|null
	 */
	private function createFix(string $key): ?callable
	{
		$record = $this->records[$key];
		if ($record['nativeReturnType'] === false) {
			return null;
		}

		$traitMethod = $record['traitMethod'];
		// the classes using a trait might not be analysed
		if ($traitMethod !== null && $this->isOnlyFilesAnalysis) {
			return null;
		}

		$returnInfos = [];
		$nativeReturnInfos = [];
		$parentReturnTypes = [];
		$parentNativeReturnTypes = [];
		$overridingNativeReturnTypes = [];
		foreach ($traitMethod !== null ? $this->traitMethodRecords[$traitMethod] : [$key] as $contextKey) {
			$contextRecord = $this->records[$contextKey];
			if ($contextRecord['errors'] === []) {
				return null;
			}

			// the fixed return type has to be within the return types of the methods it overrides in every class
			if ($contextRecord['parentReturnType'] === false || $contextRecord['parentNativeReturnType'] === false || $contextRecord['nativeReturnType'] === false) {
				return null;
			}
			$parentReturnType = $this->resolve($contextRecord['parentReturnType'], $contextRecord['class']);
			if ($parentReturnType !== null) {
				$parentReturnTypes[] = $parentReturnType;
			}
			$parentNativeReturnType = $this->resolve($contextRecord['parentNativeReturnType'], $contextRecord['class']);
			if ($parentNativeReturnType !== null) {
				$parentNativeReturnTypes[] = $parentNativeReturnType;
			}

			$returnInfo = $this->getReturnInfo($contextKey);
			if ($returnInfo === null) {
				return null;
			}

			$returnInfos[] = $returnInfo;
			$nativeReturnInfos[] = $returnInfo;
			if (!$contextRecord['overridable']) {
				continue;
			}

			// the methods overriding it are not known in an open project, and might not be analysed
			if (!$this->overridableMemberHelper->isClosedProject() || $this->isOnlyFilesAnalysis) {
				return null;
			}

			foreach ($this->overriddenBy[$contextKey] ?? [] as $overridingKey) {
				$overridingRecord = $this->records[$overridingKey];
				if ($overridingRecord['traitMethod'] !== null) {
					// the same method of the trait gets the same fix
					if ($overridingRecord['traitMethod'] === $traitMethod) {
						continue;
					}

					// the types of the method of another trait are resolved in that trait
					return null;
				}

				if ($overridingRecord['nativeReturnType'] === false) {
					return null;
				}

				$overridingReturnInfo = $this->getReturnInfo($overridingKey);
				$overridingNativeType = $this->resolve($overridingRecord['nativeReturnType'], $overridingRecord['class']);
				$overridingNativeReturnInfo = $overridingNativeType !== null ? $this->createNativeReturnInfo($overridingNativeType) : null;
				$overridingReturnInfo ??= $overridingNativeReturnInfo;
				if ($overridingReturnInfo === null) {
					return null;
				}

				$returnInfos[] = $overridingReturnInfo;
				if ($overridingNativeType !== null) {
					$nativeReturnInfos[] = $this->createNativeReturnInfo($overridingNativeType);
					$overridingNativeReturnTypes[] = $overridingNativeType;
					continue;
				}

				// PHP requires a native return type of the overriding method when the overridden method declares one,
				// before PHP 7.4 the same one, which the fix of the overriding method does not know about
				if ($contextRecord['nativeReturnType'] === null && (!$this->fixer->supportsReturnCovariance() || !$this->willDeclareNativeReturnType($overridingKey))) {
					return null;
				}

				$nativeReturnInfos[] = $overridingReturnInfo;
			}
		}

		if ($nativeReturnInfos === []) {
			return null;
		}

		$phpDocType = $this->fixer->combine($returnInfos);
		$nativeSourceType = $this->fixer->combine($nativeReturnInfos);
		if ($phpDocType === null || $nativeSourceType === null) {
			return null;
		}

		$classReflection = $record['class'] !== null && $this->reflectionProvider->hasClass($record['class'])
			? $this->reflectionProvider->getClass($record['class'])
			: null;

		return $this->fixer->createFix(
			$this->resolve($record['nativeReturnType'], $record['class']),
			$phpDocType,
			$nativeSourceType,
			$classReflection,
			count($parentReturnTypes) === 0 ? null : TypeCombinator::intersect(...$parentReturnTypes),
			count($parentNativeReturnTypes) === 0 ? null : TypeCombinator::intersect(...$parentNativeReturnTypes),
			$overridingNativeReturnTypes,
		);
	}

	private function willDeclareNativeReturnType(string $key): bool
	{
		$record = $this->records[$key];
		if ($record['fixedNatively']) {
			return true;
		}

		return $record['nativeReturnType'] === null && $this->getFix($key) !== null;
	}

	/**
	 * @return ReturnInfo|null
	 */
	private function getReturnInfo(string $key): ?array
	{
		if (array_key_exists($key, $this->returnInfos)) {
			return $this->returnInfos[$key];
		}

		$record = $this->records[$key];
		$returnInfo = null;
		if ($record['returnInfo'] !== null) {
			$values = $this->resolve($record['returnInfo']['values'], $record['class']);
			if ($values !== null) {
				$returnInfo = [
					'values' => $values,
					'void' => $record['returnInfo']['void'],
					'returnsValue' => $record['returnInfo']['returnsValue'],
				];
			}
		}

		return $this->returnInfos[$key] = $returnInfo;
	}

	/**
	 * @return ReturnInfo
	 */
	private function createNativeReturnInfo(Type $nativeType): array
	{
		// an overriding method declaring void forbids returning a value
		if ($nativeType->isVoid()->yes()) {
			return ['values' => new NeverType(true), 'void' => true, 'returnsValue' => false];
		}

		return ['values' => $nativeType, 'void' => false, 'returnsValue' => false];
	}

	private function resolve(?string $type, ?string $className): ?Type
	{
		if ($type === null) {
			return null;
		}

		return $this->typeStringResolver->resolve($type, new NameScope(null, [], $className));
	}

	/**
	 * The node the fix is made on, found in the parsed file by its position, see ReplacingNodeVisitor.
	 * The records are made from the analysed nodes, so the file is not parsed again here.
	 *
	 * @param Record $record
	 */
	private static function createFunctionNode(array $record): ClassMethod
	{
		return new ClassMethod('fixed', attributes: ['startFilePos' => $record['startPos'], 'endFilePos' => $record['endPos']]);
	}

}
