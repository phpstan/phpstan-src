<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Php;

use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionParameter;
use PHPStan\DependencyInjection\GenerateFactory;
use PHPStan\Internal\DeprecatedAttributeHelper;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\PhpDoc\Tag\AssertTag;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\AttributeReflectionFactory;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedFunctionVariant;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\MethodPrototypeReflection;
use PHPStan\Reflection\ParameterAllowedConstantsMapProvider;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\SideEffects;
use PHPStan\Reflection\SideEffectsFactory;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StringType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypehintHelper;
use PHPStan\Type\VoidType;
use ReflectionException;
use function array_map;
use function array_unshift;
use function explode;
use function in_array;
use function strtolower;
use const PHP_VERSION_ID;

/**
 * @api
 */
#[GenerateFactory(interface: PhpMethodReflectionFactory::class)]
#[ReferencedByTurboExtension(key: 'phpMethodReflection')]
final class PhpMethodReflection implements ExtendedMethodReflection
{

	/** @var list<PhpParameterReflection>|null */
	private ?array $parameters = null;

	private ?Type $returnType = null;

	private ?Type $nativeReturnType = null;

	/** @var list<ExtendedFunctionVariant>|null */
	private ?array $variants = null;

	private ?string $name = null;

	private ?SideEffects $sideEffects = null;

	/**
	 * @param Type[] $phpDocParameterTypes
	 * @param Type[] $phpDocParameterOutTypes
	 * @param array<string, TrinaryLogic> $immediatelyInvokedCallableParameters
	 * @param array<string, Type> $phpDocClosureThisTypeParameters
	 * @param list<AttributeReflection> $attributes
	 * @param array<string, bool> $pureUnlessCallableIsImpureParameters
	 * @param array<string, bool> $pureUnlessParameterPassedParameters
	 * @param list<string>|null $effects
	 */
	public function __construct(
		private InitializerExprTypeResolver $initializerExprTypeResolver,
		private ClassReflection $declaringClass,
		private ?ClassReflection $declaringTrait,
		private ReflectionMethod $reflection,
		private ReflectionProvider $reflectionProvider,
		private AttributeReflectionFactory $attributeReflectionFactory,
		private ParameterAllowedConstantsMapProvider $allowedConstantsMapProvider,
		private TemplateTypeMap $templateTypeMap,
		private array $phpDocParameterTypes,
		private ?Type $phpDocReturnType,
		private ?Type $phpDocThrowType,
		private ?ResolvedPhpDocBlock $resolvedPhpDocBlock,
		private ?string $deprecatedDescription,
		private bool $isDeprecated,
		private bool $isInternal,
		private bool $isFinal,
		private ?bool $isPure,
		private Assertions $asserts,
		private bool $acceptsNamedArguments,
		private ?Type $selfOutType,
		private ?string $phpDocComment,
		private array $phpDocParameterOutTypes,
		private array $immediatelyInvokedCallableParameters,
		private array $phpDocClosureThisTypeParameters,
		private array $attributes,
		private array $pureUnlessCallableIsImpureParameters,
		private array $pureUnlessParameterPassedParameters,
		private ?array $effects = null,
	)
	{
	}

	public function getDeclaringClass(): ClassReflection
	{
		return $this->declaringClass;
	}

	public function getDeclaringTrait(): ?ClassReflection
	{
		return $this->declaringTrait;
	}

	/**
	 * @return self|MethodPrototypeReflection
	 */
	public function getPrototype(): ClassMemberReflection
	{
		try {
			$prototypeMethod = $this->reflection->getPrototype();
			$prototypeDeclaringClass = $this->declaringClass->getAncestorWithClassName($prototypeMethod->getDeclaringClass()->getName());
			if ($prototypeDeclaringClass === null) {
				$prototypeDeclaringClass = $this->reflectionProvider->getClass($prototypeMethod->getDeclaringClass()->getName());
			}

			if (!$prototypeDeclaringClass->hasNativeMethod($prototypeMethod->getName())) {
				return $this;
			}

			$tentativeReturnType = null;
			if ($prototypeMethod->getTentativeReturnType() !== null) {
				$tentativeReturnType = TypehintHelper::decideTypeFromReflection($prototypeMethod->getTentativeReturnType(), selfClass: $prototypeDeclaringClass);
			}

			return new MethodPrototypeReflection(
				$prototypeMethod->getName(),
				$prototypeDeclaringClass,
				$prototypeMethod->isStatic(),
				$prototypeMethod->isPrivate(),
				$prototypeMethod->isPublic(),
				$prototypeMethod->isAbstract(),
				$prototypeMethod->isInternal(),
				$prototypeDeclaringClass->getNativeMethod($prototypeMethod->getName())->getVariants(),
				$tentativeReturnType,
			);
		} catch (ReflectionException) {
			return $this;
		}
	}

	public function isStatic(): bool
	{
		return $this->reflection->isStatic();
	}

	public function getName(): string
	{
		if ($this->name !== null) {
			return $this->name;
		}

		$name = $this->reflection->getName();
		$lowercaseName = strtolower($name);
		if ($lowercaseName === $name) {
			if (PHP_VERSION_ID >= 80000) {
				return $this->name = $name;
			}

			// fix for https://bugs.php.net/bug.php?id=74939
			foreach ($this->getDeclaringClass()->getNativeReflection()->getTraitAliases() as $traitTarget) {
				$correctName = $this->getMethodNameWithCorrectCase($name, $traitTarget);
				if ($correctName !== null) {
					$name = $correctName;
					break;
				}
			}
		}

		return $this->name = $name;
	}

	private function getMethodNameWithCorrectCase(string $lowercaseMethodName, string $traitTarget): ?string
	{
		$trait = explode('::', $traitTarget)[0];
		$traitReflection = $this->reflectionProvider->getClass($trait)->getNativeReflection();
		foreach ($traitReflection->getTraitAliases() as $methodAlias => $aliasTraitTarget) {
			if ($lowercaseMethodName === strtolower($methodAlias)) {
				return $methodAlias;
			}

			$correctName = $this->getMethodNameWithCorrectCase($lowercaseMethodName, $aliasTraitTarget);
			if ($correctName !== null) {
				return $correctName;
			}
		}

		return null;
	}

	/**
	 * @return list<ExtendedParametersAcceptor>
	 */
	public function getVariants(): array
	{
		return $this->variants ??= [
			new ExtendedFunctionVariant(
				$this->templateTypeMap,
				null,
				$this->getParameters(),
				$this->isVariadic(),
				$this->getReturnType(),
				$this->getPhpDocReturnType(),
				$this->getNativeReturnType(),
			),
		];
	}

	public function getOnlyVariant(): ExtendedParametersAcceptor
	{
		return $this->getVariants()[0];
	}

	/**
	 * @phpstan-assert-if-true !null $this->getHookedPropertyName()
	 * @phpstan-assert-if-true !null $this->getPropertyHookName()
	 */
	public function isPropertyHook(): bool
	{
		return $this->reflection->getBetterReflection()->isHook();
	}

	public function getHookedPropertyName(): ?string
	{
		return $this->reflection->getBetterReflection()->getHookProperty()?->getName();
	}

	/**
	 * @return 'get'|'set'|null
	 */
	public function getPropertyHookName(): ?string
	{
		$betterReflection = $this->reflection->getBetterReflection();
		$hookProperty = $betterReflection->getHookProperty();
		if ($hookProperty === null) {
			return null;
		}

		return $hookProperty->getHook('get') === $betterReflection ? 'get' : 'set';
	}

	public function getNamedArgumentsVariants(): ?array
	{
		return null;
	}

	/**
	 * @return list<ExtendedParameterReflection>
	 */
	private function getParameters(): array
	{
		return $this->parameters ??= array_map(fn (ReflectionParameter $reflection): PhpParameterReflection => new PhpParameterReflection(
			$this->initializerExprTypeResolver,
			$reflection,
			$this->phpDocParameterTypes[$reflection->getName()] ?? null,
			$this->getDeclaringClass(),
			$this->phpDocParameterOutTypes[$reflection->getName()] ?? null,
			$this->immediatelyInvokedCallableParameters[$reflection->getName()] ?? TrinaryLogic::createMaybe(),
			$this->phpDocClosureThisTypeParameters[$reflection->getName()] ?? null,
			$this->attributeReflectionFactory->fromNativeReflection($reflection->getAttributes(), InitializerExprContext::fromReflectionParameter($reflection)),
			$this->allowedConstantsMapProvider->getForMethodParameter($this->declaringClass->getName(), $this->reflection->getName(), $reflection->getName()),
			TrinaryLogic::createFromBoolean($this->pureUnlessCallableIsImpureParameters[$reflection->getName()] ?? false),
			TrinaryLogic::createFromBoolean($this->pureUnlessParameterPassedParameters[$reflection->getName()] ?? false),
		), $this->reflection->getParameters());
	}

	private function isVariadic(): bool
	{
		return $this->reflection->isVariadic();
	}

	public function isPrivate(): bool
	{
		return $this->reflection->isPrivate();
	}

	public function isPublic(): bool
	{
		return $this->reflection->isPublic();
	}

	private function getReturnType(): Type
	{
		if ($this->returnType === null) {
			$name = strtolower($this->getName());
			$returnType = $this->reflection->getReturnType();
			if ($returnType === null) {
				if (in_array($name, ['__construct', '__destruct', '__unset', '__wakeup', '__clone'], true)) {
					return $this->returnType = TypehintHelper::decideType(new VoidType(), $this->phpDocReturnType);
				}
				if ($name === '__tostring') {
					return $this->returnType = TypehintHelper::decideType(new StringType(), $this->phpDocReturnType);
				}
				if ($name === '__isset') {
					return $this->returnType = TypehintHelper::decideType(new BooleanType(), $this->phpDocReturnType);
				}
				if ($name === '__sleep') {
					return $this->returnType = TypehintHelper::decideType(new ArrayType(new IntegerType(), new StringType()), $this->phpDocReturnType);
				}
				if ($name === '__set_state') {
					return $this->returnType = TypehintHelper::decideType(new ObjectWithoutClassType(), $this->phpDocReturnType);
				}
			}

			$this->returnType = TypehintHelper::decideTypeFromReflection(
				$returnType,
				$this->phpDocReturnType,
				$this->declaringClass,
			);
		}

		return $this->returnType;
	}

	private function getPhpDocReturnType(): Type
	{
		if ($this->phpDocReturnType !== null) {
			return $this->phpDocReturnType;
		}

		return new MixedType();
	}

	private function getNativeReturnType(): Type
	{
		return $this->nativeReturnType ??= TypehintHelper::decideTypeFromReflection(
			$this->reflection->getReturnType(),
			selfClass: $this->declaringClass,
		);
	}

	public function getDeprecatedDescription(): ?string
	{
		if ($this->isDeprecated) {
			return $this->deprecatedDescription;
		}

		if ($this->reflection->isDeprecated()) {
			$attributes = $this->reflection->getBetterReflection()->getAttributes();
			return DeprecatedAttributeHelper::getDeprecatedDescription($attributes);
		}

		return null;
	}

	public function isDeprecated(): TrinaryLogic
	{
		if ($this->isDeprecated) {
			return TrinaryLogic::createYes();
		}

		return TrinaryLogic::createFromBoolean($this->reflection->isDeprecated());
	}

	public function isInternal(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean($this->isInternal);
	}

	public function isBuiltin(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean($this->reflection->isInternal());
	}

	public function isFinal(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean($this->isFinal || $this->reflection->isFinal());
	}

	public function isFinalByKeyword(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean($this->reflection->isFinal());
	}

	public function isAbstract(): bool
	{
		return $this->reflection->isAbstract();
	}

	public function getThrowType(): ?Type
	{
		return $this->phpDocThrowType;
	}

	public function hasSideEffects(): TrinaryLogic
	{
		// a void function that is pure unless its callable is impure has only the callable's effects
		if (
			strtolower($this->getName()) !== '__construct'
			&& $this->getReturnType()->isVoid()->yes()
			&& !in_array(true, $this->pureUnlessCallableIsImpureParameters, true)
		) {
			return TrinaryLogic::createYes();
		}
		if ($this->isPure !== null) {
			return TrinaryLogic::createFromBoolean(!$this->isPure);
		}

		if ((new ThisType($this->declaringClass->withoutFinalByKeywordOverride()))->isSuperTypeOf($this->getReturnType())->yes()) {
			return TrinaryLogic::createYes();
		}

		return TrinaryLogic::createMaybe();
	}

	public function getAsserts(): Assertions
	{
		return $this->asserts;
	}

	public function acceptsNamedArguments(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean(
			$this->declaringClass->acceptsNamedArguments() && $this->acceptsNamedArguments,
		);
	}

	public function getSelfOutType(): ?Type
	{
		return $this->selfOutType;
	}

	public function getDocComment(): ?string
	{
		return $this->phpDocComment;
	}

	public function returnsByReference(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean($this->reflection->returnsReference());
	}

	public function isPure(): TrinaryLogic
	{
		if ($this->isPure === null) {
			return TrinaryLogic::createMaybe();
		}

		return TrinaryLogic::createFromBoolean($this->isPure);
	}

	/**
	 * @return array<string, TrinaryLogic>
	 */
	public function getPureUnlessCallableIsImpureParameters(): array
	{
		return array_map(static fn (bool $value): TrinaryLogic => TrinaryLogic::createFromBoolean($value), $this->pureUnlessCallableIsImpureParameters);
	}

	/**
	 * @return array<string, TrinaryLogic>
	 */
	public function getPureUnlessParameterPassedParameters(): array
	{
		return array_map(static fn (bool $value): TrinaryLogic => TrinaryLogic::createFromBoolean($value), $this->pureUnlessParameterPassedParameters);
	}

	public function getSideEffects(): SideEffects
	{
		return $this->sideEffects ??= SideEffectsFactory::createFromReflection($this, $this->effects);
	}

	public function changePropertyGetHookPhpDocType(Type $phpDocType): self
	{
		return new self(
			$this->initializerExprTypeResolver,
			$this->declaringClass,
			$this->declaringTrait,
			$this->reflection,
			$this->reflectionProvider,
			$this->attributeReflectionFactory,
			$this->allowedConstantsMapProvider,
			$this->templateTypeMap,
			$this->phpDocParameterTypes,
			$phpDocType,
			$this->phpDocThrowType,
			$this->resolvedPhpDocBlock,
			$this->deprecatedDescription,
			$this->isDeprecated,
			$this->isInternal,
			$this->isFinal,
			$this->isPure,
			$this->asserts,
			$this->acceptsNamedArguments,
			$this->selfOutType,
			$this->phpDocComment,
			$this->phpDocParameterOutTypes,
			$this->immediatelyInvokedCallableParameters,
			$this->phpDocClosureThisTypeParameters,
			$this->attributes,
			$this->pureUnlessCallableIsImpureParameters,
			$this->pureUnlessParameterPassedParameters,
			$this->effects,
		);
	}

	public function changePropertySetHookPhpDocType(string $parameterName, Type $phpDocType): self
	{
		$phpDocParameterTypes = $this->phpDocParameterTypes;
		$phpDocParameterTypes[$parameterName] = $phpDocType;

		return new self(
			$this->initializerExprTypeResolver,
			$this->declaringClass,
			$this->declaringTrait,
			$this->reflection,
			$this->reflectionProvider,
			$this->attributeReflectionFactory,
			$this->allowedConstantsMapProvider,
			$this->templateTypeMap,
			$phpDocParameterTypes,
			$this->phpDocReturnType,
			$this->phpDocThrowType,
			$this->resolvedPhpDocBlock,
			$this->deprecatedDescription,
			$this->isDeprecated,
			$this->isInternal,
			$this->isFinal,
			$this->isPure,
			$this->asserts,
			$this->acceptsNamedArguments,
			$this->selfOutType,
			$this->phpDocComment,
			$this->phpDocParameterOutTypes,
			$this->immediatelyInvokedCallableParameters,
			$this->phpDocClosureThisTypeParameters,
			$this->attributes,
			$this->pureUnlessCallableIsImpureParameters,
			$this->pureUnlessParameterPassedParameters,
			$this->effects,
		);
	}

	/** A get hook without @phpstan-assert tags inherits them from the get hook of the property it overrides, like a method does. */
	public function inheritPropertyGetHookAsserts(ClassReflection $declaringClass, string $propertyName): self
	{
		if ($this->asserts->getAll() !== []) {
			return $this;
		}

		$ancestors = $declaringClass->getImmediateInterfaces();
		$parent = $declaringClass->getParentClass();
		if ($parent !== null) {
			array_unshift($ancestors, $parent);
		}

		foreach ($ancestors as $ancestor) {
			if (!$ancestor->hasNativeProperty($propertyName)) {
				continue;
			}
			$property = $ancestor->getNativeProperty($propertyName);
			if ($property->isPrivate() || !$property->hasHook('get')) {
				continue;
			}
			$assertTags = $property->getHook('get')->getAsserts()->getAll();
			if ($assertTags === []) {
				continue;
			}

			$asserts = Assertions::createFromAssertTags(array_map(static fn (AssertTag $tag): AssertTag => $tag->withType(TemplateTypeHelper::resolveTemplateTypes(
				$tag->getType(),
				$ancestor->getActiveTemplateTypeMap(),
				$ancestor->getCallSiteVarianceMap(),
				TemplateTypeVariance::createCovariant(),
			))->toImplicit(), $assertTags));

			return new self(
				$this->initializerExprTypeResolver,
				$this->declaringClass,
				$this->declaringTrait,
				$this->reflection,
				$this->reflectionProvider,
				$this->attributeReflectionFactory,
				$this->allowedConstantsMapProvider,
				$this->templateTypeMap,
				$this->phpDocParameterTypes,
				$this->phpDocReturnType,
				$this->phpDocThrowType,
				$this->resolvedPhpDocBlock,
				$this->deprecatedDescription,
				$this->isDeprecated,
				$this->isInternal,
				$this->isFinal,
				$this->isPure,
				$asserts,
				$this->acceptsNamedArguments,
				$this->selfOutType,
				$this->phpDocComment,
				$this->phpDocParameterOutTypes,
				$this->immediatelyInvokedCallableParameters,
				$this->phpDocClosureThisTypeParameters,
				$this->attributes,
				$this->pureUnlessCallableIsImpureParameters,
				$this->pureUnlessParameterPassedParameters,
				$this->effects,
			);
		}

		return $this;
	}

	public function getAttributes(): array
	{
		return $this->attributes;
	}

	public function mustUseReturnValue(): TrinaryLogic
	{
		foreach ($this->attributes as $attrib) {
			if (strtolower($attrib->getName()) === 'nodiscard') {
				return TrinaryLogic::createYes();
			}
		}
		return TrinaryLogic::createNo();
	}

	public function getResolvedPhpDoc(): ?ResolvedPhpDocBlock
	{
		return $this->resolvedPhpDocBlock;
	}

}
