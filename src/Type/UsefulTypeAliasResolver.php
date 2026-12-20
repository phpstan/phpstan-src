<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\NameScope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\LruCache;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Generic\TemplateType;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_values;
use function count;
use function sprintf;

#[AutowiredService(as: TypeAliasResolver::class)]
final class UsefulTypeAliasResolver implements TypeAliasResolver
{

	/**
	 * The global aliases by their names, with the parameters their keys declare, like the T of `Foo<T>`.
	 *
	 * @var array<string, array{string, list<TemplateTagValueNode>}>|null key in the config, parameters
	 */
	private ?array $globalTypeAliasNames = null;

	/** @var array<string, TypeAlias> */
	private array $globalTypeAliasObjects = [];

	/** @var LruCache<array{TypeAlias, Type}> */
	private LruCache $resolvedTypeAliases;

	/** @var array<string, true> */
	private array $resolvingClassTypeAliases = [];

	/** @var array<string, true> */
	private array $inProcess = [];

	/**
	 * The local aliases whose bodies are being resolved, outermost first, with the
	 * arguments each one was referred to with.
	 *
	 * @var list<array{string, TypeAlias, list<Type>, string}>
	 */
	private array $resolving = [];

	/**
	 * The aliases on a cycle whose references pass on other types than their parameters
	 * in order, like `Swapped<A, B> = array{A, list<Swapped<B, A>>}`, and whether one of
	 * those types contains a parameter, which would make the expansion grow forever.
	 *
	 * @var array<string, array{TypeAlias, string, bool}> alias, its name, growing
	 */
	private array $irregularAliases = [];

	/**
	 * The aliases on such a cycle being expanded with the types their parameters stand for,
	 * outermost first, with the id of the RecursiveType each one becomes.
	 *
	 * @var list<array{string, list<Type>, string}>
	 */
	private array $expanding = [];

	/** Numbers the RecursiveTypes of one expansion, so that the same expansion gives the same ids. */
	private int $expansionCount = 0;

	/**
	 * @param array<string, string> $globalTypeAliases
	 */
	public function __construct(
		#[AutowiredParameter(ref: '%typeAliases%')]
		private array $globalTypeAliases,
		private Lexer $typeLexer,
		private TypeParser $typeParser,
		private TypeNodeResolver $typeNodeResolver,
		private ReflectionProvider $reflectionProvider,
		#[AutowiredParameter(ref: '%cache.resolvedLocalTypeAliasesCountMax%')]
		int $resolvedLocalTypeAliasesCountMax,
	)
	{
		$this->resolvedTypeAliases = new LruCache($resolvedLocalTypeAliasesCountMax);
	}

	public function hasTypeAlias(string $aliasName, ?string $classNameScope): bool
	{
		$hasGlobalTypeAlias = array_key_exists($aliasName, $this->getGlobalTypeAliasNames());
		if ($hasGlobalTypeAlias) {
			return true;
		}

		if ($classNameScope === null || !$this->reflectionProvider->hasClass($classNameScope)) {
			return false;
		}

		$classReflection = $this->reflectionProvider->getClass($classNameScope);
		$localTypeAliases = $classReflection->getTypeAliases();
		return array_key_exists($aliasName, $localTypeAliases);
	}

	public function resolveTypeAlias(string $aliasName, NameScope $nameScope): ?Type
	{
		return $this->resolveTypeAliasWithArguments($aliasName, [], $nameScope);
	}

	public function resolveTypeAliasWithArguments(string $aliasName, array $arguments, NameScope $nameScope): ?Type
	{
		$resolvedAlias = $this->resolveGlobalTypeAlias($aliasName, $arguments, $nameScope)
			?? $this->resolveFunctionTypeAlias($aliasName, $arguments, $nameScope)
			?? $this->resolveLocalTypeAlias($aliasName, $arguments, $nameScope);
		if ($resolvedAlias === null) {
			return null;
		}

		[$typeAlias, $body, $isReference] = $resolvedAlias;
		if ($isReference) {
			// stands for the alias with the arguments it is being resolved with
			return $body;
		}
		if (!$typeAlias->isGeneric()) {
			return $arguments === [] ? $body : null;
		}

		$className = $nameScope->getClassNameForTypeAlias();
		$functionTypeAlias = $nameScope->getFunctionTypeAlias($aliasName);
		if ($functionTypeAlias !== null && $functionTypeAlias[0] instanceof TypeAlias && !array_key_exists($aliasName, $this->getGlobalTypeAliasNames())) {
			// declared where it is used, so every template it mentions means what it says
			$adaptParameterType = static fn (Type $type): Type => $type;
		} elseif ($className === null) {
			$adaptParameterType = $functionTypeAlias !== null ? static fn (Type $type): Type => self::resolveAllClassTemplatesToBounds($type) : static fn (Type $type): Type => $type;
		} else {
			$adaptParameterType = static fn (Type $type): Type => self::resolveForeignTemplatesToBounds($type, $className);
		}

		return $typeAlias->resolveWithArguments(
			$this->typeNodeResolver,
			$body,
			$arguments,
			$adaptParameterType,
		);
	}

	/**
	 * @param list<Type> $arguments
	 * @return array{TypeAlias, Type, bool}|null
	 */
	private function resolveGlobalTypeAlias(string $aliasName, array $arguments, NameScope $nameScope): ?array
	{
		$globalTypeAliasNames = $this->getGlobalTypeAliasNames();
		if (!array_key_exists($aliasName, $globalTypeAliasNames)) {
			return null;
		}

		$resolvedAlias = $this->resolveAlias($aliasName, $aliasName, $arguments, static fn (Type $type): Type => $type, function () use ($aliasName, $globalTypeAliasNames, $nameScope): TypeAlias {
			if (array_key_exists($aliasName, $this->globalTypeAliasObjects)) {
				return $this->globalTypeAliasObjects[$aliasName];
			}

			if ($this->reflectionProvider->hasClass($nameScope->resolveStringName($aliasName))) {
				throw new ShouldNotHappenException(sprintf('Type alias %s already exists as a class.', $aliasName));
			}

			[$key, $templateTagValueNodes] = $globalTypeAliasNames[$aliasName];
			$tokens = new TokenIterator($this->typeLexer->tokenize($this->globalTypeAliases[$key]));
			$typeNode = $this->typeParser->parse($tokens);
			$tokens->consumeTokenType(Lexer::TOKEN_END);

			return $this->globalTypeAliasObjects[$aliasName] = new TypeAlias($typeNode, new NameScope(null, []), $aliasName, $templateTagValueNodes);
		});
		if ($resolvedAlias !== null && $resolvedAlias[1] instanceof CircularTypeAliasErrorType) {
			throw new ShouldNotHappenException(sprintf('Circular definition for type alias %s.', $aliasName));
		}

		return $resolvedAlias;
	}

	/**
	 * The global aliases by their names. A key of the typeAliases parameter is the name of
	 * an alias, followed by its parameters if it has any, like `Foo<T of int, U = T>`.
	 *
	 * @return array<string, array{string, list<TemplateTagValueNode>}>
	 */
	private function getGlobalTypeAliasNames(): array
	{
		if ($this->globalTypeAliasNames !== null) {
			return $this->globalTypeAliasNames;
		}

		$names = [];
		foreach (array_keys($this->globalTypeAliases) as $key) {
			$tokens = new TokenIterator($this->typeLexer->tokenize($key));
			$name = $tokens->currentTokenValue();
			$tokens->consumeTokenType(Lexer::TOKEN_IDENTIFIER); // @phpstan-ignore missingType.checkedException
			$templateTagValueNodes = $tokens->isCurrentTokenType(Lexer::TOKEN_OPEN_ANGLE_BRACKET)
				? array_values($this->typeParser->parseTemplateTypes($tokens))
				: [];
			$tokens->consumeTokenType(Lexer::TOKEN_END); // @phpstan-ignore missingType.checkedException
			$names[$name] = [$key, $templateTagValueNodes];
		}

		return $this->globalTypeAliasNames = $names;
	}

	/**
	 * An alias declared or imported above the function or method the PHPDoc is in, or above one around it.
	 *
	 * @param list<Type> $arguments
	 * @return array{TypeAlias, Type, bool}|null
	 */
	private function resolveFunctionTypeAlias(string $aliasName, array $arguments, NameScope $nameScope): ?array
	{
		$functionTypeAlias = $nameScope->getFunctionTypeAlias($aliasName);
		if ($functionTypeAlias === null) {
			return null;
		}

		[$typeAliasOrImport, $key] = $functionTypeAlias;
		if ($typeAliasOrImport instanceof TypeAlias) {
			return $this->resolveAlias($key, $aliasName, $arguments, static fn (Type $type): Type => $type, static fn (): TypeAlias => $typeAliasOrImport);
		}

		$className = $nameScope->getClassNameForTypeAlias();

		return $this->resolveAlias(
			$key,
			$aliasName,
			$arguments,
			static fn (Type $type): Type => $className === null ? self::resolveAllClassTemplatesToBounds($type) : self::resolveForeignTemplatesToBounds($type, $className),
			function () use ($typeAliasOrImport): ?TypeAlias {
				$importedFrom = $typeAliasOrImport->getImportedFrom();
				if (!$this->reflectionProvider->hasClass($importedFrom)) {
					return null;
				}

				try {
					$typeAliases = $this->reflectionProvider->getClass($importedFrom)->getTypeAliases();
				} catch (CircularTypeAliasDefinitionException) {
					return TypeAlias::invalid();
				}

				return $typeAliases[$typeAliasOrImport->getImportedAlias()] ?? null;
			},
		);
	}

	/**
	 * @param list<Type> $arguments
	 * @return array{TypeAlias, Type, bool}|null
	 */
	private function resolveLocalTypeAlias(string $aliasName, array $arguments, NameScope $nameScope): ?array
	{
		if (!$nameScope->hasTypeAlias($aliasName)) {
			return null;
		}

		$className = $nameScope->getClassNameForTypeAlias();
		if ($className === null) {
			return null;
		}

		return $this->resolveAlias(
			$className . '::' . $aliasName,
			$aliasName,
			$arguments,
			static fn (Type $type): Type => self::resolveForeignTemplatesToBounds($type, $className),
			function () use ($className, $aliasName): ?TypeAlias {
				// prevent infinite recursion
				if (array_key_exists($className, $this->resolvingClassTypeAliases)) {
					return null;
				}

				if (!$this->reflectionProvider->hasClass($className)) {
					return null;
				}

				$this->resolvingClassTypeAliases[$className] = true;
				try {
					$localTypeAliases = $this->reflectionProvider->getClass($className)->getTypeAliases();
				} finally {
					unset($this->resolvingClassTypeAliases[$className]);
				}

				return $localTypeAliases[$aliasName] ?? null;
			},
		);
	}

	/**
	 * The alias and its resolved body, see TypeAlias::resolve().
	 *
	 * Inside the body of the alias, a reference to it is the RecursiveTypeReference
	 * the third element says it is.
	 *
	 * @param list<Type> $arguments
	 * @param callable(Type): Type $adapt applied to the body, like the templates of the class a local alias is imported from replaced by their bounds
	 * @param callable(): ?TypeAlias $findAlias
	 * @return array{TypeAlias, Type, bool}|null
	 */
	private function resolveAlias(string $key, string $aliasName, array $arguments, callable $adapt, callable $findAlias): ?array
	{
		if ($this->expanding !== [] && array_key_exists($key, $this->irregularAliases)) {
			[$irregularAlias] = $this->irregularAliases[$key];
			if (!$irregularAlias->isGeneric() && $arguments !== []) {
				return null;
			}
			$map = $irregularAlias->mapArguments($this->typeNodeResolver, $arguments, $adapt);
			if ($map instanceof ErrorType) {
				return [$irregularAlias, $map, true];
			}

			return [$irregularAlias, $this->expand($key, $aliasName, $irregularAlias, $adapt, $map), true];
		}

		$resolvedAlias = $this->resolvedTypeAliases->get($key);
		if ($resolvedAlias !== null) {
			return [$resolvedAlias[0], $resolvedAlias[1], false];
		}

		$unresolvedAlias = $findAlias();
		if ($unresolvedAlias === null) {
			return null;
		}

		// an imported alias is the one of the class that declares it, where the references
		// in its body resolve, so that they refer to it and not to another copy of it
		$declaringClassName = $unresolvedAlias->getDeclaringClassName();
		if ($declaringClassName !== null) {
			$declaringKey = $declaringClassName . '::' . $unresolvedAlias->getName();
			if ($declaringKey !== $key) {
				$declaredAlias = $this->resolveAlias(
					$declaringKey,
					$unresolvedAlias->getName(),
					$arguments,
					static fn (Type $type): Type => self::resolveForeignTemplatesToBounds($type, $declaringClassName),
					static fn (): TypeAlias => $unresolvedAlias,
				);
				if ($declaredAlias === null) {
					return null;
				}

				[$declaredTypeAlias, $declaredType, $isReference] = $declaredAlias;
				$importedType = $adapt($declaredType);
				if (!$isReference && !RecursiveType::hasFreeReferences($importedType)) {
					$this->resolvedTypeAliases->set($key, [$declaredTypeAlias, $importedType], 0);
				}

				return [$declaredTypeAlias, $importedType, $isReference];
			}
		}

		if (array_key_exists($key, $this->inProcess)) {
			$irregular = $this->findIrregularRecursion($key, $unresolvedAlias, $arguments);
			if ($irregular !== null) {
				[$start, $growingLink] = $irregular;
				$cycle = [[$key, $unresolvedAlias, $aliasName]];
				for ($i = $start; $i < count($this->resolving); $i++) {
					$cycle[] = [$this->resolving[$i][0], $this->resolving[$i][1], $this->resolving[$i][3]];
				}
				foreach ($cycle as [$cycleKey, $cycleAlias, $cycleAliasName]) {
					$this->irregularAliases[$cycleKey] = [
						$cycleAlias,
						$cycleAliasName,
						$growingLink !== null || ($this->irregularAliases[$cycleKey][2] ?? false),
					];
				}

				if ($growingLink !== null) {
					return [$unresolvedAlias, new ErrorType(sprintf(
						'Type alias %1$s refers to %2$s with a type argument that contains a parameter of %1$s, so its expansion would never end.',
						$growingLink[0]->describe(),
						$growingLink[1]->describe(),
					)), true];
				}

				// a stand-in until the outermost alias of the cycle is expanded, see below
				return [$unresolvedAlias, new RecursiveTypeReference($key, $aliasName), true];
			}

			return [$unresolvedAlias, new RecursiveTypeReference($key, $aliasName), true];
		}

		$this->inProcess[$key] = true;
		$this->resolving[] = [$key, $unresolvedAlias, $arguments, $aliasName];

		try {
			$resolvedAliasType = $adapt($unresolvedAlias->resolve($this->typeNodeResolver));
			$resolvedAliasType = self::bindRecursion($resolvedAliasType, $key, $aliasName);
		} finally {
			array_pop($this->resolving);
			unset($this->inProcess[$key]);
		}

		if (array_key_exists($key, $this->irregularAliases)) {
			foreach ($this->resolving as [$resolvingKey]) {
				if (array_key_exists($resolvingKey, $this->irregularAliases)) {
					// the outermost alias of the cycle expands it
					return [$unresolvedAlias, $resolvedAliasType, false];
				}
			}

			$growing = false;
			foreach ($this->irregularAliases as [, , $growingAlias]) {
				$growing = $growing || $growingAlias;
			}
			try {
				if (!$growing) {
					// the body again, with each reference expanded with the types it passes on, which
					// are only the parameters and types that contain none, so there are finitely many
					$outerExpansionCount = $this->expansionCount;
					$this->expansionCount = 0;
					try {
						$resolvedAliasType = $this->expand(
							$key,
							$aliasName,
							$unresolvedAlias,
							$adapt,
							$unresolvedAlias->getParameterTypes($this->typeNodeResolver),
						);
					} finally {
						$this->expansionCount = $outerExpansionCount;
					}
				}
			} finally {
				$this->irregularAliases = [];
			}
		}

		// an alias that refers to another one being resolved, like B in A = array<B>
		// and B = A|int, is only what it is inside that one
		if (!RecursiveType::hasFreeReferences($resolvedAliasType)) {
			// resolved local alias types transitively pin ClassReflections and their whole
			// reflection trees, so the cache is bounded and evicts the least recently used
			$this->resolvedTypeAliases->set($key, [$unresolvedAlias, $resolvedAliasType], 0);
		}

		return [$unresolvedAlias, $resolvedAliasType, false];
	}

	/**
	 * The alias with its parameters standing for the types in $map. An alias it reaches
	 * again with the same types refers back to that level, so the expansion ends when there
	 * are finitely many.
	 *
	 * @param callable(Type): Type $adapt
	 * @param array<string, Type> $map
	 */
	private function expand(string $key, string $aliasName, TypeAlias $alias, callable $adapt, array $map): Type
	{
		$values = array_values($map);
		foreach ($this->expanding as [$expandingKey, $expandingValues, $id]) {
			if ($expandingKey !== $key || count($expandingValues) !== count($values)) {
				continue;
			}
			foreach ($values as $i => $value) {
				if (!$value->equals($expandingValues[$i])) {
					continue 2;
				}
			}

			return new RecursiveTypeReference($id, $aliasName);
		}

		$id = sprintf('%s#%d', $key, $this->expansionCount++);
		$this->expanding[] = [$key, $values, $id];
		try {
			$body = $adapt($alias->resolveWithMap($this->typeNodeResolver, $map));
		} finally {
			array_pop($this->expanding);
		}

		return self::bindRecursion($body, $id, $aliasName);
	}

	/**
	 * A reference to an alias in its own body stands for the alias with the arguments it is
	 * being resolved with, so every alias on the way back to it has to pass on its own
	 * parameters, in order. Otherwise the cycle is irregular: when the arguments are only
	 * parameters, like `Swapped<A, B> = array{A, list<Swapped<B, A>>}`, or types that contain
	 * none, finitely many instances repeat and expand() makes them a recursive type. When an
	 * argument contains a parameter, like `Foo<T> = array<Foo<list<T>>>`, each level would be
	 * another type and the expansion would never end.
	 *
	 * @param list<Type> $arguments
	 * @return array{int, array{TypeAlias, TypeAlias}|null}|null where the cycle starts on the stack, and the referring
	 *                                                         and the referred alias of a link that grows
	 */
	private function findIrregularRecursion(string $key, TypeAlias $alias, array $arguments): ?array
	{
		$start = null;
		foreach ($this->resolving as $i => [$resolvingKey]) {
			if ($resolvingKey !== $key) {
				continue;
			}
			$start = $i;
		}
		if ($start === null) {
			return null;
		}

		$links = [];
		for ($i = $start + 1; $i < count($this->resolving); $i++) {
			$links[] = [$this->resolving[$i - 1][1], $this->resolving[$i][1], $this->resolving[$i][2]];
		}
		$links[] = [$this->resolving[count($this->resolving) - 1][1], $alias, $arguments];

		$irregular = false;
		foreach ($links as [$referring, $referred, $linkArguments]) {
			if (self::passesOwnParameters($referring, $referred, $linkArguments)) {
				continue;
			}
			$irregular = true;
			if (self::growsParameters($referring, $linkArguments)) {
				return [$start, [$referring, $referred]];
			}
		}

		return $irregular ? [$start, null] : null;
	}

	/**
	 * @param list<Type> $arguments
	 */
	private static function growsParameters(TypeAlias $referring, array $arguments): bool
	{
		$scope = $referring->getTemplateTypeScope();
		foreach ($arguments as $argument) {
			if ($argument instanceof TemplateType && $argument->getScope()->equals($scope)) {
				continue;
			}
			$containsParameter = false;
			TypeTraverser::map($argument, static function (Type $type, callable $traverse) use ($scope, &$containsParameter): Type {
				if ($type instanceof TemplateType && $type->getScope()->equals($scope)) {
					$containsParameter = true;
					return $type;
				}

				return $traverse($type);
			});
			if ($containsParameter) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<Type> $arguments
	 */
	private static function passesOwnParameters(TypeAlias $referring, TypeAlias $referred, array $arguments): bool
	{
		$names = $referring->getTemplateNames();
		if (count($arguments) !== count($names) || count($referred->getTemplateNames()) !== count($names)) {
			return false;
		}

		$scope = $referring->getTemplateTypeScope();
		foreach ($arguments as $i => $argument) {
			if (
				!$argument instanceof TemplateType
				|| $argument->getName() !== $names[$i]
				|| !$argument->getScope()->equals($scope)
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An alias that refers to itself, like `Selection = array<string, true|Selection>`,
	 * is a type that contains itself. One that is nothing but itself and other types,
	 * like `A = A|int` or `A = B` and `B = A`, is circular.
	 *
	 */
	private static function bindRecursion(Type $type, string $id, string $aliasName): Type
	{
		if (!RecursiveType::hasFreeReferences($type, $id)) {
			return $type;
		}

		if (!RecursiveType::isGuarded($type, $id)) {
			return new CircularTypeAliasErrorType();
		}

		return new RecursiveType($type, $id, $aliasName);
	}

	/**
	 * An alias imported above a function outside of a class may mention the templates of the class
	 * it is imported from, which mean nothing there, so they are replaced by their bounds.
	 */
	private static function resolveAllClassTemplatesToBounds(Type $type): Type
	{
		// a type with no template has none to replace, and a big alias body is costly to rebuild
		if (!$type->hasTemplateOrLateResolvableType()) {
			return $type;
		}

		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if (!$type instanceof TemplateType) {
				return $traverse($type);
			}

			$scope = $type->getScope();
			if ($scope->getFunctionName() !== null || $scope->getClassName() === null) {
				return $traverse($type);
			}

			return $traverse($type->getBound());
		});
	}

	/**
	 * An alias imported from another class may mention that class's templates,
	 * which mean nothing in $className, so they are replaced by their bounds.
	 */
	private static function resolveForeignTemplatesToBounds(Type $type, string $className): Type
	{
		// a type with no template has none to replace, and a big alias body is costly to rebuild
		if (!$type->hasTemplateOrLateResolvableType()) {
			return $type;
		}

		return TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($className): Type {
			if (!$type instanceof TemplateType) {
				return $traverse($type);
			}

			$scope = $type->getScope();
			if ($scope->getFunctionName() !== null || $scope->getClassName() === null || $scope->getClassName() === $className) {
				return $traverse($type);
			}

			return $traverse($type->getBound());
		});
	}

}
