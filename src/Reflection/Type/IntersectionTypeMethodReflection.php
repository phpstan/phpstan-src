<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Type;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedFunctionVariant;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\SideEffects;
use PHPStan\Reflection\SideEffectsFactory;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function count;
use function implode;
use function is_bool;

final class IntersectionTypeMethodReflection implements ExtendedMethodReflection
{

	private ?ExtendedMethodReflection $methodWithMostParameters = null;

	/**
	 * @param ExtendedMethodReflection[] $methods
	 */
	public function __construct(private string $methodName, private array $methods)
	{
	}

	public function getDeclaringClass(): ClassReflection
	{
		return $this->getMethodWithMostParameters()->getDeclaringClass();
	}

	public function isStatic(): bool
	{
		foreach ($this->methods as $method) {
			if ($method->isStatic()) {
				return true;
			}
		}

		return false;
	}

	public function isPrivate(): bool
	{
		foreach ($this->methods as $method) {
			if (!$method->isPrivate()) {
				return false;
			}
		}

		return true;
	}

	public function isPublic(): bool
	{
		foreach ($this->methods as $method) {
			if ($method->isPublic()) {
				return true;
			}
		}

		return false;
	}

	public function getName(): string
	{
		return $this->methodName;
	}

	public function getPrototype(): ClassMemberReflection
	{
		return $this;
	}

	/**
	 * The object is every member at once, so a call that suits the method of any
	 * member suits it - the members' variants are alternatives, like the overloads
	 * of one function. Each returns what every member's method returns.
	 */
	public function getVariants(): array
	{
		$returnTypes = [];
		$phpDocReturnTypes = [];
		$nativeReturnTypes = [];
		$variants = [];
		$declaringClassNames = [];
		foreach ($this->methods as $method) {
			// members that inherit one method would otherwise repeat its variants,
			// but each resolves its return type with its own type arguments
			$declaringClassName = $method->getDeclaringClass()->getName();
			$isRepeated = isset($declaringClassNames[$declaringClassName]);
			$declaringClassNames[$declaringClassName] = true;
			foreach ($method->getVariants() as $acceptor) {
				if (!$isRepeated) {
					$variants[] = $acceptor;
				}
				$returnTypes[] = $acceptor->getReturnType();
				$phpDocReturnTypes[] = $acceptor->getPhpDocReturnType();
				$nativeReturnTypes[] = $acceptor->getNativeReturnType();
			}
		}

		$returnType = TypeCombinator::intersect(...$returnTypes);
		$phpDocReturnType = TypeCombinator::intersect(...$phpDocReturnTypes);
		$nativeReturnType = TypeCombinator::intersect(...$nativeReturnTypes);

		return array_map(static fn (ExtendedParametersAcceptor $acceptor): ExtendedParametersAcceptor => new ExtendedFunctionVariant(
			$acceptor->getTemplateTypeMap(),
			$acceptor->getResolvedTemplateTypeMap(),
			$acceptor->getParameters(),
			$acceptor->isVariadic(),
			$returnType,
			$phpDocReturnType,
			$nativeReturnType,
			$acceptor->getCallSiteVarianceMap(),
		), BleedingEdgeToggle::isBleedingEdge() ? $variants : $this->getMethodWithMostParameters()->getVariants());
	}

	public function getOnlyVariant(): ExtendedParametersAcceptor
	{
		$variants = $this->getVariants();
		if (count($variants) === 1) {
			return $variants[0];
		}

		return ParametersAcceptorSelector::combineAcceptors($variants);
	}

	public function getNamedArgumentsVariants(): ?array
	{
		return null;
	}

	public function isDeprecated(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->isDeprecated());
	}

	public function getDeprecatedDescription(): ?string
	{
		$descriptions = [];
		foreach ($this->methods as $method) {
			if (!$method->isDeprecated()->yes()) {
				continue;
			}
			$description = $method->getDeprecatedDescription();
			if ($description === null) {
				continue;
			}

			$descriptions[] = $description;
		}

		if (count($descriptions) === 0) {
			return null;
		}

		return implode(' ', $descriptions);
	}

	public function isFinal(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->isFinal());
	}

	public function isFinalByKeyword(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->isFinalByKeyword());
	}

	public function isInternal(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->isInternal());
	}

	public function isBuiltin(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => is_bool($method->isBuiltin()) ? TrinaryLogic::createFromBoolean($method->isBuiltin()) : $method->isBuiltin());
	}

	public function getThrowType(): ?Type
	{
		$types = [];

		foreach ($this->methods as $method) {
			$type = $method->getThrowType();
			if ($type === null) {
				continue;
			}

			$types[] = $type;
		}

		if (count($types) === 0) {
			return null;
		}

		$result = $types[0];
		for ($i = 1, $count = count($types); $i < $count; $i++) {
			$result = TypeCombinator::intersect($result, $types[$i]);
		}
		return $result;
	}

	public function hasSideEffects(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->hasSideEffects());
	}

	public function isPure(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->isPure());
	}

	public function getPureUnlessCallableIsImpureParameters(): array
	{
		return MergedConditionalPurityParameters::mergePureUnlessCallableIsImpure($this->methods);
	}

	public function getPureUnlessParameterPassedParameters(): array
	{
		return MergedConditionalPurityParameters::mergePureUnlessParameterPassed($this->methods);
	}

	public function getSideEffects(): SideEffects
	{
		return SideEffectsFactory::createFromReflection($this);
	}

	public function getDocComment(): ?string
	{
		return null;
	}

	public function getAsserts(): Assertions
	{
		$assertions = Assertions::createEmpty();

		foreach ($this->methods as $method) {
			$assertions = $assertions->union($method->getAsserts());
		}

		return $assertions;
	}

	public function acceptsNamedArguments(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (MethodReflection $method): TrinaryLogic => $method->acceptsNamedArguments());
	}

	public function getSelfOutType(): ?Type
	{
		return null;
	}

	public function returnsByReference(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->returnsByReference());
	}

	public function isAbstract(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => is_bool($method->isAbstract()) ? TrinaryLogic::createFromBoolean($method->isAbstract()) : $method->isAbstract());
	}

	public function getAttributes(): array
	{
		return $this->getMethodWithMostParameters()->getAttributes();
	}

	public function mustUseReturnValue(): TrinaryLogic
	{
		return TrinaryLogic::lazyMaxMin($this->methods, static fn (ExtendedMethodReflection $method): TrinaryLogic => $method->mustUseReturnValue());
	}

	public function getResolvedPhpDoc(): ?ResolvedPhpDocBlock
	{
		return $this->getMethodWithMostParameters()->getResolvedPhpDoc();
	}

	/**
	 * Since every intersected method should be compatible,
	 * selects the method whose variant has the widest parameter list,
	 * so intersection ordering does not affect call validation.
	 */
	private function getMethodWithMostParameters(): ExtendedMethodReflection
	{
		if ($this->methodWithMostParameters !== null) {
			return $this->methodWithMostParameters;
		}

		$methodWithMostParameters = $this->methods[0];
		$maxParameters = 0;
		$maxIsVariadic = false;
		foreach ($this->methods as $method) {
			foreach ($method->getVariants() as $variant) {
				// a variadic signature accepts any number of arguments,
				// so it always wins over a non-variadic one
				if ($maxIsVariadic && !$variant->isVariadic()) {
					continue;
				}

				if (
					$maxIsVariadic === $variant->isVariadic()
					&& count($variant->getParameters()) <= $maxParameters
				) {
					continue;
				}

				$maxParameters = count($variant->getParameters());
				$maxIsVariadic = $variant->isVariadic();
				$methodWithMostParameters = $method;
			}
		}

		$this->methodWithMostParameters = $methodWithMostParameters;

		return $methodWithMostParameters;
	}

}
