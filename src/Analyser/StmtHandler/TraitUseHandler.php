<?php declare(strict_types = 1);

namespace PHPStan\Analyser\StmtHandler;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\TraitUse;
use PHPStan\Analyser\AttributesHandler;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\InternalStatementResult;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\NoopNodeCallback;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\StatementContext;
use PHPStan\Analyser\StmtHandler;
use PHPStan\Dependency\Dependencies;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileHelper;
use PHPStan\Node\InTraitNode;
use PHPStan\Parser\Parser;
use PHPStan\Parser\PreservedPropertiesVisitor;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\FileTypeMapper;
use function array_key_exists;
use function is_array;
use function strtolower;
use function usort;

/**
 * @implements StmtHandler<TraitUse>
 */
#[AutowiredService]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/TraitUseHandler.cpp')]
final class TraitUseHandler implements StmtHandler
{

	/**
	 * Names of traits whose statements are currently being processed, keyed by lowercased name.
	 *
	 * @var array<string, true>
	 */
	private array $currentlyProcessedTraits = [];

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		private FileHelper $fileHelper,
		#[AutowiredParameter(ref: '@defaultAnalysisParser')]
		private Parser $parser,
		private AttributesHandler $attributesHandler,
		private FileTypeMapper $fileTypeMapper,
	)
	{
	}

	public function supports(Stmt $stmt): bool
	{
		return $stmt instanceof TraitUse;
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
		// fresh storage - the same trait node objects are processed once per
		// using class must not see results from a previous pass
		$traitStorage = new ExpressionResultStorage();
		$scope->pushExpressionResultStorage($traitStorage);
		try {
			$traitDependencies = $this->processTraitUse($nodeScopeResolver, $stmt, $scope, $traitStorage, $nodeCallback);
		} finally {
			$scope->popExpressionResultStorage();
		}

		// class-level node callbacks (like ClassMethodsNode) are invoked with
		// the outer storage but ask about expressions inside the used trait
		$storage->mergeResults($traitStorage);

		return new InternalStatementResult($scope, hasYield: false, isAlwaysTerminating: false, exitPoints: [], throwPoints: [], impurePoints: [], dependencies: Dependencies::merge($this->getDependencies($scope, $stmt), $traitDependencies));
	}

	/**
	 * The used traits and the classes the @use tags reference.
	 */
	private function getDependencies(MutatingScope $scope, Node\Stmt\TraitUse $stmt): ?Dependencies
	{
		$classNames = [];
		foreach ($stmt->traits as $traitName) {
			$classNames[] = $traitName->toString();
		}

		$types = [];
		$docComment = $stmt->getDocComment();
		if ($docComment !== null) {
			$usesTags = $this->fileTypeMapper->getResolvedPhpDoc(
				$scope->getFile(),
				$scope->isInClass() ? $scope->getClassReflection()->getName() : null,
				$scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
				null,
				$docComment->getText(),
			)->getUsesTags();
			foreach ($usesTags as $usesTag) {
				$types[] = $usesTag->getType();
			}
		}

		return Dependencies::create($scope->getFile(), $types, $classNames);
	}

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	private function processTraitUse(NodeScopeResolver $nodeScopeResolver, Node\Stmt\TraitUse $node, MutatingScope $classScope, ExpressionResultStorage $storage, callable $nodeCallback): ?Dependencies
	{
		// inside a trait, only the traits reflection says it uses are processed: a trait on a
		// trait cycle uses none, so its members stay those reflection knows about
		$usedTraitNames = null;
		if ($classScope->isInTrait()) {
			$usedTraitNames = [];
			foreach ($classScope->getTraitReflection()->getTraits() as $usedTrait) {
				$usedTraitNames[strtolower($usedTrait->getName())] = true;
			}
		}

		$dependencies = [];
		foreach ($node->traits as $trait) {
			$traitName = (string) $trait;
			// traits can use each other in a cycle (even use themselves) which is a runtime
			// fatal error in PHP, but must not send the analyser into an endless recursion
			if (array_key_exists(strtolower($traitName), $this->currentlyProcessedTraits)) {
				continue;
			}
			if (!$this->reflectionProvider->hasClass($traitName)) {
				continue;
			}
			$traitReflection = $this->reflectionProvider->getClass($traitName);
			// the name of the reflection, not the written one: the use can name a class alias
			if ($usedTraitNames !== null && !array_key_exists(strtolower($traitReflection->getName()), $usedTraitNames)) {
				continue;
			}
			$traitFileName = $traitReflection->getFileName();
			if ($traitFileName === null) {
				continue; // trait from eval or from PHP itself
			}
			$fileName = $this->fileHelper->normalizePath($traitFileName);
			if (!$nodeScopeResolver->isAnalysedFile($fileName)) {
				continue;
			}
			$adaptations = [];
			foreach ($node->adaptations as $adaptation) {
				if ($adaptation->trait === null) {
					$adaptations[] = $adaptation;
					continue;
				}
				if ($adaptation->trait->toLowerString() !== $trait->toLowerString()) {
					continue;
				}

				$adaptations[] = $adaptation;
			}
			$parserNodes = $this->parser->parseFile($fileName);
			$this->currentlyProcessedTraits[strtolower($traitName)] = true;
			try {
				$this->processNodesForTraitUse($nodeScopeResolver, $parserNodes, $traitReflection, $classScope, $storage, $adaptations, $nodeCallback, $dependencies);
			} finally {
				unset($this->currentlyProcessedTraits[strtolower($traitName)]);
			}
		}

		return Dependencies::merge(...$dependencies);
	}

	/**
	 * @param Node[]|Node|scalar|null $node
	 * @param Node\Stmt\TraitUseAdaptation[] $adaptations
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 * @param list<Dependencies|null> $dependencies what the walked trait statements depend on
	 */
	private function processNodesForTraitUse(NodeScopeResolver $nodeScopeResolver, $node, ClassReflection $traitReflection, MutatingScope $scope, ExpressionResultStorage $storage, array $adaptations, callable $nodeCallback, array &$dependencies): void
	{
		if ($node instanceof Node) {
			if ($node instanceof Node\Stmt\Trait_ && $traitReflection->getName() === (string) $node->namespacedName && $traitReflection->getNativeReflection()->getStartLine() === $node->getStartLine()) {
				$methodModifiers = [];
				$methodNames = [];
				foreach ($adaptations as $adaptation) {
					if (!$adaptation instanceof Node\Stmt\TraitUseAdaptation\Alias) {
						continue;
					}

					$methodName = $adaptation->method->toLowerString();
					if ($adaptation->newModifier !== null) {
						$methodModifiers[$methodName] = $adaptation->newModifier;
					}

					if ($adaptation->newName === null) {
						continue;
					}

					$methodNames[$methodName] = $adaptation->newName;
				}

				$stmts = $node->stmts;
				foreach ($stmts as $i => $stmt) {
					if (!$stmt instanceof Node\Stmt\ClassMethod) {
						continue;
					}
					$methodName = $stmt->name->toLowerString();
					$methodAst = clone $stmt;
					$stmts[$i] = $methodAst;
					if (array_key_exists($methodName, $methodModifiers)) {
						$methodAst->flags = ($methodAst->flags & ~ Modifiers::VISIBILITY_MASK) | $methodModifiers[$methodName];
					}

					if (!array_key_exists($methodName, $methodNames)) {
						continue;
					}

					$methodAst->setAttribute('originalTraitMethodName', $methodAst->name->toLowerString());
					$methodAst->name = $methodNames[$methodName];
				}

				// Renaming methods can change the calls resolved by the original ranks.
				if ($methodNames === []) {
					$methods = [];
					$methodPositions = [];
					foreach ($stmts as $i => $stmt) {
						if (!$stmt instanceof Node\Stmt\ClassMethod) {
							continue;
						}

						$methods[] = $stmt;
						$methodPositions[] = $i;
					}
					usort($methods, static fn (Node\Stmt\ClassMethod $a, Node\Stmt\ClassMethod $b): int => $a->getAttribute(PreservedPropertiesVisitor::RANK_ATTRIBUTE_NAME, -1) <=> $b->getAttribute(PreservedPropertiesVisitor::RANK_ATTRIBUTE_NAME, -1));
					foreach ($methodPositions as $rank => $i) {
						$stmts[$i] = $methods[$rank];
					}
				}

				if (!$scope->isInClass()) {
					throw new ShouldNotHappenException();
				}
				$traitScope = $scope->enterTrait($traitReflection);

				// attribute args are not processed as part of the trait statements
				// but rules like TraitAttributesRule ask about their types
				$this->attributesHandler->processAttributeGroups($nodeScopeResolver, $node, $node->attrGroups, $traitScope, $storage, new NoopNodeCallback());

				$nodeScopeResolver->callNodeCallback($nodeCallback, new InTraitNode($node, $traitReflection, $scope->getClassReflection()), $traitScope, $storage);
				$dependencies[] = $nodeScopeResolver->processStmtNodesInternal($node, $stmts, $traitScope, $storage, $nodeCallback, StatementContext::createTopLevel())->getDependencies();
				return;
			}
			if ($node instanceof Node\Stmt\ClassLike) {
				return;
			}
			if ($node instanceof Node\FunctionLike) {
				return;
			}
			foreach ($node->getSubNodeNames() as $subNodeName) {
				$subNode = $node->{$subNodeName};
				$this->processNodesForTraitUse($nodeScopeResolver, $subNode, $traitReflection, $scope, $storage, $adaptations, $nodeCallback, $dependencies);
			}
		} elseif (is_array($node)) {
			foreach ($node as $subNode) {
				$this->processNodesForTraitUse($nodeScopeResolver, $subNode, $traitReflection, $scope, $storage, $adaptations, $nodeCallback, $dependencies);
			}
		}
	}

}
