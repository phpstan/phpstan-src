<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc;

use Closure;
use Generator;
use Iterator;
use IteratorAggregate;
use Nette\Utils\Strings;
use PhpParser\Node\Name;
use PHPStan\Analyser\ConstantResolver;
use PHPStan\Analyser\NameScope;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\ReportUnsafeArrayStringKeyCastingToggle;
use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprArrayNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NameNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ThisTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryDecimalIntegerStringType;
use PHPStan\Type\Accessory\AccessoryLiteralStringType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CallableAssertionsHelper;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClassConstantAccessType;
use PHPStan\Type\ClassStringType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\ConditionalType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\FloatRangeType;
use PHPStan\Type\FloatType;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\GenericStaticType;
use PHPStan\Type\Generic\TemplateSelfReferenceTarget;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Helper\GetTemplateTypeType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\IterableType;
use PHPStan\Type\KeyOfType;
use PHPStan\Type\LateResolvableArrayShapeType;
use PHPStan\Type\LateResolvableObjectShapeType;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NewObjectType;
use PHPStan\Type\NonAcceptingNeverType;
use PHPStan\Type\NonexistentParentClassType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\OffsetAccessType;
use PHPStan\Type\RecursiveType;
use PHPStan\Type\RecursiveTypeReference;
use PHPStan\Type\ResourceType;
use PHPStan\Type\StaticType;
use PHPStan\Type\StaticTypeFactory;
use PHPStan\Type\StringAlwaysAcceptingObjectWithToStringType;
use PHPStan\Type\StringNeverAcceptingObjectWithToStringType;
use PHPStan\Type\StringType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeAliasResolver;
use PHPStan\Type\TypeAliasResolverProvider;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use PHPStan\Type\ValueOfType;
use PHPStan\Type\VoidType;
use Traversable;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function explode;
use function get_class;
use function in_array;
use function is_nan;
use function max;
use function min;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function substr;
use const INF;
use const PHP_FLOAT_MAX;

/**
 * @phpstan-import-type Level from ReportUnsafeArrayStringKeyCastingToggle as ReportUnsafeArrayStringKeyCastingLevel
 */
#[AutowiredService]
final class TypeNodeResolver
{

	/** @var array<string, true> */
	private array $genericTypeResolvingStack = [];

	/**
	 * The classes whose values `Foo|Bar[]` does not ask about: those asked already and those
	 * whose @extends or @implements tags are resolved. How they iterate can depend on the
	 * PHPDoc being resolved, like the @implements tags of Foo, so asking them would not end.
	 *
	 * @var array<string, true>
	 */
	private array $iterableValueTypeResolvingStack = [];

	/**
	 * How many `__recursive<…>` the node being resolved is in. The references in an
	 * alias or another declaration resolved meanwhile do not see them.
	 */
	private int $recursiveTypeDepth = 0;

	/**
	 * @param ReportUnsafeArrayStringKeyCastingLevel $reportUnsafeArrayStringKeyCasting
	 */
	public function __construct(
		private TypeNodeResolverExtensionRegistryProvider $extensionRegistryProvider,
		private ReflectionProvider\ReflectionProviderProvider $reflectionProviderProvider,
		private TypeAliasResolverProvider $typeAliasResolverProvider,
		private ConstantResolver $constantResolver,
		private InitializerExprTypeResolver $initializerExprTypeResolver,
		#[AutowiredParameter]
		private ?string $reportUnsafeArrayStringKeyCasting,
		private ValueDependencyCollector $valueDependencyCollector,
	)
	{
	}

	/** @api */
	public function resolve(TypeNode $typeNode, NameScope $nameScope): Type
	{
		// The resolved type is remembered with the reflection of what the PHPDoc describes, so a name
		// in it that is not a class yet is what it declares depends on.
		$this->valueDependencyCollector->enterDeclaration($nameScope->getFileName(), $nameScope->getClassName(), $nameScope->getFunctionName());
		$recursiveTypeDepth = $this->recursiveTypeDepth;
		$this->recursiveTypeDepth = 0;
		try {
			return $this->resolveType($typeNode, $nameScope);
		} finally {
			$this->recursiveTypeDepth = $recursiveTypeDepth;
			$this->valueDependencyCollector->leaveDeclaration();
		}
	}

	/**
	 * Resolves the type of an @extends or @implements tag. How the class of the name scope
	 * iterates is not known until its ancestors are, so the type does not ask it.
	 */
	public function resolveAncestorTagType(TypeNode $typeNode, NameScope $nameScope): Type
	{
		$className = $nameScope->getClassName();
		if ($className === null || isset($this->iterableValueTypeResolvingStack[$className])) {
			return $this->resolve($typeNode, $nameScope);
		}

		$this->iterableValueTypeResolvingStack[$className] = true;
		try {
			return $this->resolve($typeNode, $nameScope);
		} finally {
			unset($this->iterableValueTypeResolvingStack[$className]);
		}
	}

	/** The nested nodes of a type are resolved in the declaration resolve() entered, with a name scope of the same declaration. */
	private function resolveType(TypeNode $typeNode, NameScope $nameScope): Type
	{
		foreach ($this->extensionRegistryProvider->getRegistry()->getExtensions() as $extension) {
			$type = $extension->resolve($typeNode, $nameScope);
			if ($type !== null) {
				return $type;
			}
		}

		if ($typeNode instanceof NameNode) {
			return $this->resolveNameNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof IdentifierTypeNode) {
			return $this->resolveIdentifierTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof ThisTypeNode) {
			return $this->resolveThisTypeNode($nameScope);

		} elseif ($typeNode instanceof NullableTypeNode) {
			return $this->resolveNullableTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof UnionTypeNode) {
			return $this->resolveUnionTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof IntersectionTypeNode) {
			return $this->resolveIntersectionTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof ConditionalTypeNode) {
			return $this->resolveConditionalTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof ConditionalTypeForParameterNode) {
			return $this->resolveConditionalTypeForParameterNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof ArrayTypeNode) {
			return $this->resolveArrayTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof GenericTypeNode) {
			return $this->resolveGenericTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof CallableTypeNode) {
			return $this->resolveCallableTypeNode($typeNode, $nameScope);

		} elseif ($typeNode instanceof ArrayShapeNode) {
			return $this->resolveArrayShapeNode($typeNode, $nameScope);
		} elseif ($typeNode instanceof ObjectShapeNode) {
			return $this->resolveObjectShapeNode($typeNode, $nameScope);
		} elseif ($typeNode instanceof ConstTypeNode) {
			return $this->resolveConstTypeNode($typeNode, $nameScope);
		} elseif ($typeNode instanceof OffsetAccessTypeNode) {
			return $this->resolveOffsetAccessNode($typeNode, $nameScope);
		} elseif ($typeNode instanceof InvalidTypeNode) {
			return new MixedType(true);
		} elseif ($typeNode instanceof TemplateDeclarationTypeNode) {
			// only the key of an array declares a template, see resolveDependentArrayTypeNode()
			return new ErrorType();
		}

		return new ErrorType();
	}

	/**
	 * A name node is always a class, even when it is named like a keyword or a template type.
	 */
	private function resolveNameNode(NameNode $typeNode, NameScope $nameScope): Type
	{
		return new ObjectType($nameScope->resolveStringName($typeNode->toCodeString()));
	}

	/**
	 * `__recursive<array<string, string|__recursion>>` is a type that contains itself
	 * wherever `__recursion` is, for the stubs of functions that walk nested arrays.
	 * A `__recursion` refers to the innermost `__recursive<…>` around it.
	 */
	private function resolveRecursiveTypeNode(GenericTypeNode $typeNode, NameScope $nameScope): Type
	{
		if (count($typeNode->genericTypes) !== 1) {
			return new ErrorType();
		}

		$this->recursiveTypeDepth++;
		$id = '#' . $this->recursiveTypeDepth;
		try {
			$body = $this->resolveType($typeNode->genericTypes[0], $nameScope);
		} finally {
			$this->recursiveTypeDepth--;
		}

		if (!RecursiveType::hasFreeReferences($body, $id)) {
			return $body;
		}

		if (!RecursiveType::isGuarded($body, $id)) {
			return new ErrorType();
		}

		return new RecursiveType($body, $id, null);
	}

	/** `__recursion<2>` refers to the `__recursive<…>` around the innermost one, and so on. */
	private function resolveOuterRecursionTypeNode(GenericTypeNode $typeNode): Type
	{
		if (count($typeNode->genericTypes) !== 1) {
			return new ErrorType();
		}

		$levelNode = $typeNode->genericTypes[0];
		if (
			!$levelNode instanceof ConstTypeNode
			|| !$levelNode->constExpr instanceof ConstExprIntegerNode
		) {
			return new ErrorType();
		}

		$level = (int) $levelNode->constExpr->value;
		if ($level < 1 || $level > $this->recursiveTypeDepth) {
			return new ErrorType();
		}

		return new RecursiveTypeReference('#' . ($this->recursiveTypeDepth - $level + 1), null);
	}

	private function resolveIdentifierTypeNode(IdentifierTypeNode $typeNode, NameScope $nameScope): Type
	{
		switch (strtolower($typeNode->name)) {
			case '__recursion':
				if ($this->recursiveTypeDepth === 0) {
					return new ErrorType();
				}

				return new RecursiveTypeReference('#' . $this->recursiveTypeDepth, null);

			case 'int':
				return new IntegerType();

			case 'integer':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new IntegerType();

			case 'positive-int':
				return IntegerRangeType::fromInterval(1, null);

			case 'negative-int':
				return IntegerRangeType::fromInterval(null, -1);

			case 'non-positive-int':
				return IntegerRangeType::fromInterval(null, 0);

			case 'non-negative-int':
				return IntegerRangeType::fromInterval(0, null);

			case 'positive-float':
				return FloatRangeType::fromInterval(5.0E-324, INF);

			case 'negative-float':
				return FloatRangeType::fromInterval(-INF, -5.0E-324);

			case 'non-positive-float':
				return FloatRangeType::fromInterval(-INF, 0.0);

			case 'non-negative-float':
				return FloatRangeType::fromInterval(0.0, INF);

			case 'finite-float':
				return FloatRangeType::fromInterval(-PHP_FLOAT_MAX, PHP_FLOAT_MAX);

			case 'non-zero-int':
				return new UnionType([
					IntegerRangeType::fromInterval(null, -1),
					IntegerRangeType::fromInterval(1, null),
				]);

			case 'string':
				return new StringType();

			case 'decimal-int-string':
				return new IntersectionType([new StringType(), new AccessoryDecimalIntegerStringType()]);

			case 'non-decimal-int-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryDecimalIntegerStringType(inverse: true),
				]);

			case 'lowercase-string':
				return new IntersectionType([new StringType(), new AccessoryLowercaseStringType()]);

			case 'uppercase-string':
				return new IntersectionType([new StringType(), new AccessoryUppercaseStringType()]);

			case 'literal-string':
				return new IntersectionType([new StringType(), new AccessoryLiteralStringType()]);

			case 'class-string':
			case 'interface-string':
			case 'trait-string':
				return new ClassStringType();

			case 'enum-string':
				return new GenericClassStringType(new ObjectType('UnitEnum'));

			case 'callable-string':
				return new IntersectionType([new StringType(), new CallableType()]);

			case 'array-key':
				return new BenevolentUnionType([new IntegerType(), new StringType()]);

			case 'scalar':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new UnionType([new IntegerType(), new FloatType(), new StringType(), new BooleanType()]);

			case 'empty-scalar':
				return TypeCombinator::intersect(
					new UnionType([new IntegerType(), new FloatType(), new StringType(), new BooleanType()]),
					StaticTypeFactory::falsey(),
				);

			case 'non-empty-scalar':
				return TypeCombinator::remove(
					new UnionType([new IntegerType(), new FloatType(), new StringType(), new BooleanType()]),
					StaticTypeFactory::falsey(),
				);

			case 'number':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new UnionType([new IntegerType(), new FloatType()]);

			case 'numeric':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new UnionType([
					new IntegerType(),
					new FloatType(),
					new IntersectionType([
						new StringType(),
						new AccessoryNumericStringType(),
					]),
				]);

			case 'numeric-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryNumericStringType(),
				]);

			case 'non-empty-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryNonEmptyStringType(),
				]);

			case 'non-empty-lowercase-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryNonEmptyStringType(),
					new AccessoryLowercaseStringType(),
				]);

			case 'non-empty-uppercase-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryNonEmptyStringType(),
					new AccessoryUppercaseStringType(),
				]);

			case 'truthy-string':
			case 'non-falsy-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryNonFalsyStringType(),
				]);

			case 'non-empty-literal-string':
				return new IntersectionType([
					new StringType(),
					new AccessoryNonEmptyStringType(),
					new AccessoryLiteralStringType(),
				]);

			case 'bool':
				return new BooleanType();

			case 'boolean':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new BooleanType();

			case 'true':
				return new ConstantBooleanType(true);

			case 'false':
				return new ConstantBooleanType(false);

			case 'null':
				return new NullType();

			case 'float':
				return new FloatType();

			case 'double':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new FloatType();

			case 'array':
			case 'associative-array':
				return new ArrayType(new MixedType(), new MixedType());

			case 'non-empty-array':
				return new IntersectionType([
					new ArrayType(new MixedType(), new MixedType()),
					new NonEmptyArrayType(),
				]);

			case 'iterable':
				return new IterableType(new MixedType(), new MixedType());

			case 'callable':
				return new CallableType();

			case 'pure-callable':
				return new CallableType(isPure: TrinaryLogic::createYes());

			case 'pure-closure':
				return ClosureType::createPure();

			case 'static-closure':
				return new ClosureType(isStatic: TrinaryLogic::createYes());

			case 'static-pure-closure':
				return new ClosureType(impurePoints: [], isStatic: TrinaryLogic::createYes());

			case 'resource':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new ResourceType();

			case 'open-resource':
			case 'closed-resource':
				return new ResourceType();

			case 'mixed':
				return new MixedType(true);

			case 'non-empty-mixed':
				return new MixedType(true, StaticTypeFactory::falsey());

			case 'void':
				return new VoidType();

			case 'object':
				return new ObjectWithoutClassType();

			case 'callable-object':
				return new IntersectionType([new ObjectWithoutClassType(), new CallableType()]);

			case 'callable-array':
				return new IntersectionType([new ArrayType(new MixedType(), new MixedType()), new CallableType()]);

			case 'never':
			case 'noreturn':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);

				if ($type !== null) {
					return $type;
				}

				return new NonAcceptingNeverType();

			case 'never-return':
			case 'never-returns':
			case 'no-return':
				return new NonAcceptingNeverType();

			case 'list':
				return new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()), new AccessoryArrayListType()]);
			case 'non-empty-list':
				return new IntersectionType([
					new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), new MixedType()),
					new NonEmptyArrayType(),
					new AccessoryArrayListType(),
				]);

			case 'empty':
				$type = $this->tryResolvePseudoTypeClassType($typeNode, $nameScope);
				if ($type !== null) {
					return $type;
				}

				return StaticTypeFactory::falsey();
			case '__stringandstringable':
				return new StringAlwaysAcceptingObjectWithToStringType();
			case '__stringnotstringable':
				return new StringNeverAcceptingObjectWithToStringType();
		}

		if ($nameScope->getClassName() !== null) {
			switch (strtolower($typeNode->name)) {
				case 'self':
					return new ObjectType($nameScope->getClassName());

				case 'static':
					if ($this->getReflectionProvider()->hasClass($nameScope->getClassName())) {
						$classReflection = $this->getReflectionProvider()->getClass($nameScope->getClassName());

						return new StaticType($classReflection);
					}

					return new ErrorType();
				case 'parent':
					if ($this->getReflectionProvider()->hasClass($nameScope->getClassName())) {
						$classReflection = $this->getReflectionProvider()->getClass($nameScope->getClassName());
						$parentClass = $classReflection->getNativeReflection()->getParentClass();
						if ($parentClass !== false) {
							return new ObjectType($parentClass->getName());
						}
					}

					return new NonexistentParentClassType();
			}
		}

		if (!$nameScope->shouldBypassTypeAliases()) {
			$typeAlias = $this->getTypeAliasResolver()->resolveTypeAlias($typeNode->name, $nameScope);
			if ($typeAlias !== null) {
				return $typeAlias;
			}
		}

		$templateType = $nameScope->resolveTemplateTypeName($typeNode->name);
		if ($templateType !== null) {
			return $templateType;
		}

		$stringName = $nameScope->resolveStringName($typeNode->name);
		if (str_contains($stringName, '-') && !str_starts_with($stringName, 'OCI-')) {
			return new ErrorType();
		}

		if ($this->mightBeConstant($typeNode->name) && !$this->getReflectionProvider()->hasClass($stringName)) {
			$constType = $this->tryResolveConstant($typeNode->name, $nameScope);
			if ($constType !== null) {
				return $constType;
			}
		}

		return new ObjectType($stringName);
	}

	private function mightBeConstant(string $name): bool
	{
		return preg_match('((?:^|\\\\)[A-Z_][A-Z0-9_]*$)', $name) > 0;
	}

	private function tryResolveConstant(string $name, NameScope $nameScope): ?Type
	{
		foreach ($nameScope->resolveConstantNames($name) as $constName) {
			$nameNode = new Name\FullyQualified(explode('\\', $constName));
			$constType = $this->constantResolver->resolveConstant($nameNode, null);
			if ($constType !== null) {
				return $constType;
			}
		}

		return null;
	}

	private function tryResolvePseudoTypeClassType(IdentifierTypeNode $typeNode, NameScope $nameScope): ?Type
	{
		if ($nameScope->hasUseAlias($typeNode->name)) {
			return new ObjectType($nameScope->resolveStringName($typeNode->name));
		}

		if ($nameScope->getNamespace() === null) {
			return null;
		}

		$className = $nameScope->resolveStringName($typeNode->name);

		if ($this->getReflectionProvider()->hasClass($className)) {
			return new ObjectType($className);
		}

		return null;
	}

	private function resolveThisTypeNode(NameScope $nameScope): Type
	{
		$className = $nameScope->getClassName();
		if ($className !== null) {
			if ($this->getReflectionProvider()->hasClass($className)) {
				return new ThisType($this->getReflectionProvider()->getClass($className));
			}
		}

		return new ErrorType();
	}

	private function resolveNullableTypeNode(NullableTypeNode $typeNode, NameScope $nameScope): Type
	{
		return TypeCombinator::union($this->resolveType($typeNode->type, $nameScope), new NullType());
	}

	private function resolveUnionTypeNode(UnionTypeNode $typeNode, NameScope $nameScope): Type
	{
		$iterableTypeNodes = [];
		$otherTypeNodes = [];

		foreach ($typeNode->types as $innerTypeNode) {
			if ($innerTypeNode instanceof ArrayTypeNode) {
				$iterableTypeNodes[] = $innerTypeNode->type;
			} else {
				$otherTypeNodes[] = $innerTypeNode;
			}
		}

		$otherTypeTypes = $this->resolveMultiple($otherTypeNodes, $nameScope);
		if (count($iterableTypeNodes) > 0) {
			$arrayTypeTypes = $this->resolveMultiple($iterableTypeNodes, $nameScope);
			$arrayTypeType = TypeCombinator::union(...$arrayTypeTypes);
			$addArray = true;

			foreach ($otherTypeTypes as &$type) {
				if (!$type->isIterable()->yes()) {
					continue;
				}

				// a class whose values are not known yet, like A in `A|int[]` in the @implements tag of A,
				// is not a collection of Bar
				$classNames = $type->getObjectClassNames();
				foreach ($classNames as $className) {
					if (isset($this->iterableValueTypeResolvingStack[$className])) {
						continue 2;
					}
				}

				foreach ($classNames as $className) {
					$this->iterableValueTypeResolvingStack[$className] = true;
				}

				try {
					$valueType = $type->getIterableValueType();
				} finally {
					foreach ($classNames as $className) {
						unset($this->iterableValueTypeResolvingStack[$className]);
					}
				}

				if (!$valueType->isSuperTypeOf($arrayTypeType)->yes()) {
					continue;
				}

				if ($type instanceof ObjectType && !$type instanceof GenericObjectType) {
					$type = new IntersectionType([$type, new IterableType(new MixedType(), $arrayTypeType)]);
				} elseif ($type instanceof ArrayType) {
					$type = new ArrayType(new MixedType(), $arrayTypeType);
				} elseif ($type instanceof ConstantArrayType) {
					$type = new ArrayType(new MixedType(), $arrayTypeType);
				} elseif ($type instanceof IterableType) {
					$type = new IterableType(new MixedType(), $arrayTypeType);
				} else {
					continue;
				}

				$addArray = false;
			}

			if ($addArray) {
				$otherTypeTypes[] = new ArrayType(new MixedType(), $arrayTypeType);
			}
		}

		return TypeCombinator::union(...$otherTypeTypes);
	}

	private function resolveIntersectionTypeNode(IntersectionTypeNode $typeNode, NameScope $nameScope): Type
	{
		$types = $this->resolveMultiple($typeNode->types, $nameScope);
		$result = $types[0];
		for ($i = 1, $count = count($types); $i < $count; $i++) {
			$result = TypeCombinator::intersect($result, $types[$i]);
		}
		return $result;
	}

	private function resolveConditionalTypeNode(ConditionalTypeNode $typeNode, NameScope $nameScope): Type
	{
		return new ConditionalType(
			$this->resolveType($typeNode->subjectType, $nameScope),
			$this->resolveType($typeNode->targetType, $nameScope),
			$this->resolveType($typeNode->if, $nameScope),
			$this->resolveType($typeNode->else, $nameScope),
			$typeNode->negated,
		);
	}

	private function resolveConditionalTypeForParameterNode(ConditionalTypeForParameterNode $typeNode, NameScope $nameScope): Type
	{
		return new ConditionalTypeForParameter(
			$typeNode->parameterName,
			$this->resolveType($typeNode->targetType, $nameScope),
			$this->resolveType($typeNode->if, $nameScope),
			$this->resolveType($typeNode->else, $nameScope),
			$typeNode->negated,
		);
	}

	private function resolveArrayTypeNode(ArrayTypeNode $typeNode, NameScope $nameScope): Type
	{
		$itemType = $this->resolveType($typeNode->type, $nameScope);
		return new ArrayType((new BenevolentUnionType([new IntegerType(), new StringType()]))->toArrayKey(), $itemType);
	}

	private function resolveGenericTypeNode(GenericTypeNode $typeNode, NameScope $nameScope): Type
	{
		$mainTypeName = $typeNode->type instanceof NameNode ? null : strtolower($typeNode->type->name);
		if (
			$mainTypeName === 'class-string-map'
			|| (isset($typeNode->genericTypes[0]) && $typeNode->genericTypes[0] instanceof TemplateDeclarationTypeNode)
		) {
			return $this->resolveDependentArrayTypeNode($typeNode, $mainTypeName, $nameScope);
		}

		if ($mainTypeName === '__recursive') {
			return $this->resolveRecursiveTypeNode($typeNode, $nameScope);
		}

		if ($mainTypeName === '__recursion') {
			return $this->resolveOuterRecursionTypeNode($typeNode);
		}

		$genericTypes = $this->resolveMultiple($typeNode->genericTypes, $nameScope);

		if (
			!$typeNode->type instanceof NameNode
			&& !$nameScope->shouldBypassTypeAliases()
			&& (
				$nameScope->hasTypeAlias($typeNode->type->name)
				|| $this->getTypeAliasResolver()->hasTypeAlias($typeNode->type->name, null)
			)
		) {
			$aliasType = $this->getTypeAliasResolver()->resolveTypeAliasWithArguments($typeNode->type->name, $genericTypes, $nameScope);
			if ($aliasType !== null) {
				return $aliasType;
			}
		}
		$variances = array_map(
			static function (string $variance): TemplateTypeVariance {
				switch ($variance) {
					case GenericTypeNode::VARIANCE_INVARIANT:
						return TemplateTypeVariance::createInvariant();
					case GenericTypeNode::VARIANCE_COVARIANT:
						return TemplateTypeVariance::createCovariant();
					case GenericTypeNode::VARIANCE_CONTRAVARIANT:
						return TemplateTypeVariance::createContravariant();
					case GenericTypeNode::VARIANCE_BIVARIANT:
						return TemplateTypeVariance::createBivariant();
				}
			},
			$typeNode->variances,
		);

		if (in_array($mainTypeName, ['array', 'non-empty-array'], true)) {
			if (count($genericTypes) === 1) { // array<ValueType>
				$arrayType = new ArrayType((new BenevolentUnionType([new IntegerType(), new StringType()]))->toArrayKey(), $genericTypes[0]);
			} elseif (count($genericTypes) === 2) { // array<KeyType, ValueType>
				$keyType = $this->transformUnsafeArrayKey($genericTypes[0]);
				$finiteTypes = $keyType->getFiniteTypes();
				if (
					count($finiteTypes) === 1
					&& ($finiteTypes[0] instanceof ConstantStringType || $finiteTypes[0] instanceof ConstantIntegerType)
				) {
					$arrayBuilder = ConstantArrayTypeBuilder::createEmpty();
					$arrayBuilder->setOffsetValueType($finiteTypes[0], $genericTypes[1], true);
					$arrayType = $arrayBuilder->getArray();
				} else {
					$arrayType = new ArrayType($keyType, $genericTypes[1]);
				}
			} else {
				return new ErrorType();
			}

			if ($mainTypeName === 'non-empty-array') {
				return TypeCombinator::intersect($arrayType, new NonEmptyArrayType());
			}

			return $arrayType;
		} elseif (in_array($mainTypeName, ['list', 'non-empty-list'], true)) {
			if (count($genericTypes) === 1) { // list<ValueType>
				$listType = new IntersectionType([new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $genericTypes[0]), new AccessoryArrayListType()]);
				if ($mainTypeName === 'non-empty-list') {
					return TypeCombinator::intersect($listType, new NonEmptyArrayType());
				}

				return $listType;
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'iterable') {
			if (count($genericTypes) === 1) { // iterable<ValueType>
				return new IterableType(new MixedType(true), $genericTypes[0]);

			}

			if (count($genericTypes) === 2) { // iterable<KeyType, ValueType>
				return new IterableType($genericTypes[0], $genericTypes[1]);
			}
		} elseif (in_array($mainTypeName, ['class-string', 'interface-string'], true)) {
			if (count($genericTypes) === 1) {
				$genericType = $genericTypes[0];
				if ($genericType->isObject()->yes() || $genericType instanceof MixedType) {
					return new GenericClassStringType($genericType);
				}
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'enum-string') {
			if (count($genericTypes) === 1) {
				$genericType = $genericTypes[0];
				return new GenericClassStringType(TypeCombinator::intersect($genericType, new ObjectType('UnitEnum')));
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'int') {
			if (count($genericTypes) === 2) { // int<min, max>, int<1, 3>

				if ($genericTypes[0] instanceof ConstantIntegerType) {
					$min = $genericTypes[0]->getValue();
				} elseif ($typeNode->genericTypes[0] instanceof IdentifierTypeNode && $typeNode->genericTypes[0]->name === 'min') {
					$min = null;
				} else {
					return new ErrorType();
				}

				if ($genericTypes[1] instanceof ConstantIntegerType) {
					$max = $genericTypes[1]->getValue();
				} elseif ($typeNode->genericTypes[1] instanceof IdentifierTypeNode && $typeNode->genericTypes[1]->name === 'max') {
					$max = null;
				} else {
					return new ErrorType();
				}

				return IntegerRangeType::fromInterval($min, $max);
			}
		} elseif ($mainTypeName === 'float') {
			if (count($genericTypes) === 2) { // float<min, max>, float<0, 1.5>
				$min = $this->resolveFloatRangeBound($genericTypes[0], $typeNode->genericTypes[0]);
				$max = $this->resolveFloatRangeBound($genericTypes[1], $typeNode->genericTypes[1]);
				if ($min === null || $max === null) {
					return new ErrorType();
				}

				return FloatRangeType::fromInterval($min, $max);
			}
		} elseif ($mainTypeName === 'key-of') {
			if (count($genericTypes) === 1) { // key-of<ValueType>
				$type = new KeyOfType($genericTypes[0]);
				return $type->isResolvable() ? $type->resolve() : $type;
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'value-of') {
			if (count($genericTypes) === 1) { // value-of<ValueType>
				$type = new ValueOfType($genericTypes[0]);

				return $type->isResolvable() ? $type->resolve() : $type;
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'int-mask-of') {
			if (count($genericTypes) === 1) { // int-mask-of<Class::CONST*>
				$maskType = $this->expandIntMaskToType($genericTypes[0]);
				if ($maskType !== null) {
					return $maskType;
				}
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'int-mask') {
			if (count($genericTypes) > 0) { // int-mask<1, 2, 4>
				$maskType = $this->expandIntMaskToType(TypeCombinator::union(...$genericTypes));
				if ($maskType !== null) {
					return $maskType;
				}
			}

			return new ErrorType();
		} elseif ($mainTypeName === '__benevolent') {
			if (count($genericTypes) === 1) {
				return TypeUtils::toBenevolentUnion($genericTypes[0]);
			}
			return new ErrorType();
		} elseif ($mainTypeName === 'template-type') {
			if (count($genericTypes) === 3) {
				$result = [];
				/** @var class-string $ancestorClassName */
				foreach ($genericTypes[1]->getObjectClassNames() as $ancestorClassName) {
					foreach ($genericTypes[2]->getConstantStrings() as $templateTypeName) {
						$result[] = new GetTemplateTypeType($genericTypes[0], $ancestorClassName, $templateTypeName->getValue());
					}
				}

				return TypeCombinator::union(...$result);
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'new') {
			if (count($genericTypes) === 1) {
				$type = new NewObjectType($genericTypes[0]);
				return $type->isResolvable() ? $type->resolve() : $type;
			}

			return new ErrorType();
		} elseif ($mainTypeName === 'static') {
			if ($nameScope->getClassName() !== null && $this->getReflectionProvider()->hasClass($nameScope->getClassName())) {
				$classReflection = $this->getReflectionProvider()->getClass($nameScope->getClassName());

				return new GenericStaticType($classReflection, $genericTypes, null, $variances);
			}

			return new ErrorType();
		}

		$mainType = $typeNode->type instanceof NameNode
			? $this->resolveNameNode($typeNode->type, $nameScope)
			: $this->resolveIdentifierTypeNode($typeNode->type, $nameScope);
		$mainTypeObjectClassNames = $mainType->getObjectClassNames();
		if (count($mainTypeObjectClassNames) > 1) {
			if ($mainType instanceof TemplateType) {
				return new ErrorType();
			}
			throw new ShouldNotHappenException();
		}
		$mainTypeClassName = $mainTypeObjectClassNames[0] ?? null;

		if ($mainTypeClassName !== null) {
			if (!$this->getReflectionProvider()->hasClass($mainTypeClassName)) {
				return new GenericObjectType($mainTypeClassName, $genericTypes, variances: $variances);
			}

			$classReflection = $this->getReflectionProvider()->getClass($mainTypeClassName);
			if ($classReflection->isGeneric()) {
				$templateTypes = array_values($classReflection->getTemplateTypeMap()->getTypes());
				$genericTypes = $this->fillTemplateDefaults($mainTypeClassName, $templateTypes, $genericTypes);

				if (in_array($mainTypeClassName, [
					Traversable::class,
					IteratorAggregate::class,
					Iterator::class,
				], true)) {
					if (count($genericTypes) === 1) {
						return new GenericObjectType($mainTypeClassName, [
							new MixedType(true),
							$genericTypes[0],
						], variances: [
							TemplateTypeVariance::createInvariant(),
							$variances[0],
						]);
					}

					if (count($genericTypes) === 2) {
						return new GenericObjectType($mainTypeClassName, [
							$genericTypes[0],
							$genericTypes[1],
						], variances: [
							$variances[0],
							$variances[1],
						]);
					}
				}
				if ($mainTypeClassName === Generator::class) {
					if (count($genericTypes) === 1) {
						$mixed = new MixedType(true);
						return new GenericObjectType($mainTypeClassName, [
							$mixed,
							$genericTypes[0],
							$mixed,
							$mixed,
						], variances: [
							TemplateTypeVariance::createInvariant(),
							$variances[0],
							TemplateTypeVariance::createInvariant(),
							TemplateTypeVariance::createInvariant(),
						]);
					}

					if (count($genericTypes) === 2) {
						$mixed = new MixedType(true);
						return new GenericObjectType($mainTypeClassName, [
							$genericTypes[0],
							$genericTypes[1],
							$mixed,
							$mixed,
						], variances: [
							$variances[0],
							$variances[1],
							TemplateTypeVariance::createInvariant(),
							TemplateTypeVariance::createInvariant(),
						]);
					}
				}

				if (!$mainType->isIterable()->yes()) {
					return new GenericObjectType($mainTypeClassName, $genericTypes, variances: $variances);
				}

				if (
					count($genericTypes) !== 1
					|| $classReflection->getTemplateTypeMap()->count() === 1
				) {
					return new GenericObjectType($mainTypeClassName, $genericTypes, variances: $variances);
				}
			}
		}

		if ($mainType->isIterable()->yes()) {
			if ($mainTypeClassName !== null) {
				if (isset($this->genericTypeResolvingStack[$mainTypeClassName])) {
					return new ErrorType();
				}

				$this->genericTypeResolvingStack[$mainTypeClassName] = true;
			}

			try {
				if (count($genericTypes) === 1) { // Foo<ValueType>
					return TypeCombinator::intersect(
						$mainType,
						new IterableType(new MixedType(true), $genericTypes[0]),
					);
				}

				if (count($genericTypes) === 2) { // Foo<KeyType, ValueType>
					return TypeCombinator::intersect(
						$mainType,
						new IterableType($genericTypes[0], $genericTypes[1]),
					);
				}
			} finally {
				if ($mainTypeClassName !== null) {
					unset($this->genericTypeResolvingStack[$mainTypeClassName]);
				}
			}
		}

		if ($mainTypeClassName !== null) {
			return new GenericObjectType($mainTypeClassName, $genericTypes, variances: $variances);
		}

		return new ErrorType();
	}

	private function transformUnsafeArrayKey(Type $keyType): Type
	{
		// key-of<T> and the like would resolve against the bound of T here,
		// so they stay as written until T is resolved, unless their bound allows values that are not array keys
		if ($this->isUnresolvedArrayKey($keyType)) {
			return $keyType;
		}

		if ($this->reportUnsafeArrayStringKeyCasting === ReportUnsafeArrayStringKeyCastingToggle::PREVENT) {
			if (!$keyType->isSuperTypeOf(new IntegerType())->yes()) {
				$keyType = TypeTraverser::map($keyType, static function (Type $type, callable $traverse) {
					if ($type instanceof UnionType || $type instanceof IntersectionType) {
						return $traverse($type);
					}

					if ($type instanceof StringType) {
						return TypeCombinator::intersect($type, new AccessoryDecimalIntegerStringType(inverse: true));
					}

					return $type;
				});
			}
		}

		return TypeCombinator::intersect($keyType->toArrayKey(), new UnionType([
			new IntegerType(),
			new StringType(),
		]))->toArrayKey();
	}

	private function isUnresolvedArrayKey(Type $type): bool
	{
		$contains = false;
		$validKeys = true;
		$arrayKeyType = new UnionType([new IntegerType(), new StringType()]);
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$contains, &$validKeys, $arrayKeyType): Type {
			if (!$validKeys) {
				return $type;
			}

			if ($type instanceof LateResolvableType && !$type->isResolvable()) {
				$contains = true;
				$validKeys = $arrayKeyType->isSuperTypeOf($type->resolve())->yes();
				return $type;
			}

			return $traverse($type);
		});

		return $contains && $validKeys;
	}

	/**
	 * An array whose key declares a template the value is written with, as array<K of key-of<Config>, Config[K]>:
	 * the value of each key is the value type with the template standing for that key.
	 *
	 * class-string-map<T of Foo, V> is the array<class-string<T>, V> whose template T is the object of the class each
	 * key names. Its template may be written without a bound, which is then object.
	 */
	private function resolveDependentArrayTypeNode(GenericTypeNode $typeNode, ?string $mainTypeName, NameScope $nameScope): Type
	{
		if (
			!in_array($mainTypeName, ['array', 'non-empty-array', 'class-string-map'], true)
			|| count($typeNode->genericTypes) !== 2
			|| $typeNode->variances !== [GenericTypeNode::VARIANCE_INVARIANT, GenericTypeNode::VARIANCE_INVARIANT]
		) {
			return new ErrorType();
		}

		[$keyNode, $valueNode] = $typeNode->genericTypes;
		if ($keyNode instanceof TemplateDeclarationTypeNode) {
			$name = $keyNode->name;
			$bound = $this->resolveType($keyNode->bound, $nameScope);
		} elseif ($mainTypeName === 'class-string-map' && $keyNode instanceof IdentifierTypeNode) {
			$name = $keyNode->name;
			$bound = new ObjectWithoutClassType();
		} else {
			return new ErrorType();
		}
		if ($name === '') {
			return new ErrorType();
		}

		if ($mainTypeName === 'class-string-map') {
			if (!$bound->isObject()->yes()) {
				return new ErrorType();
			}
		} elseif (!$this->isArrayKeyTemplateBound($bound)) {
			return new ErrorType();
		}

		[$template, $valueType] = $this->resolveWithArrayKeyTemplate($name, $bound, (string) $typeNode, $valueNode, $nameScope);
		$keyType = $mainTypeName === 'class-string-map' ? new GenericClassStringType($template) : $template;

		$arrayType = new ArrayType($keyType, $valueType);
		if ($mainTypeName === 'non-empty-array') {
			return TypeCombinator::intersect($arrayType, new NonEmptyArrayType());
		}

		return $arrayType;
	}

	private function isArrayKeyTemplateBound(Type $bound): bool
	{
		return (new UnionType([new IntegerType(), new StringType()]))->isSuperTypeOf($bound)->yes();
	}

	/**
	 * The template an array key declares, and the value type written with it.
	 *
	 * @param non-empty-string $name
	 * @return array{TemplateType, Type}
	 */
	private function resolveWithArrayKeyTemplate(string $name, Type $bound, string $declaration, TypeNode $valueNode, NameScope $nameScope): array
	{
		$template = TemplateTypeFactory::create(
			TemplateTypeScope::createWithArrayKey($declaration),
			$name,
			$bound,
			TemplateTypeVariance::createInvariant(),
		);
		$valueNameScope = $nameScope->withTemplateTypeMap(
			new TemplateTypeMap([$name => $template]),
			$nameScope->getTemplateTags(),
		);

		return [$template, $this->resolveType($valueNode, $valueNameScope)];
	}

	/**
	 * Appends the defaults of the templates that $genericTypes leaves out, with the class's
	 * own templates in them replaced by the arguments given or defaulted for them, so
	 * `Foo<3>` with `@template U of int = T` is `Foo<3, 3>`.
	 *
	 * @param list<Type> $templateTypes
	 * @param list<Type> $genericTypes
	 * @return list<Type>
	 */
	private function fillTemplateDefaults(string $className, array $templateTypes, array $genericTypes): array
	{
		$arguments = [];
		foreach ($templateTypes as $i => $templateType) {
			if (!$templateType instanceof TemplateType || !array_key_exists($i, $genericTypes)) {
				continue;
			}

			$arguments[$templateType->getName()] = $genericTypes[$i];
		}

		/** @var array<string, Type> $omittedDefaults */
		$omittedDefaults = [];
		for ($i = count($genericTypes), $templateTypesCount = count($templateTypes); $i < $templateTypesCount; $i++) {
			$templateType = $templateTypes[$i];
			if (!$templateType instanceof TemplateType || $templateType->getDefault() === null) {
				continue;
			}

			$omittedDefaults[$templateType->getName()] = $templateType->getDefault();
		}

		// a default is substituted when a default mentions it, so they resolve in dependency
		// order: `T = U`, `U = V`, `V = string` is string for all three, whatever order they
		// are declared in; a circular default (reported by TemplateTypeCheck) keeps the template
		$resolving = [];
		$argument = static function (string $name) use (&$argument, &$arguments, &$resolving, $omittedDefaults, $className): ?Type {
			if (array_key_exists($name, $arguments)) {
				return $arguments[$name];
			}
			if (!array_key_exists($name, $omittedDefaults) || array_key_exists($name, $resolving)) {
				return null;
			}

			$resolving[$name] = true;
			$arguments[$name] = TypeTraverser::map($omittedDefaults[$name], static function (Type $type, callable $traverse) use (&$argument, $className): Type {
				if (!$type instanceof TemplateType) {
					return $traverse($type);
				}

				// never descend into a bound, it may be `T of Foo<T>`
				if ($type->getScope()->getClassName() !== $className || $type->getScope()->getFunctionName() !== null) {
					return $type;
				}

				return $argument($type->getName()) ?? $type;
			});
			unset($resolving[$name]);

			return $arguments[$name];
		};

		foreach (array_keys($omittedDefaults) as $name) {
			$genericTypes[] = $argument($name) ?? $omittedDefaults[$name];
		}

		return $genericTypes;
	}

	/**
	 * Resolves the @template tags of one declaration. Each bound and default is resolved
	 * once, against the tags it mentions, so `@template U of T` sees the resolved T
	 * whatever order the tags are written in and however long the chain is.
	 *
	 * @param array<non-empty-string, array{TemplateTagValueNode, TemplateTypeVariance}> $valueNodes
	 * @param array<string, TypeNode> $localTypeAliasNodes type aliases declared next to the tags, written into the bounds that need them
	 * @return array<non-empty-string, TemplateTag> in declaration order
	 */
	public function resolveTemplateTags(array $valueNodes, NameScope $nameScope, TemplateTypeScope $templateTypeScope, Type $boundWhenMissing, array $localTypeAliasNodes = []): array
	{
		if ($localTypeAliasNodes !== []) {
			foreach ($valueNodes as $name => [$valueNode, $variance]) {
				$valueNodes[$name] = [
					new TemplateTagValueNode(
						$valueNode->name,
						$valueNode->bound !== null ? TemplateBoundAliasInliner::inline($valueNode->bound, $localTypeAliasNodes, $valueNodes) : null,
						$valueNode->description,
						$valueNode->default !== null ? TemplateBoundAliasInliner::inline($valueNode->default, $localTypeAliasNodes, $valueNodes) : null,
						$valueNode->lowerBound,
					),
					$variance,
				];
			}
		}

		$this->valueDependencyCollector->enterDeclaration($nameScope->getFileName(), $nameScope->getClassName(), $nameScope->getFunctionName());
		try {
			return $this->resolveTemplateTagsInDeclaration($valueNodes, $nameScope, $templateTypeScope, $boundWhenMissing);
		} finally {
			$this->valueDependencyCollector->leaveDeclaration();
		}
	}

	/**
	 * @param array<non-empty-string, array{TemplateTagValueNode, TemplateTypeVariance}> $valueNodes
	 * @return array<non-empty-string, TemplateTag>
	 */
	private function resolveTemplateTagsInDeclaration(array $valueNodes, NameScope $nameScope, TemplateTypeScope $templateTypeScope, Type $boundWhenMissing): array
	{
		$resolvedTags = [];
		$resolvedTypes = [];
		$plainValueNodes = array_map(static fn (array $pair): TemplateTagValueNode => $pair[0], $valueNodes);
		$order = TemplateTagDependencyOrder::order($plainValueNodes);
		$circularBounds = TemplateTagDependencyOrder::findBareCycles($plainValueNodes, false);
		$circularDefaults = TemplateTagDependencyOrder::findBareCycles($plainValueNodes, true);
		foreach ($order as $group) {
			$selfReferenceTargets = [];
			foreach ($group as $groupName) {
				$selfReferenceTargets[$groupName] = new TemplateSelfReferenceTarget($templateTypeScope, $groupName, $valueNodes[$groupName][1]);
			}
			foreach ($group as $name) {
				[$valueNode, $variance] = $valueNodes[$name];
				// a tag of this group not resolved yet, the current one included, is referenced
				// through a generic type (`T of Comparable<T>`), so it is a reference that looks
				// the template up once it exists
				$groupTypes = $resolvedTypes;
				foreach ($group as $groupName) {
					if (array_key_exists($groupName, $groupTypes)) {
						continue;
					}
					$groupTypes[$groupName] = $selfReferenceTargets[$groupName]->getReference();
				}
				$tagNameScope = $nameScope->withTemplateTypeMap(new TemplateTypeMap($groupTypes), array_merge($nameScope->getTemplateTags(), $resolvedTags));
				// a tag of a later group must not resolve to an outer template of the same name
				foreach (array_keys($valueNodes) as $declaredName) {
					if (array_key_exists($declaredName, $groupTypes)) {
						continue;
					}
					$tagNameScope = $tagNameScope->unsetTemplateType($declaredName);
				}

				$circularBoundPath = $circularBounds[$name] ?? null;
				$circularDefaultPath = $circularDefaults[$name] ?? null;
				$tag = new TemplateTag(
					$valueNode->name,
					$valueNode->bound !== null && $circularBoundPath === null ? $this->resolveType($valueNode->bound, $tagNameScope) : $boundWhenMissing,
					$valueNode->default !== null && $circularDefaultPath === null ? $this->resolveType($valueNode->default, $tagNameScope) : null,
					$variance,
					$circularBoundPath,
					$circularDefaultPath,
				);
				$resolvedTags[$name] = $tag;
				$resolvedTypes[$name] = TemplateTypeFactory::fromTemplateTag($templateTypeScope, $tag);
				$selfReferenceTargets[$name]->setTemplate($resolvedTypes[$name]);
			}
		}

		$tags = [];
		foreach (array_keys($valueNodes) as $name) {
			$tags[$name] = $resolvedTags[$name];
		}

		return $tags;
	}

	private function resolveCallableTypeNode(CallableTypeNode $typeNode, NameScope $nameScope): Type
	{
		$templateTags = [];

		if (count($typeNode->templateTypes) > 0) {
			$templateTypeScope = TemplateTypeScope::createWithType((string) $typeNode);
			$valueNodes = [];
			foreach ($typeNode->templateTypes as $templateType) {
				$valueNodes[$templateType->name] = [$templateType, TemplateTypeVariance::createInvariant()];
			}
			$templateTags = $this->resolveTemplateTagsInDeclaration($valueNodes, $nameScope, $templateTypeScope, new MixedType());

			$templateTypeMap = new TemplateTypeMap(array_map(
				static fn (TemplateTag $tag): Type => TemplateTypeFactory::fromTemplateTag($templateTypeScope, $tag),
				$templateTags,
			));

			$nameScope = $nameScope->withTemplateTypeMap($templateTypeMap, $templateTags);
		} else {
			$templateTypeMap = TemplateTypeMap::createEmpty();
		}

		$mainType = $this->resolveType($typeNode->identifier, $nameScope);

		$isVariadic = false;
		$parameters = array_values(array_map(
			function (CallableTypeParameterNode $parameterNode) use ($nameScope, &$isVariadic): NativeParameterReflection {
				$isVariadic = $isVariadic || $parameterNode->isVariadic;
				$parameterName = $parameterNode->parameterName;
				if (str_starts_with($parameterName, '$')) {
					$parameterName = substr($parameterName, 1);
				}

				return new NativeParameterReflection(
					$parameterName,
					$parameterNode->isOptional || $parameterNode->isVariadic,
					$this->resolveType($parameterNode->type, $nameScope),
					$parameterNode->isReference ? PassedByReference::createCreatesNewVariable() : PassedByReference::createNo(),
					$parameterNode->isVariadic,
					defaultValue: null,
				);
			},
			$typeNode->parameters,
		));

		$assertions = $this->resolveCallableReturnTypeAssertions($typeNode, $nameScope, $parameters);
		if ($assertions !== null) {
			$returnType = new BooleanType();
		} else {
			$returnType = $this->resolveType($typeNode->returnType, $nameScope);
		}

		if ($mainType instanceof CallableType) {
			$pure = $mainType->isPure();
			if ($pure->yes() && $returnType->isVoid()->yes()) {
				return new ErrorType();
			}

			return new CallableType($parameters, $returnType, $isVariadic, $templateTypeMap, templateTags: $templateTags, isPure: $pure, assertions: $assertions);

		} elseif (
			$mainType instanceof ObjectType
			&& $mainType->getClassName() === Closure::class
		) {
			return new ClosureType($parameters, $returnType, $isVariadic, $templateTypeMap, templateTags: $templateTags, impurePoints: [
				new SimpleImpurePoint(
					'functionCall',
					'call to a Closure',
					false,
				),
			], assertions: $assertions);
		} elseif ($mainType instanceof ClosureType) {
			$closure = new ClosureType($parameters, $returnType, $isVariadic, $templateTypeMap, templateTags: $templateTags, impurePoints: $mainType->getImpurePoints(), invalidateExpressions: $mainType->getInvalidateExpressions(), usedVariables: $mainType->getUsedVariables(), acceptsNamedArguments: $mainType->acceptsNamedArguments(), mustUseReturnValue: $mainType->mustUseReturnValue(), assertions: $assertions, isStatic: $mainType->isStaticClosure());
			if ($closure->isPure()->yes() && $returnType->isVoid()->yes()) {
				return new ErrorType();
			}

			return $closure;
		}

		return new ErrorType();
	}

	/**
	 * Interprets a conditional return type referencing the callable's own parameter,
	 * like `callable(mixed $value): ($value is int ? true : false)`, as a type predicate.
	 *
	 * @param list<NativeParameterReflection> $parameters
	 */
	private function resolveCallableReturnTypeAssertions(CallableTypeNode $typeNode, NameScope $nameScope, array $parameters): ?Assertions
	{
		$returnTypeNode = $typeNode->returnType;
		if (!$returnTypeNode instanceof ConditionalTypeForParameterNode) {
			return null;
		}

		foreach ($parameters as $parameter) {
			if ('$' . $parameter->getName() !== $returnTypeNode->parameterName) {
				continue;
			}

			return CallableAssertionsHelper::createAssertionsFromConditional(
				$returnTypeNode->parameterName,
				$this->resolveType($returnTypeNode->targetType, $nameScope),
				$returnTypeNode->negated,
				$this->resolveType($returnTypeNode->if, $nameScope),
				$this->resolveType($returnTypeNode->else, $nameScope),
			);
		}

		return null;
	}

	private function resolveArrayShapeNode(ArrayShapeNode $typeNode, NameScope $nameScope): Type
	{
		$items = [];
		foreach ($typeNode->items as $itemNode) {
			$items[] = [
				$this->resolveArrayShapeOffsetType($itemNode, $nameScope),
				$this->resolveType($itemNode->valueType, $nameScope),
				$itemNode->optional,
			];
		}

		$unsealed = null;
		if (!$typeNode->sealed && $typeNode->unsealedType !== null && $typeNode->unsealedType->keyType instanceof TemplateDeclarationTypeNode) {
			// array{a: int, ...<K of key-of<Config>, Config[K]>}: the value of each extra key is the value type with K standing for it
			$keyNode = $typeNode->unsealedType->keyType;
			$bound = $this->resolveType($keyNode->bound, $nameScope);
			if ($keyNode->name === '' || !$this->isArrayKeyTemplateBound($bound)) {
				return new ErrorType();
			}

			$unsealed = $this->resolveWithArrayKeyTemplate($keyNode->name, $bound, (string) $typeNode, $typeNode->unsealedType->valueType, $nameScope);
		} elseif (!$typeNode->sealed) {
			// A key type that is not written down is derived from the shape kind
			// when the shape gets built, so that it can be printed back as `...`.
			$unsealedKeyType = $typeNode->unsealedType === null || $typeNode->unsealedType->keyType === null
				? null
				: $this->transformUnsafeArrayKey($this->resolveType($typeNode->unsealedType->keyType, $nameScope));

			$unsealedValueType = $typeNode->unsealedType === null
				? new MixedType()
				: $this->resolveType($typeNode->unsealedType->valueType, $nameScope);

			$unsealed = [$unsealedKeyType, $unsealedValueType];
		}

		return LateResolvableArrayShapeType::create($items, $unsealed, $typeNode->kind);
	}

	private function resolveArrayShapeOffsetType(ArrayShapeItemNode $itemNode, NameScope $nameScope): ?Type
	{
		if ($itemNode->keyName instanceof ConstExprIntegerNode) {
			return new ConstantIntegerType((int) $itemNode->keyName->value);
		} elseif ($itemNode->keyName instanceof IdentifierTypeNode) {
			$templateType = $nameScope->resolveTemplateTypeName($itemNode->keyName->name);
			if ($templateType !== null) {
				return $templateType;
			}

			return new ConstantStringType($itemNode->keyName->name);
		} elseif ($itemNode->keyName instanceof ConstExprStringNode) {
			return new ConstantStringType($itemNode->keyName->value);
		} elseif ($itemNode->keyName instanceof ConstFetchNode) {
			$constExpr = $itemNode->keyName;
			if ($constExpr->className === '') {
				throw new ShouldNotHappenException(); // global constant should get parsed as class name in IdentifierTypeNode
			}

			$isStatic = false;
			if ($nameScope->getClassName() !== null) {
				switch (strtolower($constExpr->className)) {
					case 'static':
						$className = $nameScope->getClassName();
						$isStatic = true;
						break;

					case 'self':
						$className = $nameScope->getClassName();
						break;

					case 'parent':
						if ($this->getReflectionProvider()->hasClass($nameScope->getClassName())) {
							$classReflection = $this->getReflectionProvider()->getClass($nameScope->getClassName());
							if ($classReflection->getParentClass() === null) {
								return new ErrorType();

							}

							$className = $classReflection->getParentClass()->getName();
						}
						break;
				}
			}

			if (!isset($className)) {
				$templateType = $nameScope->resolveTemplateTypeName($constExpr->className);
				if ($templateType instanceof TemplateType) {
					if (strtolower($constExpr->name) === 'class') {
						return new GenericClassStringType($templateType);
					}

					// see resolveConstTypeNode()
					$boundClassReflections = $templateType->getBound()->getObjectClassReflections();
					if (count($boundClassReflections) !== 1 || !$boundClassReflections[0]->isFinal()) {
						return new ClassConstantAccessType($templateType, $constExpr->name);
					}

					$className = $boundClassReflections[0]->getName();
				}
			}

			$className ??= $nameScope->resolveStringName($constExpr->className);

			if (!$this->getReflectionProvider()->hasClass($className)) {
				return new ErrorType();
			}
			$classReflection = $this->getReflectionProvider()->getClass($className);

			if ($isStatic && $classReflection->isFinal()) {
				$isStatic = false;
			}

			$constantName = $constExpr->name;
			if (strtolower($constantName) === 'class') {
				if ($isStatic) {
					return new GenericClassStringType(new StaticType($classReflection));
				}

				return new ConstantStringType($classReflection->getName(), true);
			}

			if (!$classReflection->hasConstant($constantName)) {
				return new ErrorType();
			}

			if ($isStatic) {
				return new ClassConstantAccessType(new StaticType($classReflection), $constantName);
			}

			$reflectionConstant = $classReflection->getNativeReflection()->getReflectionConstant($constantName);
			if ($reflectionConstant === false) {
				return new ErrorType();
			}
			$declaringClass = $reflectionConstant->getDeclaringClass();

			return $this->initializerExprTypeResolver->getType($reflectionConstant->getValueExpression(), InitializerExprContext::fromClass($declaringClass->getName(), $declaringClass->getFileName() ?: null));
		} elseif ($itemNode->keyName !== null) {
			throw new ShouldNotHappenException('Unsupported key node type: ' . get_class($itemNode->keyName));
		}

		return null;
	}

	private function resolveObjectShapeNode(ObjectShapeNode $typeNode, NameScope $nameScope): Type
	{
		$items = [];
		foreach ($typeNode->items as $itemNode) {
			if ($itemNode->keyName instanceof IdentifierTypeNode) {
				$keyType = $nameScope->resolveTemplateTypeName($itemNode->keyName->name)
					?? new ConstantStringType($itemNode->keyName->name);
			} else {
				$keyType = new ConstantStringType($itemNode->keyName->value);
			}

			$items[] = [$keyType, $this->resolveType($itemNode->valueType, $nameScope), $itemNode->optional];
		}

		return LateResolvableObjectShapeType::create($items);
	}

	private function resolveConstTypeNode(ConstTypeNode $typeNode, NameScope $nameScope): Type
	{
		$constExpr = $typeNode->constExpr;
		if ($constExpr instanceof ConstExprArrayNode) {
			throw new ShouldNotHappenException(); // we prefer array shapes
		}

		if (
			$constExpr instanceof ConstExprFalseNode
			|| $constExpr instanceof ConstExprTrueNode
			|| $constExpr instanceof ConstExprNullNode
		) {
			throw new ShouldNotHappenException(); // we prefer IdentifierTypeNode
		}

		if ($constExpr instanceof ConstFetchNode) {
			if ($constExpr->className === '') {
				throw new ShouldNotHappenException(); // global constant should get parsed as class name in IdentifierTypeNode
			}

			$isStatic = false;
			if ($nameScope->getClassName() !== null) {
				switch (strtolower($constExpr->className)) {
					case 'static':
						$className = $nameScope->getClassName();
						$isStatic = true;
						break;

					case 'self':
						$className = $nameScope->getClassName();
						break;

					case 'parent':
						if ($this->getReflectionProvider()->hasClass($nameScope->getClassName())) {
							$classReflection = $this->getReflectionProvider()->getClass($nameScope->getClassName());
							if ($classReflection->getParentClass() === null) {
								return new ErrorType();

							}

							$className = $classReflection->getParentClass()->getName();
						}
						break;
				}
			}

			if (!isset($className)) {
				$templateType = $nameScope->resolveTemplateTypeName($constExpr->className);
				if ($templateType instanceof TemplateType) {
					if (strtolower($constExpr->name) === 'class') {
						return new GenericClassStringType($templateType);
					}

					// A template bound to a final class can only be that class. Any other can be a class
					// declaring constants its bound does not - known once the template is resolved.
					$boundClassReflections = $templateType->getBound()->getObjectClassReflections();
					if (count($boundClassReflections) !== 1 || !$boundClassReflections[0]->isFinal()) {
						return new ClassConstantAccessType($templateType, $constExpr->name);
					}

					$className = $boundClassReflections[0]->getName();
				}
			}

			$className ??= $nameScope->resolveStringName($constExpr->className);

			if (!$this->getReflectionProvider()->hasClass($className)) {
				return new ErrorType();
			}

			$classReflection = $this->getReflectionProvider()->getClass($className);

			if ($isStatic && $classReflection->isFinal()) {
				$isStatic = false;
			}

			$constantName = $constExpr->name;
			if (strtolower($constantName) === 'class') {
				if ($isStatic) {
					return new GenericClassStringType(new StaticType($classReflection));
				}

				return new ConstantStringType($classReflection->getName(), true);
			}

			// A class that is not final can have subclasses declaring constants it does not - what
			// static:: stands for is known once static is resolved.
			if ($isStatic) {
				return new ClassConstantAccessType(new StaticType($classReflection), $constantName);
			}

			if (Strings::contains($constantName, '*')) {
				// convert * into .*? and escape everything else so the constants can be matched against the pattern
				$pattern = '{^' . str_replace('\\*', '.*?', preg_quote($constantName)) . '$}D';
				$constantTypes = [];
				foreach ($classReflection->getNativeReflection()->getReflectionConstants() as $reflectionConstant) {
					$classConstantName = $reflectionConstant->getName();
					if (Strings::match($classConstantName, $pattern) === null) {
						continue;
					}

					if ($classReflection->isEnum() && $classReflection->hasEnumCase($classConstantName)) {
						$constantTypes[] = new EnumCaseObjectType($classReflection->getName(), $classConstantName);
						continue;
					}

					$declaringClassName = $reflectionConstant->getDeclaringClass()->getName();
					if (!$this->getReflectionProvider()->hasClass($declaringClassName)) {
						continue;
					}

					$constantTypes[] = $this->initializerExprTypeResolver->getType(
						$reflectionConstant->getValueExpression(),
						InitializerExprContext::fromClassReflection(
							$this->getReflectionProvider()->getClass($declaringClassName),
						),
					);
				}

				if (count($constantTypes) === 0) {
					return new ErrorType();
				}

				return TypeCombinator::union(...$constantTypes);
			}

			if (!$classReflection->hasConstant($constantName)) {
				return new ErrorType();
			}

			if ($classReflection->isEnum() && $classReflection->hasEnumCase($constantName)) {
				return new EnumCaseObjectType($classReflection->getName(), $constantName);
			}

			$reflectionConstant = $classReflection->getNativeReflection()->getReflectionConstant($constantName);
			if ($reflectionConstant === false) {
				return new ErrorType();
			}
			$declaringClass = $reflectionConstant->getDeclaringClass();

			return $this->initializerExprTypeResolver->getType($reflectionConstant->getValueExpression(), InitializerExprContext::fromClass($declaringClass->getName(), $declaringClass->getFileName() ?: null));
		}

		if ($constExpr instanceof ConstExprFloatNode) {
			return new ConstantFloatType((float) $constExpr->value);
		}

		if ($constExpr instanceof ConstExprIntegerNode) {
			return new ConstantIntegerType((int) $constExpr->value);
		}

		if ($constExpr instanceof ConstExprStringNode) {
			return new ConstantStringType($constExpr->value);
		}

		return new ErrorType();
	}

	private function resolveOffsetAccessNode(OffsetAccessTypeNode $typeNode, NameScope $nameScope): Type
	{
		$type = $this->resolveType($typeNode->type, $nameScope);
		$offset = $this->resolveType($typeNode->offset, $nameScope);

		if ($type->isOffsetAccessible()->no() || $type->hasOffsetValueType($offset)->no()) {
			return new ErrorType();
		}

		return new OffsetAccessType($type, $offset);
	}

	/**
	 * `min` and `max` are the infinities on either side, `float<min, min>` is -INF.
	 */
	private function resolveFloatRangeBound(Type $type, TypeNode $typeNode): ?float
	{
		if ($typeNode instanceof IdentifierTypeNode && $typeNode->name === 'min') {
			return -INF;
		}

		if ($typeNode instanceof IdentifierTypeNode && $typeNode->name === 'max') {
			return INF;
		}

		if ($type instanceof ConstantIntegerType) {
			return (float) $type->getValue();
		}

		if ($type instanceof ConstantFloatType && !is_nan($type->getValue())) {
			return $type->getValue();
		}

		return null;
	}

	private function expandIntMaskToType(Type $type): ?Type
	{
		$ints = array_map(static fn (ConstantIntegerType $type) => $type->getValue(), TypeUtils::getConstantIntegers($type));
		if (count($ints) === 0) {
			return null;
		}

		$values = [];

		foreach ($ints as $int) {
			if ($int !== 0 && !array_key_exists($int, $values)) {
				foreach ($values as $value) {
					$computedValue = $value | $int;
					$values[$computedValue] = $computedValue;
				}
			}

			$values[$int] = $int;
		}

		$values[0] = 0;

		$min = min($values);
		$max = max($values);

		if ($max - $min === count($values) - 1) {
			return IntegerRangeType::fromInterval($min, $max);
		}

		if (count($values) > InitializerExprTypeResolver::CALCULATE_SCALARS_LIMIT) {
			return IntegerRangeType::fromInterval($min, $max);
		}

		return TypeCombinator::union(...array_map(static fn ($value) => new ConstantIntegerType($value), $values));
	}

	/**
	 * @api
	 * @param TypeNode[] $typeNodes
	 * @return list<Type>
	 */
	public function resolveMultiple(array $typeNodes, NameScope $nameScope): array
	{
		$types = [];
		foreach ($typeNodes as $typeNode) {
			$types[] = $this->resolveType($typeNode, $nameScope);
		}

		return $types;
	}

	private function getReflectionProvider(): ReflectionProvider
	{
		return $this->reflectionProviderProvider->getReflectionProvider();
	}

	private function getTypeAliasResolver(): TypeAliasResolver
	{
		return $this->typeAliasResolverProvider->getTypeAliasResolver();
	}

}
