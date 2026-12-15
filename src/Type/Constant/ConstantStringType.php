<?php declare(strict_types = 1);

namespace PHPStan\Type\Constant;

use Nette\Utils\RegexpException;
use Nette\Utils\Strings;
use PhpParser\Node\Name;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDoc\EscapedConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\Callables\FunctionCallableVariant;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\ClassNameHelper;
use PHPStan\Reflection\InaccessibleMethod;
use PHPStan\Reflection\PhpVersionStaticAccessor;
use PHPStan\Reflection\ReflectionProviderStaticAccessor;
use PHPStan\Reflection\TrivialParametersAcceptor;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryLiteralStringType;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\ClassNameToObjectTypeResult;
use PHPStan\Type\ClassStringType;
use PHPStan\Type\CompoundType;
use PHPStan\Type\ConstantScalarType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\InstanceofDeprecated;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\StringType;
use PHPStan\Type\Traits\ConstantScalarTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use PHPStan\Type\ValueSet;
use PHPStan\Type\VerbosityLevel;
use function addcslashes;
use function array_unique;
use function array_values;
use function in_array;
use function is_float;
use function is_int;
use function is_numeric;
use function key;
use function ltrim;
use function strlen;
use function strtolower;
use function strtoupper;
use function substr;

/** @api */
#[InstanceofDeprecated(insteadUse: 'Type::getConstantStrings()')]
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ConstantStringType.cpp')]
class ConstantStringType extends StringType implements ConstantScalarType
{

	private const DESCRIBE_LIMIT = 20;

	use ConstantScalarTypeTrait;
	use ConstantScalarToBooleanTrait;

	private ?ObjectType $objectType = null;

	private ?Type $arrayKeyType = null;

	private ?string $valueAsClassName = null;

	/** @var array<int, string> */
	private array $cachedDescriptions = [];

	/** @api */
	public function __construct(private string $value, private bool $isClassString = false)
	{
		parent::__construct();
	}

	public function getValue(): string
	{
		return $this->value;
	}

	public function getConstantStrings(): array
	{
		return [$this];
	}

	public function isClassString(): TrinaryLogic
	{
		if ($this->isClassString) {
			return TrinaryLogic::createYes();
		}

		$reflectionProvider = ReflectionProviderStaticAccessor::getInstance();

		return TrinaryLogic::createFromBoolean($reflectionProvider->hasClass($this->value));
	}

	/**
	 * Whether the value may name a class when it is compared: a class PHPStan does not know
	 * may still exist at runtime, so a name of the right form is maybe one. Passing the value
	 * where a class-string is expected asks isClassString(), which knows only known classes.
	 */
	public function canBeClassString(): TrinaryLogic
	{
		if ($this->isClassString()->yes()) {
			return TrinaryLogic::createYes();
		}

		return ClassNameHelper::isValidClassName($this->value)
			? TrinaryLogic::createMaybe()
			: TrinaryLogic::createNo();
	}

	public function getClassStringObjectType(): Type
	{
		if ($this->isClassString()->yes()) {
			return new ObjectType($this->getValueAsClassName());
		}

		return new ErrorType();
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return $this->getClassStringObjectType();
	}

	public function describe(VerbosityLevel $level): string
	{
		$levelValue = $level->getLevelValue();

		if (isset($this->cachedDescriptions[$levelValue])) {
			return $this->cachedDescriptions[$levelValue];
		}

		// what VerbosityLevel::handle() would pick, without creating its callbacks
		if ($level->isTypeOnly()) {
			return 'string';
		}

		if ($level->isValue()) {
			$value = $this->value;

			if (!$this->isClassString) {
				try {
					$value = Strings::truncate($value, self::DESCRIBE_LIMIT);
				} catch (RegexpException) {
					$value = substr($value, 0, self::DESCRIBE_LIMIT) . "\u{2026}";
				}
			}

			return $this->cachedDescriptions[$levelValue] = self::export($value);
		}

		return $this->cachedDescriptions[$levelValue] = self::export($this->value);
	}

	private function export(string $value): string
	{
		$escapedValue = addcslashes($value, "\0..\37");
		if ($escapedValue !== $value) {
			return '"' . addcslashes($value, "\0..\37\\\"") . '"';
		}

		return "'" . addcslashes($value, '\\\'') . "'";
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($type instanceof GenericClassStringType) {
			$canBeClassString = $this->canBeClassString();
			if ($canBeClassString->no()) {
				return IsSuperTypeOfResult::createNo();
			}

			$genericType = $type->getGenericType();
			// the classes of a name PHPStan does not know are not known either
			if ($genericType instanceof MixedType || $canBeClassString->maybe()) {
				return IsSuperTypeOfResult::createMaybe();
			}
			if ($genericType instanceof StaticType) {
				$genericType = $genericType->getStaticObjectType();
			}

			// We are transforming constant class-string to ObjectType. But we need to filter out
			// an uncertainty originating in possible ObjectType's class subtypes.
			$objectType = $this->getObjectType();

			// Do not use TemplateType's isSuperTypeOf handling directly because it takes ObjectType
			// uncertainty into account.
			if ($genericType instanceof TemplateType) {
				$genericType = $genericType->getBound();
			}

			// The class of an object does not depend on its type arguments, so 'Foo' can name
			// the class of a Foo<int>.
			$genericType = TypeTraverser::map($genericType, static function (Type $type, callable $traverse): Type {
				if ($type instanceof GenericObjectType) {
					return new ObjectType($type->getClassName());
				}

				return $traverse($type);
			});
			$isSuperType = $genericType->isSuperTypeOf($objectType);

			// Explicitly handle the uncertainty for Yes & Maybe.
			if ($isSuperType->yes()) {
				return IsSuperTypeOfResult::createMaybe();
			}
			return IsSuperTypeOfResult::createNo();
		}
		if ($type instanceof ClassStringType) {
			return $this->canBeClassString()->no() ? IsSuperTypeOfResult::createNo() : IsSuperTypeOfResult::createMaybe();
		}

		if ($type instanceof self) {
			return $this->value === $type->value ? IsSuperTypeOfResult::createYes() : IsSuperTypeOfResult::createNo();
		}

		if ($type instanceof parent) {
			return IsSuperTypeOfResult::createMaybe();
		}

		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($this);
		}

		return IsSuperTypeOfResult::createNo();
	}

	public function isCallable(): TrinaryLogic
	{
		if ($this->value === '') {
			return TrinaryLogic::createNo();
		}

		$reflectionProvider = ReflectionProviderStaticAccessor::getInstance();

		// 'my_function'
		if ($reflectionProvider->hasFunction(new Name($this->value), null)) {
			return TrinaryLogic::createYes();
		}

		// 'MyClass::myStaticFunction'
		$matches = Strings::match($this->value, '#^([a-zA-Z_\\x7f-\\xff\\\\][a-zA-Z0-9_\\x7f-\\xff\\\\]*)::([a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*)\z#');
		if ($matches !== null) {
			if (!$reflectionProvider->hasClass($matches[1])) {
				return TrinaryLogic::createMaybe();
			}

			$classRef = $reflectionProvider->getClass($matches[1]);
			if ($classRef->hasMethod($matches[2])) {
				$phpVersion = PhpVersionStaticAccessor::getInstance();
				if (!$phpVersion->supportsCallableInstanceMethods()) {
					$method = $classRef->getMethod($matches[2], new OutOfClassScope());

					if (!$method->isStatic()) {
						return TrinaryLogic::createNo();
					}
				}

				return TrinaryLogic::createYes();
			}

			if (!$classRef->isFinalByKeyword()) {
				return TrinaryLogic::createMaybe();
			}

			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createNo();
	}

	public function getCallableParametersAcceptors(ClassMemberAccessAnswerer $scope): array
	{
		if ($this->value === '') {
			return [];
		}

		$reflectionProvider = ReflectionProviderStaticAccessor::getInstance();

		// 'my_function'
		$functionName = new Name($this->value);
		if ($reflectionProvider->hasFunction($functionName, null)) {
			$function = $reflectionProvider->getFunction($functionName, null);
			return FunctionCallableVariant::createFromVariants($function, $function->getVariants());
		}

		// 'MyClass::myStaticFunction'
		$matches = Strings::match($this->value, '#^([a-zA-Z_\\x7f-\\xff\\\\][a-zA-Z0-9_\\x7f-\\xff\\\\]*)::([a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*)\z#');
		if ($matches !== null) {
			if (!$reflectionProvider->hasClass($matches[1])) {
				return [new TrivialParametersAcceptor()];
			}

			$classReflection = $reflectionProvider->getClass($matches[1]);
			if ($classReflection->hasMethod($matches[2])) {
				$method = $classReflection->getMethod($matches[2], $scope);
				if (!$scope->canCallMethod($method)) {
					return [new InaccessibleMethod($method)];
				}

				return FunctionCallableVariant::createFromVariants($method, $method->getVariants());
			}

			if (!$classReflection->isFinalByKeyword()) {
				return [new TrivialParametersAcceptor()];
			}
		}

		throw new ShouldNotHappenException();
	}

	public function toNumber(): Type
	{
		if (is_numeric($this->value)) {
			$value = $this->value;
			$value = +$value;
			if (is_float($value)) {
				return new ConstantFloatType($value);
			}

			return new ConstantIntegerType($value);
		}

		return new ErrorType();
	}

	public function toBitwiseNotType(): Type
	{
		return new ConstantStringType(~$this->value);
	}

	public function toObjectTypeForInstanceofCheck(): ClassNameToObjectTypeResult
	{
		return new ClassNameToObjectTypeResult(new ObjectType($this->getValueAsClassName()), false);
	}

	public function toObjectTypeForIsACheck(Type $objectOrClassType, bool $allowString, bool $allowSameClass): ClassNameToObjectTypeResult
	{
		$className = $this->getValueAsClassName();
		$objectOrClassTypeClassNames = $objectOrClassType->getObjectClassNames();
		if ($allowString) {
			foreach ($objectOrClassType->getConstantStrings() as $constantString) {
				$objectOrClassTypeClassNames[] = ltrim($constantString->getValue(), '\\');
			}
			$objectOrClassTypeClassNames = array_values(array_unique($objectOrClassTypeClassNames));
		}

		$uncertainty = false;
		if (!$allowSameClass) {
			if ($objectOrClassTypeClassNames === [$className]) {
				$isSameClass = true;
				foreach ($objectOrClassType->getObjectClassReflections() as $classReflection) {
					if (!$classReflection->isFinal()) {
						$isSameClass = false;
						break;
					}
				}

				if ($isSameClass) {
					return new ClassNameToObjectTypeResult(new NeverType(), false);
				}
			}

			if (
				// For object, as soon as the exact same type is provided
				// in the list we cannot be sure of the result
				in_array($className, $objectOrClassTypeClassNames, true)
				// This also occurs for generic class string
				|| ($allowString && $objectOrClassTypeClassNames === [] && $objectOrClassType->isSuperTypeOf($this)->yes())
			) {
				$uncertainty = true;
			}
		}

		if ($allowString) {
			return new ClassNameToObjectTypeResult(
				new UnionType([
					new ObjectType($className),
					new GenericClassStringType(new ObjectType($className)),
				]),
				$uncertainty,
			);
		}

		return new ClassNameToObjectTypeResult(new ObjectType($className), $uncertainty);
	}

	public function toAbsoluteNumber(): Type
	{
		return $this->toNumber()->toAbsoluteNumber();
	}

	public function toInteger(): Type
	{
		return new ConstantIntegerType((int) $this->value);
	}

	public function toFloat(): Type
	{
		return new ConstantFloatType((float) $this->value);
	}

	public function toArrayKey(): Type
	{
		if ($this->arrayKeyType !== null) {
			return $this->arrayKeyType;
		}

		/** @var int|string $offsetValue */
		$offsetValue = key([$this->value => null]);

		if ($offsetValue === $this->value) {
			return $this;
		}

		return $this->arrayKeyType = is_int($offsetValue) ? new ConstantIntegerType($offsetValue) : new ConstantStringType($offsetValue);
	}

	public function isString(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function isNumericString(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean(is_numeric($this->getValue()));
	}

	public function isDecimalIntegerString(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean((string) (int) $this->value === $this->value);
	}

	public function isNonEmptyString(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean($this->getValue() !== '');
	}

	public function isNonFalsyString(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean(!in_array($this->getValue(), ['', '0'], true));
	}

	public function isLiteralString(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	/** A constant is a value of its cell, not the whole cell: StringRefinement::ofConstant(). */
	public function getStringRefinement(): ?int
	{
		return null;
	}

	public function isLowercaseString(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean(strtolower($this->value) === $this->value);
	}

	public function isUppercaseString(): TrinaryLogic
	{
		return TrinaryLogic::createFromBoolean(strtoupper($this->value) === $this->value);
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		if ($offsetType->isInteger()->yes()) {
			$strlen = strlen($this->value);
			$strLenType = IntegerRangeType::fromInterval(-$strlen, $strlen - 1);
			return $strLenType->isSuperTypeOf($offsetType)->result;
		}

		return parent::hasOffsetValueType($offsetType);
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		if ($offsetType->isInteger()->yes()) {
			$strlen = strlen($this->value);
			$strLenType = IntegerRangeType::fromInterval(-$strlen, $strlen - 1);

			$isInString = $strLenType->isSuperTypeOf($offsetType);
			if ($isInString->no()) {
				return new ErrorType();
			}

			/** @var list<ConstantIntegerType> $finiteTypes */
			$finiteTypes = TypeCombinator::intersect($strLenType, $offsetType)->getFiniteTypes();
			if ($finiteTypes === []) {
				return parent::getOffsetValueType($offsetType);
			}

			$chars = [];
			foreach ($finiteTypes as $constantInteger) {
				$chars[] = new self($this->value[$constantInteger->getValue()]);
			}
			if (!$isInString->yes()) {
				$chars[] = new self('');
			}

			return TypeCombinator::union(...$chars);
		}

		return parent::getOffsetValueType($offsetType);
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		$valueStringType = $valueType->toString();
		if ($valueStringType instanceof ErrorType) {
			return new ErrorType();
		}
		if (
			$offsetType instanceof ConstantIntegerType
			&& $valueStringType instanceof ConstantStringType
		) {
			$value = $this->value;
			$offsetValue = $offsetType->getValue();
			if ($offsetValue < 0) {
				return new ErrorType();
			}
			$stringValue = $valueStringType->getValue();
			if (strlen($stringValue) !== 1) {
				return new ErrorType();
			}
			$value[$offsetValue] = $stringValue;

			return new self($value);
		}

		return parent::setOffsetValueType($offsetType, $valueType);
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		return parent::setOffsetValueType($offsetType, $valueType);
	}

	public function append(self $otherString): self
	{
		return new self($this->getValue() . $otherString->getValue());
	}

	public function generalize(GeneralizePrecision $precision): Type
	{
		if ($this->isClassString) {
			if ($precision->isMoreSpecific()) {
				return new ClassStringType();
			}

			return new StringType();
		}

		if ($this->getValue() !== '' && $precision->isMoreSpecific()) {
			$accessories = [
				new StringType(),
				new AccessoryLiteralStringType(),
			];

			if (is_numeric($this->getValue())) {
				$accessories[] = new AccessoryNumericStringType();
			}

			if ($this->getValue() !== '0') {
				$accessories[] = new AccessoryNonFalsyStringType();
			} else {
				$accessories[] = new AccessoryNonEmptyStringType();
			}

			if (strtolower($this->getValue()) === $this->getValue()) {
				$accessories[] = new AccessoryLowercaseStringType();
			}

			if (strtoupper($this->getValue()) === $this->getValue()) {
				$accessories[] = new AccessoryUppercaseStringType();
			}

			return new IntersectionType($accessories);
		}

		if ($precision->isMoreSpecific()) {
			return new IntersectionType([
				new StringType(),
				new AccessoryLiteralStringType(),
			]);
		}

		return new StringType();
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			new ConstantBooleanType(true),
			IntegerRangeType::createAllGreaterThanOrEqualTo((float) $this->value),
		];

		if ($this->value === '') {
			$subtractedTypes[] = new NullType();
			$subtractedTypes[] = new StringType();
		}

		if (!(bool) $this->value) {
			$subtractedTypes[] = new ConstantBooleanType(false);
		}

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			IntegerRangeType::createAllGreaterThan((float) $this->value),
		];

		if (!(bool) $this->value) {
			$subtractedTypes[] = new ConstantBooleanType(true);
		}

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			new ConstantBooleanType(false),
			IntegerRangeType::createAllSmallerThanOrEqualTo((float) $this->value),
		];

		if ((bool) $this->value) {
			$subtractedTypes[] = new ConstantBooleanType(true);
		}

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			IntegerRangeType::createAllSmallerThan((float) $this->value),
		];

		if ((bool) $this->value) {
			$subtractedTypes[] = new ConstantBooleanType(false);
		}

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function canAccessConstants(): TrinaryLogic
	{
		return $this->isClassString();
	}

	public function hasConstant(string $constantName): TrinaryLogic
	{
		return $this->getObjectType()->hasConstant($constantName);
	}

	public function getConstant(string $constantName): ClassConstantReflection
	{
		return $this->getObjectType()->getConstant($constantName);
	}

	private function getObjectType(): ObjectType
	{
		return $this->objectType ??= new ObjectType($this->getValueAsClassName());
	}

	/**
	 * The value used as a class name: PHP accepts class names with a leading backslash, but the object types don't have it.
	 */
	private function getValueAsClassName(): string
	{
		return $this->valueAsClassName ??= ltrim($this->value, '\\');
	}

	public function toPhpDocNode(): TypeNode
	{
		return new ConstTypeNode(new EscapedConstExprStringNode($this->value));
	}

	public function toValueSet(): ValueSet
	{
		return ValueSet::createConstantString($this);
	}

}
