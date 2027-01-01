<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Trait_;
use PHPStan\Analyser\AttributesHandler;
use PHPStan\Analyser\CalledMethodProcessor;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass;
use PHPStan\BetterReflection\Reflection\ReflectionEnum;
use PHPStan\BetterReflection\Reflector\Reflector;
use PHPStan\BetterReflection\SourceLocator\Ast\Strategy\NodeToReflection;
use PHPStan\BetterReflection\SourceLocator\Located\LocatedSource;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredExtensions;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\ExtensionsCollection;
use PHPStan\File\FileReader;
use PHPStan\Node\ClassConstantsNode;
use PHPStan\Node\ClassMethodsNode;
use PHPStan\Node\ClassPropertiesNode;
use PHPStan\Node\ClassStatementsGatherer;
use PHPStan\Node\InClassNode;
use PHPStan\Parser\PreservedPropertiesVisitor;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ClassReflectionFactory;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Properties\ReadWritePropertiesExtension;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use function array_values;
use function sprintf;
use function usort;
use const PHP_VERSION_ID;

/**
 * Trait_ has its own handler; every other ClassLike subtype lands here.
 *
 * @implements StmtHandler<ClassLike>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ClassLikeHandler.cpp')]
final class ClassLikeHandler implements StmtHandler
{

	/**
	 * @param ExtensionsCollection<ReadWritePropertiesExtension> $readWritePropertiesExtensions
	 */
	public function __construct(
		private Reflector $reflector,
		private ClassReflectionFactory $classReflectionFactory,
		private CalledMethodProcessor $calledMethodProcessor,
		private ReflectionProvider $reflectionProvider,
		private AttributesHandler $attributesHandler,
		#[AutowiredExtensions(of: ReadWritePropertiesExtension::class)]
		private ExtensionsCollection $readWritePropertiesExtensions,
	)
	{
	}

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof ClassLike && !$stmt instanceof Trait_;
	}

	public function processStmt(
		NodeScopeResolver $nodeScopeResolver,
		Stmt $stmt,
		MutatingScope $scope,
		ExpressionResultStorage $storage,
		callable $nodeCallback,
		StatementContext $context,
	): InternalStatementResult
	{
		$declarationDependencies = $this->getDeclarationDependencies($scope, $stmt);

		// declaring a class/interface/enum defines it in global state,
		// so a matching negative existence-check narrowing must be forgotten
		if ($stmt instanceof Node\Stmt\Interface_) {
			$existenceCheckFunctionNames = ['interface_exists'];
		} elseif ($stmt instanceof Node\Stmt\Enum_) {
			$existenceCheckFunctionNames = ['class_exists', 'enum_exists'];
		} else {
			$existenceCheckFunctionNames = ['class_exists'];
		}
		$name = $stmt->namespacedName ?? $stmt->name;
		$scope = $scope->invalidateExistenceCheckExpressions($existenceCheckFunctionNames, $name instanceof Name ? $name->toString() : null);

		if (!$context->isTopLevel()) {
			return new InternalStatementResult($scope, hasYield: false, isAlwaysTerminating: false, exitPoints: [], throwPoints: [], impurePoints: [], dependencies: $declarationDependencies);
		}
		if (isset($stmt->namespacedName)) {
			$classReflection = $this->getCurrentClassReflection($stmt, $stmt->namespacedName->toString(), $scope);
			$classScope = $scope->enterClass($classReflection);
		} elseif ($stmt instanceof Class_) {
			if ($stmt->name === null) {
				throw new ShouldNotHappenException();
			}
			if (!$stmt->isAnonymous()) {
				$classReflection = $this->reflectionProvider->getClass($stmt->name->toString());
			} else {
				$classReflection = $this->reflectionProvider->getAnonymousClassReflection($stmt, $scope);
			}
			$classScope = $scope->enterClass($classReflection);
		} else {
			throw new ShouldNotHappenException();
		}

		$classStatementsGatherer = new ClassStatementsGatherer($classReflection, $nodeCallback);
		// the class attributes are processed before the InClassNode emission, so
		// rules firing on it (ClassAttributesRule) read the attribute arguments
		// from the storage
		$attributesDependencies = $this->attributesHandler->processAttributeGroups($nodeScopeResolver, $stmt, $stmt->attrGroups, $classScope, $storage, $classStatementsGatherer);
		$nodeScopeResolver->callNodeCallback($nodeCallback, new InClassNode($stmt, $classReflection), $classScope, $storage);

		$classLikeStatements = $stmt->stmts;
		// analyze static methods first; constructor and the methods it calls next; other instance methods and property hooks
		// last so we can carry over the scope; methods called on $this before their callers, so that the calls can use their walks
		usort($classLikeStatements, static function ($a, $b) {
			if ($a instanceof Node\Stmt\Property) {
				return 1;
			}
			if ($b instanceof Node\Stmt\Property) {
				return -1;
			}

			if (!$a instanceof Node\Stmt\ClassMethod || !$b instanceof Node\Stmt\ClassMethod) {
				return 0;
			}

			return [!$a->isStatic(), $a->getAttribute(PreservedPropertiesVisitor::RANK_ATTRIBUTE_NAME, -1), $a->name->toLowerString() !== '__construct'] <=> [!$b->isStatic(), $b->getAttribute(PreservedPropertiesVisitor::RANK_ATTRIBUTE_NAME, -1), $b->name->toLowerString() !== '__construct'];
		});

		// Class members have their own inference context, including when the class
		// declaration is visited during an enclosing body's observation pass.
		$bodyResult = $nodeScopeResolver->processStmtNodesInternal($stmt, $classLikeStatements, $classScope, $storage, $classStatementsGatherer, StatementContext::createTopLevel());
		$nodeScopeResolver->callNodeCallback($nodeCallback, new ClassPropertiesNode($stmt, $this->readWritePropertiesExtensions, $classStatementsGatherer->getProperties(), $classStatementsGatherer->getPropertyUsages(), $classStatementsGatherer->getMethodCalls(), $classStatementsGatherer->getReturnStatementsNodes(), $classStatementsGatherer->getPropertyAssigns(), $classReflection), $classScope, $storage);
		$nodeScopeResolver->callNodeCallback($nodeCallback, new ClassMethodsNode($stmt, $classStatementsGatherer->getMethods(), $classStatementsGatherer->getMethodCalls(), $classReflection), $classScope, $storage);
		$nodeScopeResolver->callNodeCallback($nodeCallback, new ClassConstantsNode($stmt, $classStatementsGatherer->getConstants(), $classStatementsGatherer->getConstantFetches(), $classReflection), $classScope, $storage);
		$classReflection->evictPrivateSymbols();
		$this->calledMethodProcessor->clearCalledMethodResults($classReflection);

		return new InternalStatementResult($scope, hasYield: false, isAlwaysTerminating: false, exitPoints: [], throwPoints: [], impurePoints: [], dependencies: Dependencies::merge(
			$declarationDependencies,
			$attributesDependencies,
			// the code of a trait is analysed as a part of every class using it
			Dependencies::create($classScope->getFile(), usedTraits: array_values($classReflection->getTraits(true))),
			$bodyResult->getDependencies(),
		));
	}

	/**
	 * The class itself and what it extends and implements.
	 */
	private function getDeclarationDependencies(MutatingScope $scope, ClassLike $stmt): ?Dependencies
	{
		$classNames = [];
		if (isset($stmt->namespacedName)) {
			$classNames[] = $stmt->namespacedName->toString();
		}
		if ($stmt instanceof Class_) {
			if ($stmt->extends !== null) {
				$classNames[] = $stmt->extends->toString();
			}
			foreach ($stmt->implements as $className) {
				$classNames[] = $className->toString();
			}
		} elseif ($stmt instanceof Node\Stmt\Interface_) {
			foreach ($stmt->extends as $className) {
				$classNames[] = $className->toString();
			}
		} elseif ($stmt instanceof Node\Stmt\Enum_) {
			foreach ($stmt->implements as $className) {
				$classNames[] = $className->toString();
			}
		}

		return Dependencies::create($scope->getFile(), classNames: $classNames);
	}

	private function getCurrentClassReflection(Node\Stmt\ClassLike $stmt, string $className, Scope $scope): ClassReflection
	{
		if (!$this->reflectionProvider->hasClass($className)) {
			return $this->createAstClassReflection($stmt, $className, $scope);
		}

		$defaultClassReflection = $this->reflectionProvider->getClass($className);
		if ($defaultClassReflection->getFileName() !== $scope->getFile()) {
			return $this->createAstClassReflection($stmt, $className, $scope);
		}

		$startLine = $defaultClassReflection->getNativeReflection()->getStartLine();
		if ($startLine !== $stmt->getStartLine()) {
			return $this->createAstClassReflection($stmt, $className, $scope);
		}

		return $defaultClassReflection;
	}

	private function createAstClassReflection(Node\Stmt\ClassLike $stmt, string $className, Scope $scope): ClassReflection
	{
		$nodeToReflection = new NodeToReflection();
		$betterReflectionClass = $nodeToReflection->__invoke(
			$this->reflector,
			$stmt,
			new LocatedSource(FileReader::read($scope->getFile()), $className, $scope->getFile()),
			$scope->getNamespace() !== null ? new Node\Stmt\Namespace_(new Name($scope->getNamespace())) : null,
		);
		if (!$betterReflectionClass instanceof \PHPStan\BetterReflection\Reflection\ReflectionClass) {
			throw new ShouldNotHappenException();
		}

		return $this->classReflectionFactory->create(
			$betterReflectionClass->getName(),
			// ReflectionEnum is polyfill'ed by BetterReflection but only works on PHP 8.0+, as we cannot downgrade things like :mixed return types.
			$betterReflectionClass instanceof ReflectionEnum && PHP_VERSION_ID >= 80000
				? new \PHPStan\BetterReflection\Reflection\Adapter\ReflectionEnum($betterReflectionClass)
				: new ReflectionClass($betterReflectionClass),
			null,
			null,
			null,
			sprintf('%s:%d', $scope->getFile(), $stmt->getStartLine()),
		);
	}

}
