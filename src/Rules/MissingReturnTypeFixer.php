<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use Generator;
use PhpParser\Node;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Return_;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Fixable\PhpDoc\PhpDocEditor;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Php\PhpVersion;
use PHPStan\Php\PhpVersionFactory;
use PHPStan\PhpDocParser\Ast\Node as PhpDocAstNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTagNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ReturnTagValueNode;
use PHPStan\PhpDocParser\Printer\Printer;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Methods\ParentMethodHelper;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\IterableType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NativeTypePosition;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ParserNodeTypeToPHPStanType;
use PHPStan\Type\RecursiveTypeReference;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypehintHelper;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use PHPStan\Type\VoidType;
use function array_splice;
use function array_values;
use function count;
use function is_array;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strtolower;

/**
 * Infers the return type of a function from its body and fixes the missing return type
 * with a native type and a @return PHPDoc tag. Experimental, enabled by the fixMissingReturnTypes feature toggle.
 *
 * What a function returns is described by its return info: the union of the returned values (never when
 * there are none), whether it returns without a value, falling off its end or with a bare return statement,
 * and whether it has a return statement with a value, even one that never returns, like a call to a function returning never,
 * or an unreachable one. PHP checks every return statement against the return type.
 * A generator returns the Generator described by its yields.
 *
 * @phpstan-type ReturnInfo array{values: Type, void: bool, returnsValue: bool}
 */
#[AutowiredService]
final class MissingReturnTypeFixer
{

	/** An array shape with more keys is written as a general array, see generalize(). */
	private const ARRAY_SHAPE_KEYS_LIMIT = 10;

	public function __construct(
		#[AutowiredParameter(ref: '%featureToggles.fixMissingReturnTypes%')]
		private bool $enabled,
		private PhpDocEditor $phpDocEditor,
		private ReflectionProvider $reflectionProvider,
		private PhpVersion $phpVersion,
		private MissingTypehintCheck $missingTypehintCheck,
		private Printer $printer,
		private ParentMethodHelper $parentMethodHelper,
	)
	{
	}

	/**
	 * Identifies a function or a method in the collected data. A method of a trait is a method of the class using it.
	 */
	public static function getKey(?string $className, string $functionName): string
	{
		if ($className === null) {
			return sprintf('function %s', strtolower($functionName));
		}

		return sprintf('%s::%s', $className, strtolower($functionName));
	}

	/**
	 * The PHPDoc type MissingReturnTypeFixRule resolves back in the context of $className, null when it cannot.
	 * Template types are resolved by their name only in their own class or function.
	 */
	public function serialize(Type $type): ?string
	{
		if ($type->hasTemplateOrLateResolvableType()) {
			return null;
		}

		return $this->printer->print($type->toPhpDocNode());
	}

	/**
	 * @param ReturnInfo $returnInfo
	 * @return array{values: string, void: bool, returnsValue: bool}|null
	 */
	public function serializeReturnInfo(array $returnInfo): ?array
	{
		$values = $this->serialize($returnInfo['values']);
		if ($values === null) {
			return null;
		}

		return ['values' => $values, 'void' => $returnInfo['void'], 'returnsValue' => $returnInfo['returnsValue']];
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function supportsReturnCovariance(): bool
	{
		return $this->phpVersion->supportsReturnCovariance();
	}

	/**
	 * @return ReturnInfo
	 */
	public function getReturnInfo(MethodReturnStatementsNode|FunctionReturnStatementsNode $node): array
	{
		$values = [];
		foreach ($node->getReturnStatements() as $returnStatement) {
			$expr = $returnStatement->getReturnNode()->expr;
			if ($expr === null) {
				continue;
			}

			$values[] = $returnStatement->getScope()->getType($expr);
		}

		// PHP checks the unreachable return statements against the return type too,
		// a function that always throws cannot declare never when it has return 'value'; after the throw
		$void = !$node->getStatementResult()->isAlwaysTerminating();
		$returnsValue = false;
		foreach (self::findReturns($node->getStatements()) as $return) {
			if ($return->expr === null) {
				$void = true;
			} else {
				$returnsValue = true;
			}
		}

		$returnInfo = [
			'values' => count($values) === 0 ? new NeverType(true) : TemplateTypeHelper::removeFinalByKeywordOverrides(TypeCombinator::union(...$values)),
			'void' => $void,
			'returnsValue' => $returnsValue,
		];
		if (!$node->isGenerator()) {
			return $returnInfo;
		}

		$keyTypes = [];
		$valueTypes = [];
		$sendTypes = [];
		foreach ($node->getYieldStatementsWithScope() as $yieldStatement) {
			$yieldNode = $yieldStatement->getYieldNode();
			$yieldScope = $yieldStatement->getScope();
			if ($yieldNode instanceof Yield_) {
				$keyTypes[] = $yieldNode->key === null ? new IntegerType() : $yieldScope->getType($yieldNode->key);
				$valueTypes[] = $yieldNode->value === null ? new NullType() : $yieldScope->getType($yieldNode->value);
				continue;
			}

			$iterableType = $yieldScope->getType($yieldNode->expr);
			$keyTypes[] = $iterableType->getIterableKeyType();
			$valueTypes[] = $iterableType->getIterableValueType();

			// the values sent to the generator are sent on to the generators it delegates to
			$generatorType = new ObjectType(Generator::class);
			if ($generatorType->isSuperTypeOf($iterableType)->no()) {
				continue;
			}

			$sendType = TypeCombinator::intersect($iterableType, $generatorType)->getTemplateType(Generator::class, 'TSend');
			if ($sendType->isSuperTypeOf(new MixedType())->yes()) {
				continue;
			}

			$sendTypes[] = $sendType;
		}

		return $this->createGeneratorReturnInfo(
			TemplateTypeHelper::removeFinalByKeywordOverrides(TypeCombinator::union(...$keyTypes)),
			TemplateTypeHelper::removeFinalByKeywordOverrides(TypeCombinator::union(...$valueTypes)),
			count($sendTypes) === 0 ? new MixedType(true) : TypeCombinator::intersect(...$sendTypes),
			$returnInfo,
		);
	}

	/**
	 * The return statements in the statements, reachable or not, without those of the functions and classes declared in them.
	 *
	 * @param array<mixed> $nodes
	 * @return list<Return_>
	 */
	private static function findReturns(array $nodes): array
	{
		$returns = [];
		foreach ($nodes as $node) {
			if (is_array($node)) {
				$returns = [...$returns, ...self::findReturns($node)];
				continue;
			}

			if (!$node instanceof Node || $node instanceof FunctionLike || $node instanceof ClassLike) {
				continue;
			}

			if ($node instanceof Return_) {
				$returns[] = $node;
				continue;
			}

			foreach ($node->getSubNodeNames() as $subNodeName) {
				$returns = [...$returns, ...self::findReturns([$node->{$subNodeName}])];
			}
		}

		return $returns;
	}

	/**
	 * @param ReturnInfo $returnInfo what the generator returns
	 * @return ReturnInfo
	 */
	private function createGeneratorReturnInfo(Type $keyType, Type $valueType, Type $sendType, array $returnInfo): array
	{
		// a generator returning nothing returns null to Generator::getReturn()
		$generatorReturnType = $this->combine([$returnInfo]) ?? TypeCombinator::addNull($returnInfo['values']);

		return [
			'values' => new GenericObjectType(Generator::class, [
				$keyType,
				$valueType,
				$sendType,
				$generatorReturnType,
			]),
			'void' => false,
			'returnsValue' => false,
		];
	}

	/**
	 * The type the functions with these return infos return together, null when no return type
	 * can be declared for them: some return nothing, others a value. With a declared return type,
	 * PHPStan reports falling off the end of the function, and PHP a bare return statement.
	 * Also null when they return only never or void with a return statement with a value,
	 * PHP forbids it in a function declaring never or void.
	 *
	 * @param non-empty-list<ReturnInfo> $returnInfos
	 */
	public function combine(array $returnInfos): ?Type
	{
		$values = [];
		$void = false;
		$returnsValue = false;
		foreach ($returnInfos as $returnInfo) {
			$values[] = $returnInfo['values'];
			$void = $void || $returnInfo['void'];
			$returnsValue = $returnsValue || $returnInfo['returnsValue'];
		}

		$type = TypeCombinator::union(...$values);
		if ($returnsValue && ($type instanceof NeverType || $type->isVoid()->yes())) {
			return null;
		}
		if (!$void) {
			return $type;
		}

		if ($type instanceof NeverType) {
			return new VoidType();
		}

		return null;
	}

	/**
	 * The return types the methods the method overrides or implements declare, resolved in the class,
	 * the declared one and the native one. The fixed return type has to be within both, it cannot widen them.
	 * Null when there is no such method, or it declares no return type, or void, which allows anything.
	 *
	 * @return array{Type|null, Type|null}
	 */
	public function findParentReturnTypes(ClassReflection $classReflection, string $methodName): array
	{
		$returnTypes = [];
		$nativeReturnTypes = [];
		foreach ($this->parentMethodHelper->collectParentMethods($methodName, $classReflection) as [$parentMethod]) {
			$variants = $parentMethod->getVariants();
			if (count($variants) !== 1) {
				continue;
			}

			$nativeReturnType = $variants[0]->getNativeReturnType();
			if (!$nativeReturnType instanceof MixedType || $nativeReturnType->isExplicitMixed()) {
				$nativeReturnTypes[] = $nativeReturnType;
			}

			$returnType = TypehintHelper::decideType($nativeReturnType, TemplateTypeHelper::resolveToBounds($variants[0]->getPhpDocReturnType()));
			if (($returnType instanceof MixedType && !$returnType->isExplicitMixed()) || $returnType->isVoid()->yes()) {
				continue;
			}

			$returnTypes[] = $returnType;
		}

		return [
			count($returnTypes) === 0 ? null : TypeCombinator::intersect(...$returnTypes),
			count($nativeReturnTypes) === 0 ? null : TypeCombinator::intersect(...$nativeReturnTypes),
		];
	}

	/**
	 * The fix that declares the return type of the function. The native type is declared when the function
	 * does not have one, it is $nativeSourceType widened to what PHP allows, or to the closest common
	 * parent class of the returned objects. Null when $phpDocType cannot be written, or a native type cannot be declared.
	 *
	 * The @return tag is added or changed only when the native type does not say enough: with $phpDocType
	 * when the native type has an iterable, a generic class or a callable, whose value types, type arguments
	 * or signature only PHPDoc describes, and with the native type of the newest PHP version when the PHP version
	 * does not allow it, like static or a union type.
	 *
	 * The return type of a method has to be within the return types of the methods it overrides,
	 * see findParentReturnTypes(), when it is not, the method breaks their contract and is not fixed.
	 *
	 * Before PHP 7.4 return types are invariant: an overriding method declares the native type of the method
	 * it overrides, and a method is fixed only when the native types of the methods overriding it are the same.
	 *
	 * @param Type|null $declaredNativeType the native return type the function declares
	 * @param list<Type> $overridingNativeReturnTypes the native return types of the methods overriding the method
	 * @return (callable(ClassMethod|Function_): (ClassMethod|Function_))|null
	 */
	public function createFix(
		?Type $declaredNativeType,
		Type $phpDocType,
		Type $nativeSourceType,
		?ClassReflection $classReflection,
		?Type $parentReturnType = null,
		?Type $parentNativeReturnType = null,
		array $overridingNativeReturnTypes = [],
	): ?callable
	{
		// a recursive type can only be written with the `__recursive<…>` syntax of stubs,
		// and generalize() would unfold it without end, its values are the type again
		if (self::hasRecursiveType($phpDocType)) {
			return null;
		}

		$generalizedPhpDocType = $this->generalize($phpDocType);
		if ($parentReturnType === null || $parentReturnType->isSuperTypeOf($generalizedPhpDocType)->yes()) {
			$phpDocType = $generalizedPhpDocType;
		} elseif (!$parentReturnType->isSuperTypeOf($phpDocType)->yes()) {
			return null;
		}

		if (!$this->canWrite($phpDocType)) {
			return null;
		}

		$supportsReturnCovariance = $this->phpVersion->supportsReturnCovariance();
		$nativeTypeNode = null;
		$nativeType = $declaredNativeType;
		if ($nativeType === null) {
			// without return type covariance, the overriding method declares the same native type, the narrower type is in PHPDoc
			$nativeTypeNode = $this->createNativeTypeNode(!$supportsReturnCovariance && $parentNativeReturnType !== null ? $parentNativeReturnType : $nativeSourceType);
			if ($nativeTypeNode === null) {
				return null;
			}
			$nativeType = ParserNodeTypeToPHPStanType::resolve($nativeTypeNode, $classReflection);
		}

		if ($nativeType->isSuperTypeOf($phpDocType)->no()) {
			return null;
		}

		if ($parentNativeReturnType !== null && !$parentNativeReturnType->isSuperTypeOf($nativeType)->yes()) {
			return null;
		}

		// without return type covariance, the overriding methods have to declare the same native type
		if (!$supportsReturnCovariance) {
			foreach ($overridingNativeReturnTypes as $overridingNativeReturnType) {
				if (!$overridingNativeReturnType->equals($nativeType)) {
					return null;
				}
			}
		}

		$returnedPhpDocType = $this->getPhpDocType($phpDocType, $classReflection);
		$phpDocTypeNode = $returnedPhpDocType->toPhpDocNode();
		// the native type says everything, a new @return tag would only repeat it
		$addsTag = !$nativeType->equals($returnedPhpDocType);

		$phpDocEditor = $this->phpDocEditor;

		return static function (ClassMethod|Function_ $node) use ($nativeTypeNode, $phpDocTypeNode, $addsTag, $phpDocEditor): ClassMethod|Function_ {
			if ($nativeTypeNode !== null) {
				$node->returnType = $nativeTypeNode;
			}

			if (!$addsTag && $node->getDocComment() === null) {
				return $node;
			}

			$phpDocEditor->edit($node, static function (PhpDocAstNode $phpDocNode) use ($phpDocTypeNode, $addsTag): PhpDocAstNode {
				if (!$phpDocNode instanceof PhpDocNode) {
					return $phpDocNode;
				}

				// a return tag left behind would contradict the new return type, like @return array|Dog of a method returning Dog,
				// it gets the new type, or it is removed when it only repeats the native type
				$hasReturnTag = false;
				$children = [];
				foreach ($phpDocNode->children as $child) {
					if ($child instanceof PhpDocTagNode && $child->value instanceof ReturnTagValueNode) {
						$hasReturnTag = true;
						if (!$addsTag && $child->value->description === '') {
							continue;
						}

						$child->value->type = $phpDocTypeNode;
					}

					$children[] = $child;
				}

				if (!$hasReturnTag && $addsTag) {
					// the ignore tags at the end of the PHPDoc stay last
					$position = count($children);
					while ($position > 0 && $children[$position - 1] instanceof PhpDocTagNode && str_starts_with($children[$position - 1]->name, '@phpstan-ignore')) {
						$position--;
					}
					array_splice($children, $position, 0, [new PhpDocTagNode('@return', new ReturnTagValueNode($phpDocTypeNode, ''))]);
				}

				$phpDocNode->children = $children;

				return $phpDocNode;
			});

			return $node;
		};
	}

	/**
	 * Generalizes the returned type to one worth declaring: constant strings, integers and floats
	 * are generalized, so are all the constant values in an array, and an array shape stays a shape
	 * only with at most ARRAY_SHAPE_KEYS_LIMIT keys that are integers or ASCII identifiers,
	 * otherwise it is a general array.
	 */
	private function generalize(Type $type, bool $inArray = false): Type
	{
		$constantArrays = $type->getConstantArrays();
		if (count($constantArrays) === 1 && $type->isConstantArray()->yes()) {
			$type = $constantArrays[0];
			if (self::canStayArrayShape($type)) {
				return $type->traverse(fn (Type $innerType): Type => $this->generalize($innerType, true));
			}

			$arrayType = new ArrayType(
				$type->getIterableKeyType()->generalize(GeneralizePrecision::lessSpecific()),
				$this->generalize($type->getIterableValueType(), true),
			);
			if ($type->isList()->yes()) {
				$arrayType = TypeCombinator::intersect($arrayType, new AccessoryArrayListType());
			}
			if ($type->isIterableAtLeastOnce()->yes()) {
				$arrayType = TypeCombinator::intersect($arrayType, new NonEmptyArrayType());
			}

			return $arrayType;
		}

		// true is worth declaring as the return type, an array of true and false values is not
		if (
			$type->isConstantScalarValue()->yes()
			&& !$type->isNull()->yes()
			&& ($inArray || !$type->isBoolean()->yes())
		) {
			return $type->generalize(GeneralizePrecision::lessSpecific());
		}

		$isArray = $inArray || $type->isArray()->yes();

		return $type->traverse(fn (Type $innerType): Type => $this->generalize($innerType, $isArray));
	}

	private static function canStayArrayShape(ConstantArrayType $type): bool
	{
		$keyTypes = $type->getKeyTypes();
		if (count($keyTypes) > self::ARRAY_SHAPE_KEYS_LIMIT) {
			return false;
		}

		foreach ($keyTypes as $keyType) {
			if ($keyType->isString()->yes() && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $keyType->getValue()) !== 1) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the type can be written as the return type without causing other errors:
	 * it has to be known and every iterable, generic class and callable in it has to be described.
	 *
	 * A type with mixed in it, even explicit, is not written, except as the key type of array<V>.
	 * The analysis of the callers would stop at it, while the next round of fixes may infer a more
	 * precise type once the callees are typed. Only the TSend of a Generator is mixed when nothing
	 * restricts what can be sent to it.
	 */
	private function canWrite(Type $type): bool
	{
		return $this->isWithoutMixed($type)
			&& $this->missingTypehintCheck->getIterableTypesWithMissingValueTypehint($type) === []
			&& $this->missingTypehintCheck->getNonGenericObjectTypesWithGenericClass($type) === []
			&& $this->missingTypehintCheck->getCallablesWithMissingSignature($type) === [];
	}

	/** TypeTraverser walks the body of a recursive type and reaches the references to it there. */
	private static function hasRecursiveType(Type $type): bool
	{
		$hasRecursiveType = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$hasRecursiveType): Type {
			if ($type instanceof RecursiveTypeReference) {
				$hasRecursiveType = true;
				return $type;
			}

			return $traverse($type);
		});

		return $hasRecursiveType;
	}

	private function isWithoutMixed(Type $type): bool
	{
		$isWithoutMixed = true;
		TypeTraverser::map($type, function (Type $type, callable $traverse) use (&$isWithoutMixed): Type {
			if ($type instanceof TemplateType) {
				return $type;
			}

			if ($type instanceof ErrorType || $type instanceof MixedType) {
				$isWithoutMixed = false;
				return $type;
			}

			// array<string> has a mixed key type, PHPDoc cannot say more about the keys than array-key,
			// the item type itself is checked, $traverse would check only the types in it
			if (($type instanceof ArrayType || $type instanceof IterableType) && $type->getKeyType() instanceof MixedType) {
				$isWithoutMixed = $isWithoutMixed && $this->isWithoutMixed($type->getItemType());
				return $type;
			}

			if ($type instanceof GenericObjectType && $type->getClassName() === Generator::class) {
				$typeArguments = $type->getTypes();
				if (($typeArguments[2] ?? null) instanceof MixedType) {
					$typeArguments[2] = new NeverType(true);
				}
				$traverse(new GenericObjectType(Generator::class, $typeArguments));

				return $type;
			}

			return $traverse($type);
		});

		return $isWithoutMixed;
	}

	/**
	 * The type the @return tag describes: the native type of the newest PHP version,
	 * or the returned type when that native type does not describe everything a return type has to.
	 */
	private function getPhpDocType(Type $type, ?ClassReflection $classReflection): Type
	{
		$typeNode = $this->createNativeTypeNode($type, new PhpVersion(PhpVersionFactory::MAX_PHP_VERSION));
		if ($typeNode === null) {
			return $type;
		}

		$nativeType = ParserNodeTypeToPHPStanType::resolve($typeNode, $classReflection);
		$describesEverything = true;
		TypeTraverser::map($nativeType, static function (Type $type, callable $traverse) use (&$describesEverything): Type {
			if ($type instanceof UnionType || $type instanceof IntersectionType) {
				return $traverse($type);
			}

			if ($type->isIterable()->yes() || $type->isCallable()->yes()) {
				$describesEverything = false;
			}

			foreach ($type->getObjectClassReflections() as $typeClassReflection) {
				if (!$typeClassReflection->isGeneric()) {
					continue;
				}

				$describesEverything = false;
			}

			return $type;
		});

		return $describesEverything ? $nativeType : $type;
	}

	/**
	 * @return Identifier|Name|ComplexType|null
	 */
	private function createNativeTypeNode(Type $type, ?PhpVersion $phpVersion = null)
	{
		$position = NativeTypePosition::returnType($phpVersion ?? $this->phpVersion);
		$typeNode = $type->toNativePhpTypeNode($position);
		if ($typeNode !== null) {
			return $typeNode;
		}

		// never before PHP 8.1
		if ($type instanceof NeverType) {
			return (new VoidType())->toNativePhpTypeNode($position);
		}

		$commonParentType = $this->findCommonParentType(TypeCombinator::removeNull($type));
		if ($commonParentType === null) {
			return null;
		}

		if (!$type->isNull()->no()) {
			$commonParentType = TypeCombinator::addNull($commonParentType);
		}

		return $commonParentType->toNativePhpTypeNode($position);
	}

	/**
	 * The closest class or interface all the objects of the type are instances of, without union types before PHP 8.0
	 * and intersection types before PHP 8.1.
	 */
	private function findCommonParentType(Type $type): ?Type
	{
		if (!$type->isObject()->yes()) {
			return null;
		}

		$classNames = $type->getObjectClassNames();
		if (count($classNames) === 0) {
			return null;
		}

		// a single named class has no better candidate, an anonymous class is written as one of its ancestors
		$firstClass = $this->reflectionProvider->getClass($classNames[0]);
		if (count($classNames) === 1 && !$firstClass->isAnonymous()) {
			return null;
		}

		$candidates = [$firstClass, ...$firstClass->getParents(), ...array_values($firstClass->getInterfaces())];
		foreach ($candidates as $candidate) {
			if ($candidate->isAnonymous()) {
				continue;
			}

			$candidateType = new ObjectType($candidate->getName());
			if (!$candidateType->isSuperTypeOf($type)->yes()) {
				continue;
			}

			return $candidateType;
		}

		return null;
	}

}
