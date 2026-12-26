<?php declare(strict_types = 1);

namespace PHPStan\Node;

use Override;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\ExtensionsCollection;
use PHPStan\Node\Expr\PropertyInitializationExpr;
use PHPStan\Node\Method\MethodCall;
use PHPStan\Node\Property\PropertyAssign;
use PHPStan\Node\Property\PropertyRead;
use PHPStan\Node\Property\PropertyWrite;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\Properties\ReadWritePropertiesExtension;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\TypeUtils;
use function array_diff_key;
use function array_key_exists;
use function array_keys;
use function in_array;
use function sprintf;
use function strtolower;

/**
 * @api
 */
#[ReferencedByTurboExtension(key: 'classPropertiesNode')]
final class ClassPropertiesNode extends NodeAbstract implements VirtualNode
{

	/**
	 * @param ExtensionsCollection<ReadWritePropertiesExtension> $readWritePropertiesExtensions
	 * @param ClassPropertyNode[] $properties
	 * @param array<int, PropertyRead|PropertyWrite> $propertyUsages
	 * @param array<int, MethodCall> $methodCalls
	 * @param array<string, MethodReturnStatementsNode> $returnStatementNodes
	 * @param list<PropertyAssign> $propertyAssigns
	 */
	public function __construct(
		private ClassLike $class,
		private ExtensionsCollection $readWritePropertiesExtensions,
		private array $properties,
		private array $propertyUsages,
		private array $methodCalls,
		private array $returnStatementNodes,
		private array $propertyAssigns,
		private ClassReflection $classReflection,
	)
	{
		parent::__construct($class->getAttributes());
	}

	public function getClass(): ClassLike
	{
		return $this->class;
	}

	/**
	 * @return ClassPropertyNode[]
	 */
	public function getProperties(): array
	{
		return $this->properties;
	}

	/**
	 * @return array<int, PropertyRead|PropertyWrite>
	 */
	public function getPropertyUsages(): array
	{
		return $this->propertyUsages;
	}

	#[Override]
	public function getType(): string
	{
		return 'PHPStan_Node_ClassPropertiesNode';
	}

	/**
	 * @return string[]
	 */
	#[Override]
	public function getSubNodeNames(): array
	{
		return [];
	}

	public function getClassReflection(): ClassReflection
	{
		return $this->classReflection;
	}

	/**
	 * The file a property is declared in, in the format of Scope::getFileDescription().
	 */
	public function getPropertyFileDescription(ClassPropertyNode $property, Scope $scope): string
	{
		if (!$property->isDeclaredInTrait() || !$this->classReflection->hasNativeProperty($property->getName())) {
			return $scope->getFile();
		}

		$traitFileName = $this->classReflection->getNativeProperty($property->getName())->getDeclaringTrait()?->getFileName();
		if ($traitFileName === null) {
			return $scope->getFile();
		}

		$className = $this->classReflection->getDisplayName();
		if (!$this->classReflection->isAnonymous()) {
			$className = sprintf('class %s', $className);
		}

		return sprintf('%s (in context of %s)', $traitFileName, $className);
	}

	/**
	 * @param string[] $constructors
	 * @return array{array<string, ClassPropertyNode>, array<array{string, int, ClassPropertyNode, string, string}>, array<array{string, int, ClassPropertyNode, string, string}>}
	 */
	public function getUninitializedProperties(
		Scope $scope,
		array $constructors,
	): array
	{
		if (!$this->getClass() instanceof Class_) {
			return [[], [], []];
		}
		$classReflection = $this->getClassReflection();

		$uninitializedProperties = [];
		$originalProperties = [];
		$initialInitializedProperties = [];
		$initializedProperties = [];
		$extensions = $this->readWritePropertiesExtensions->getAll();
		$initializedViaExtension = [];
		foreach ($this->getProperties() as $property) {
			if ($property->isStatic()) {
				continue;
			}
			if ($property->isAbstract()) {
				continue;
			}
			if ($property->getNativeType() === null) {
				continue;
			}
			if ($property->getDefault() !== null) {
				continue;
			}
			$originalProperties[$property->getName()] = $property;
			$is = TrinaryLogic::createFromBoolean($property->isPromoted() && !$property->isPromotedFromTrait());
			if (!$is->yes() && $classReflection->hasNativeProperty($property->getName())) {
				$propertyReflection = $classReflection->getNativeProperty($property->getName());
				if ($propertyReflection->isVirtual()->yes()) {
					continue;
				}

				if ($propertyReflection->getDeclaringClass()->getName() !== $classReflection->getName()) {
					$is = TrinaryLogic::createYes();
				}

				foreach ($extensions as $extension) {
					if (!$extension->isInitialized($propertyReflection, $property->getName())) {
						continue;
					}
					$is = TrinaryLogic::createYes();
					$initializedViaExtension[$property->getName()] = true;
					break;
				}
			}
			$initialInitializedProperties[$property->getName()] = $is;
			foreach ($constructors as $constructor) {
				$initializedProperties[$constructor][$property->getName()] = $is;
			}
			if ($is->yes()) {
				continue;
			}
			$uninitializedProperties[$property->getName()] = $property;
		}

		if ($constructors === []) {
			return [$uninitializedProperties, [], []];
		}

		$initializedInConstructor = [];
		if ($classReflection->hasConstructor()) {
			$initializedInConstructor = array_diff_key($uninitializedProperties, $this->collectUninitializedProperties([$classReflection->getConstructor()->getName()], $uninitializedProperties));
		}

		$methodsCalledFromConstructor = $this->getMethodsCalledFromConstructor($classReflection, $initialInitializedProperties, $initializedProperties, $constructors, $initializedInConstructor, $constructors);
		$prematureAccess = [];
		$additionalAssigns = [];
		foreach ($this->getPropertyUsages() as $usage) {
			$fetch = $usage->getFetch();
			if (!$fetch instanceof PropertyFetch) {
				continue;
			}
			$usageScope = $usage->getScope();
			if ($usageScope->getFunction() === null) {
				continue;
			}
			$function = $usageScope->getFunction();
			if (!$function instanceof MethodReflection) {
				continue;
			}
			if ($function->getDeclaringClass()->getName() !== $classReflection->getName()) {
				continue;
			}
			if (!array_key_exists($function->getName(), $methodsCalledFromConstructor)) {
				continue;
			}

			$initializedPropertiesMap = $methodsCalledFromConstructor[$function->getName()];

			if (!$fetch->name instanceof Identifier) {
				continue;
			}
			$propertyName = $fetch->name->toString();
			$fetchedOnType = $usageScope->getType($fetch->var);
			if (TypeUtils::findThisType($fetchedOnType) === null) {
				continue;
			}

			$propertyReflection = $usageScope->getInstancePropertyReflection($fetchedOnType, $propertyName);
			if ($propertyReflection === null) {
				continue;
			}
			if ($propertyReflection->getDeclaringClass()->getName() !== $classReflection->getName()) {
				continue;
			}

			if ($usage instanceof PropertyWrite) {
				if (array_key_exists($propertyName, $initializedPropertiesMap)) {
					$hasInitialization = $initializedPropertiesMap[$propertyName];
					if (in_array($function->getName(), $constructors, true)) {
						$hasInitialization = $hasInitialization->or($usageScope->hasExpressionType(new PropertyInitializationExpr($propertyName)));
					}
					if (
						!$hasInitialization->no()
						&& !$usage->isPromotedPropertyWrite()
						&& !$usage->isViaOffsetAccess()
						&& !array_key_exists($propertyName, $initializedViaExtension)
					) {
						$additionalAssigns[] = [
							$propertyName,
							$fetch->getStartLine(),
							$originalProperties[$propertyName],
							$usageScope->getFile(),
							$usageScope->getFileDescription(),
						];
					}
				}
			} elseif (array_key_exists($propertyName, $initializedPropertiesMap)) {
				if (
					strtolower($function->getName()) !== '__construct'
					&& array_key_exists($propertyName, $initializedInConstructor)
					&& in_array($function->getName(), $constructors, true)
				) {
					continue;
				}
				$hasInitialization = $initializedPropertiesMap[$propertyName]->or($usageScope->hasExpressionType(new PropertyInitializationExpr($propertyName)));
				if (!$hasInitialization->yes() && $usageScope->isInAnonymousFunction() && $usageScope->getParentScope() !== null) {
					$hasInitialization = $hasInitialization->or($usageScope->getParentScope()->hasExpressionType(new PropertyInitializationExpr($propertyName)));
				}
				if (!$hasInitialization->yes()) {
					$prematureAccess[] = [
						$propertyName,
						$fetch->getStartLine(),
						$originalProperties[$propertyName],
						$usageScope->getFile(),
						$usageScope->getFileDescription(),
					];
				}
			}
		}

		return [
			$this->collectUninitializedProperties($constructors, $uninitializedProperties),
			$prematureAccess,
			$additionalAssigns,
		];
	}

	/**
	 * @param string[] $constructors
	 * @param array<string, ClassPropertyNode> $uninitializedProperties
	 * @return array<string, ClassPropertyNode>
	 */
	private function collectUninitializedProperties(array $constructors, array $uninitializedProperties): array
	{
		foreach ($constructors as $constructor) {
			$lowerConstructorName = strtolower($constructor);
			if (!array_key_exists($lowerConstructorName, $this->returnStatementNodes)) {
				continue;
			}

			$returnStatementsNode = $this->returnStatementNodes[$lowerConstructorName];
			$methodScope = null;
			foreach ($returnStatementsNode->getExecutionEnds() as $executionEnd) {
				$statementResult = $executionEnd->getStatementResult();
				$endNode = $executionEnd->getNode();
				if ($statementResult->isAlwaysTerminating()) {
					if ($endNode instanceof Node\Stmt\Expression) {
						$exprType = $statementResult->getScope()->getType($endNode->expr);
						if ($exprType instanceof NeverType && $exprType->isExplicit()) {
							continue;
						}
					}
				}
				if ($methodScope === null) {
					$methodScope = $statementResult->getScope()->toWalkScope();
					continue;
				}

				$methodScope = $methodScope->mergeWith($statementResult->getScope()->toWalkScope());
			}

			foreach ($returnStatementsNode->getReturnStatements() as $returnStatement) {
				if ($methodScope === null) {
					$methodScope = $returnStatement->getScope()->toWalkScope();
					continue;
				}
				$methodScope = $methodScope->mergeWith($returnStatement->getScope()->toWalkScope());
			}

			if ($methodScope === null) {
				continue;
			}

			foreach (array_keys($uninitializedProperties) as $propertyName) {
				if (!$methodScope->hasExpressionType(new PropertyInitializationExpr($propertyName))->yes()) {
					continue;
				}

				unset($uninitializedProperties[$propertyName]);
			}
		}

		return $uninitializedProperties;
	}

	/**
	 * @param string[] $methods
	 * @param array<string, TrinaryLogic> $initialInitializedProperties
	 * @param array<string, array<string, TrinaryLogic>> $initializedProperties
	 * @param array<string, ClassPropertyNode> $initializedInConstructorProperties
	 * @param string[] $originalConstructors
	 *
	 * @return array<string, array<string, TrinaryLogic>>
	 */
	private function getMethodsCalledFromConstructor(
		ClassReflection $classReflection,
		array $initialInitializedProperties,
		array $initializedProperties,
		array $methods,
		array $initializedInConstructorProperties,
		array $originalConstructors,
	): array
	{
		$originalMap = $initializedProperties;
		$originalMethods = $methods;

		foreach ($this->methodCalls as $methodCall) {
			$methodCallNode = $methodCall->getNode();
			if ($methodCallNode instanceof Array_) {
				continue;
			}
			if (!$methodCallNode->name instanceof Identifier) {
				continue;
			}
			$callScope = $methodCall->getScope();
			if ($methodCallNode instanceof Node\Expr\MethodCall) {
				$calledOnType = $callScope->getType($methodCallNode->var);
			} else {
				if (!$methodCallNode->class instanceof Name) {
					continue;
				}

				$calledOnType = $callScope->resolveTypeByName($methodCallNode->class);
			}

			if (TypeUtils::findThisType($calledOnType) === null) {
				continue;
			}

			$inMethod = $callScope->getFunction();
			if (!$inMethod instanceof MethodReflection) {
				continue;
			}
			if (!in_array($inMethod->getName(), $methods, true)) {
				continue;
			}

			if (strtolower($inMethod->getName()) !== '__construct' && in_array($inMethod->getName(), $originalConstructors, true)) {
				foreach (array_keys($initializedInConstructorProperties) as $propertyName) {
					$initializedProperties[$inMethod->getName()][$propertyName] = TrinaryLogic::createYes();
				}
			}

			$methodName = $methodCallNode->name->toString();
			$methodReflection = $callScope->getMethodReflection($calledOnType, $methodName);
			if ($methodReflection === null) {
				continue;
			}
			if ($methodReflection->getDeclaringClass()->getName() !== $classReflection->getName()) {
				// parent::foo() runs the method of the parent, also when this class declares foo()
				continue;
			}
			// the map is keyed by the declared names, and a call can spell the name in another case
			$methodName = $methodReflection->getName();
			if (array_key_exists($methodName, $initializedProperties)) {
				foreach ($this->getInitializedProperties($callScope, $initializedProperties[$inMethod->getName()] ?? $initialInitializedProperties) as $propertyName => $isInitialized) {
					if (in_array($methodName, $originalConstructors, true)) {
						// a constructor also runs without this call
						$initializedProperties[$methodName][$propertyName] = $initializedProperties[$methodName][$propertyName]->and($isInitialized);
						continue;
					}
					// maybe when initialized before some calls only: a read can come too early, and a write too late
					$initializedProperties[$methodName][$propertyName] = TrinaryLogic::extremeIdentity($initializedProperties[$methodName][$propertyName], $isInitialized);
				}
				continue;
			}
			$initializedProperties[$methodName] = $this->getInitializedProperties($callScope, $initializedProperties[$inMethod->getName()] ?? $initialInitializedProperties);
			$methods[] = $methodName;
		}

		if ($originalMap === $initializedProperties && $originalMethods === $methods) {
			return $initializedProperties;
		}

		return $this->getMethodsCalledFromConstructor($classReflection, $initialInitializedProperties, $initializedProperties, $methods, $initializedInConstructorProperties, $originalConstructors);
	}

	/**
	 * @param array<string, TrinaryLogic> $initialInitializedProperties
	 * @return array<string, TrinaryLogic>
	 */
	private function getInitializedProperties(Scope $scope, array $initialInitializedProperties): array
	{
		foreach ($initialInitializedProperties as $propertyName => $isInitialized) {
			$propertyInitializationExpr = new PropertyInitializationExpr($propertyName);
			$isInitialized = $isInitialized->or($scope->hasExpressionType($propertyInitializationExpr));
			if (!$isInitialized->yes() && $scope->isInAnonymousFunction() && $scope->getParentScope() !== null) {
				$isInitialized = $isInitialized->or($scope->getParentScope()->hasExpressionType($propertyInitializationExpr));
			}
			$initialInitializedProperties[$propertyName] = $isInitialized;
		}

		return $initialInitializedProperties;
	}

	/**
	 * @return list<PropertyAssign>
	 */
	public function getPropertyAssigns(): array
	{
		return $this->propertyAssigns;
	}

}
