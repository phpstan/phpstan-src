<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\NameScope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\LruCache;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Generic\TemplateType;
use function array_key_exists;
use function sprintf;

#[AutowiredService(as: TypeAliasResolver::class)]
final class UsefulTypeAliasResolver implements TypeAliasResolver
{

	/** @var array<string, Type> */
	private array $resolvedGlobalTypeAliases = [];

	/** @var LruCache<Type> */
	private LruCache $resolvedLocalTypeAliases;

	/** @var array<string, true> */
	private array $resolvingClassTypeAliases = [];

	/** @var array<string, true> */
	private array $inProcess = [];

	/**
	 * @param array<string, string> $globalTypeAliases
	 */
	public function __construct(
		#[AutowiredParameter(ref: '%typeAliases%')]
		private array $globalTypeAliases,
		private TypeStringResolver $typeStringResolver,
		private TypeNodeResolver $typeNodeResolver,
		private ReflectionProvider $reflectionProvider,
		#[AutowiredParameter(ref: '%cache.resolvedLocalTypeAliasesCountMax%')]
		int $resolvedLocalTypeAliasesCountMax,
	)
	{
		$this->resolvedLocalTypeAliases = new LruCache($resolvedLocalTypeAliasesCountMax);
	}

	public function hasTypeAlias(string $aliasName, ?string $classNameScope): bool
	{
		$hasGlobalTypeAlias = array_key_exists($aliasName, $this->globalTypeAliases);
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
		return $this->resolveLocalTypeAlias($aliasName, $nameScope)
			?? $this->resolveGlobalTypeAlias($aliasName, $nameScope);
	}

	private function resolveLocalTypeAlias(string $aliasName, NameScope $nameScope): ?Type
	{
		if (array_key_exists($aliasName, $this->globalTypeAliases)) {
			return null;
		}

		if (!$nameScope->hasTypeAlias($aliasName)) {
			return null;
		}

		$className = $nameScope->getClassNameForTypeAlias();
		if ($className === null) {
			return null;
		}

		$aliasNameInClassScope = $className . '::' . $aliasName;

		$resolvedAliasType = $this->resolvedLocalTypeAliases->get($aliasNameInClassScope);
		if ($resolvedAliasType !== null) {
			return $resolvedAliasType;
		}

		// prevent infinite recursion
		if (array_key_exists($className, $this->resolvingClassTypeAliases)) {
			return null;
		}

		$this->resolvingClassTypeAliases[$className] = true;

		if (!$this->reflectionProvider->hasClass($className)) {
			unset($this->resolvingClassTypeAliases[$className]);
			return null;
		}

		$classReflection = $this->reflectionProvider->getClass($className);
		$localTypeAliases = $classReflection->getTypeAliases();

		unset($this->resolvingClassTypeAliases[$className]);

		if (!array_key_exists($aliasName, $localTypeAliases)) {
			return null;
		}

		if (array_key_exists($aliasNameInClassScope, $this->inProcess)) {
			return new RecursiveTypeReference($aliasNameInClassScope, $aliasName);
		}

		$this->inProcess[$aliasNameInClassScope] = true;

		try {
			$unresolvedAlias = $localTypeAliases[$aliasName];
			$resolvedAliasType = self::resolveForeignTemplatesToBounds(
				$unresolvedAlias->resolve($this->typeNodeResolver),
				$className,
			);
			$resolvedAliasType = self::bindRecursion($resolvedAliasType, $aliasNameInClassScope, $aliasName);
		} finally {
			unset($this->inProcess[$aliasNameInClassScope]);
		}

		// an alias that refers to another one being resolved, like B in A = array<B>
		// and B = A|int, is only what it is inside that one
		if (!RecursiveType::hasFreeReferences($resolvedAliasType)) {
			// resolved alias types transitively pin ClassReflections and their whole
			// reflection trees, so the cache is bounded and evicts the least recently used
			$this->resolvedLocalTypeAliases->set($aliasNameInClassScope, $resolvedAliasType, 0);
		}

		return $resolvedAliasType;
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
	 * An alias imported from another class may mention that class's templates,
	 * which mean nothing in $className, so they are replaced by their bounds.
	 */
	private static function resolveForeignTemplatesToBounds(Type $type, string $className): Type
	{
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

	private function resolveGlobalTypeAlias(string $aliasName, NameScope $nameScope): ?Type
	{
		if (!array_key_exists($aliasName, $this->globalTypeAliases)) {
			return null;
		}

		if (array_key_exists($aliasName, $this->resolvedGlobalTypeAliases)) {
			return $this->resolvedGlobalTypeAliases[$aliasName];
		}

		if ($this->reflectionProvider->hasClass($nameScope->resolveStringName($aliasName))) {
			throw new ShouldNotHappenException(sprintf('Type alias %s already exists as a class.', $aliasName));
		}

		if (array_key_exists($aliasName, $this->inProcess)) {
			return new RecursiveTypeReference($aliasName, $aliasName);
		}

		$this->inProcess[$aliasName] = true;

		try {
			$aliasTypeString = $this->globalTypeAliases[$aliasName];
			$aliasType = self::bindRecursion($this->typeStringResolver->resolve($aliasTypeString), $aliasName, $aliasName);
		} finally {
			unset($this->inProcess[$aliasName]);
		}

		if ($aliasType instanceof CircularTypeAliasErrorType) {
			throw new ShouldNotHappenException(sprintf('Circular definition for type alias %s.', $aliasName));
		}

		if (!RecursiveType::hasFreeReferences($aliasType)) {
			$this->resolvedGlobalTypeAliases[$aliasName] = $aliasType;
		}

		return $aliasType;
	}

}
