<?php declare(strict_types = 1);

namespace PHPStan\Rules\Classes;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PHPStan\Analyser\NameScope;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\SprintfHelper;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\PhpDoc\Tag\TypeAliasTag;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\ClassNameCheck;
use PHPStan\Rules\ClassNameNodePair;
use PHPStan\Rules\ClassNameUsageLocation;
use PHPStan\Rules\Generics\GenericObjectTypeCheck;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\PhpDoc\UnresolvableTypeHelper;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\CircularTypeAliasErrorType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function explode;
use function in_array;
use function sprintf;
use function strtolower;
use function trim;
use function ucfirst;

#[AutowiredService]
final class LocalTypeAliasesCheck
{

	/**
	 * @param array<string, string> $globalTypeAliases
	 */
	public function __construct(
		#[AutowiredParameter(ref: '%typeAliases%')]
		private array $globalTypeAliases,
		private ReflectionProvider $reflectionProvider,
		private TypeNodeResolver $typeNodeResolver,
		private MissingTypehintCheck $missingTypehintCheck,
		private ClassNameCheck $classCheck,
		private UnresolvableTypeHelper $unresolvableTypeHelper,
		private GenericObjectTypeCheck $genericObjectTypeCheck,
		#[AutowiredParameter]
		private bool $checkMissingTypehints,
		#[AutowiredParameter]
		private bool $checkClassCaseSensitivity,
		#[AutowiredParameter(ref: '%tips.discoveringSymbols%')]
		private bool $discoveringSymbolsTip,
		#[AutowiredParameter(ref: '%featureToggles.reportTemplateInImportedTypeAlias%')]
		private bool $reportTemplateInImportedTypeAlias = false,
	)
	{
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function check(Scope $scope, ClassReflection $reflection, ClassLike $node): array
	{
		$errors = [];
		foreach ($this->checkInTraitDefinitionContext($reflection) as $error) {
			$errors[] = $error;
		}
		foreach ($this->checkInTraitUseContext($scope, $reflection, $reflection, $node) as $error) {
			$errors[] = $error;
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function checkInTraitDefinitionContext(ClassReflection $reflection): array
	{
		$phpDoc = $reflection->getResolvedPhpDoc();
		if ($phpDoc === null) {
			return [];
		}

		return $this->checkDeclarations(
			$phpDoc,
			$reflection->getDisplayName(),
			sprintf('%s %s', $reflection->getClassTypeDescription(), $reflection->getDisplayName()),
			sprintf('%s %s', strtolower($reflection->getClassTypeDescription()), $reflection->getDisplayName(false)),
			$reflection->getTemplateTypeMap()->getTypes(),
			false,
		);
	}

	/**
	 * The type aliases declared and imported above a function or a method, which only its PHPDoc
	 * and its body see.
	 *
	 * @param string $description like `function foo()` or `method Foo::doFoo()`
	 * @return list<IdentifierRuleError>
	 */
	public function checkFunction(
		Scope $scope,
		ResolvedPhpDocBlock $phpDoc,
		string $description,
		Node $node,
	): array
	{
		if ($phpDoc->getTypeAliasTags() === [] && $phpDoc->getTypeAliasImportTags() === []) {
			return [];
		}

		$nameScope = $phpDoc->getNullableNameScope();

		return array_merge(
			$this->checkDeclarations(
				$phpDoc,
				$description,
				ucfirst($description),
				$description,
				$nameScope !== null ? $nameScope->getTemplateTypeMap()->getTypes() : [],
				true,
			),
			$this->checkTypeAliasTagTypes($scope, $phpDoc->getTypeAliasTags(), $node),
		);
	}

	/**
	 * @param string $scopeDescription where the alias is, for `Type alias X already exists as a class in scope of ...`
	 * @param string $ownerDescription the start of a sentence, like `Class Foo` or `Function foo()`
	 * @param string $templateOwnerDescription like `class Foo` or `function foo()`
	 * @param array<string, Type> $templateTypes the templates the aliases are declared next to
	 * @param bool $isFunction aliases above a function or a method: one named like a template in scope is reported here,
	 *                         for a class TemplateTypeCheck does that from the side of the template, and an alias imported
	 *                         from the class the function is in keeps the class's templates
	 * @return list<IdentifierRuleError>
	 */
	private function checkDeclarations(
		ResolvedPhpDocBlock $phpDoc,
		string $scopeDescription,
		string $ownerDescription,
		string $templateOwnerDescription,
		array $templateTypes,
		bool $isFunction,
	): array
	{
		$nameScope = $phpDoc->getNullableNameScope();
		$resolveName = static function (string $name) use ($nameScope): string {
			if ($nameScope === null) {
				return $name;
			}

			return $nameScope->resolveStringName($name);
		};

		$errors = [];
		$className = $scopeDescription;

		$importedAliases = [];

		foreach ($phpDoc->getTypeAliasImportTags() as $typeAliasImportTag) {
			$aliasName = $typeAliasImportTag->getImportedAs() ?? $typeAliasImportTag->getImportedAlias();
			$importedAlias = $typeAliasImportTag->getImportedAlias();
			$importedFromClassName = $typeAliasImportTag->getImportedFrom();

			if (!$this->reflectionProvider->hasClass($importedFromClassName)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Cannot import type alias %s: class %s does not exist.', $importedAlias, $importedFromClassName))
					->identifier('class.notFound')
					->build();
				continue;
			}

			$importedFromReflection = $this->reflectionProvider->getClass($importedFromClassName);
			$typeAliases = $importedFromReflection->getTypeAliases();

			if (!array_key_exists($importedAlias, $typeAliases)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Cannot import type alias %s: type alias does not exist in %s.', $importedAlias, $importedFromClassName))
					->identifier('typeAlias.notFound')
					->build();
				continue;
			}

			$resolvedName = $resolveName($aliasName);
			if ($this->reflectionProvider->hasClass($resolveName($aliasName))) {
				$classReflection = $this->reflectionProvider->getClass($resolvedName);
				$classLikeDescription = 'a class';
				if ($classReflection->isInterface()) {
					$classLikeDescription = 'an interface';
				} elseif ($classReflection->isTrait()) {
					$classLikeDescription = 'a trait';
				} elseif ($classReflection->isEnum()) {
					$classLikeDescription = 'an enum';
				}
				$errors[] = RuleErrorBuilder::message(sprintf('Type alias %s already exists as %s in scope of %s.', $aliasName, $classLikeDescription, $className))
					->identifier('typeAlias.duplicate')
					->build();
				continue;
			}

			if ($this->isGlobalTypeAlias($aliasName)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Type alias %s already exists as a global type alias.', $aliasName))->identifier('typeAlias.duplicate')->build();
				continue;
			}

			$importedAs = $typeAliasImportTag->getImportedAs();
			if ($importedAs !== null && !$this->isAliasNameValid($importedAs, $nameScope)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Imported type alias %s has an invalid name: %s.', $importedAlias, $importedAs))->identifier('typeAlias.invalidName')->build();
				continue;
			}

			$importedAliases[] = $aliasName;

			if ($isFunction && array_key_exists($aliasName, $templateTypes)) {
				$errors[] = $this->shadowsTemplateError($aliasName, $templateOwnerDescription, $templateTypes[$aliasName]);
			}

			if (!$this->reportTemplateInImportedTypeAlias || ($isFunction && $importedFromReflection->getName() === $nameScope?->getClassName())) {
				continue;
			}

			$importedTemplateTypes = [];
			$importedType = $typeAliases[$importedAlias]->resolve($this->typeNodeResolver);
			// a type with no template refers to none of the class it is imported from
			if (!$importedType->hasTemplateOrLateResolvableType()) {
				continue;
			}
			TypeTraverser::map($importedType, static function (Type $type, callable $traverse) use ($importedFromReflection, &$importedTemplateTypes): Type {
				if (
					$type instanceof TemplateType
					&& $type->getScope()->getFunctionName() === null
					&& $type->getScope()->getClassName() === $importedFromReflection->getName()
				) {
					$importedTemplateTypes[$type->getName()] = $type;
				}

				return $traverse($type);
			});

			foreach ($importedTemplateTypes as $templateType) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Imported type alias %s refers to template type %s of %s, which resolves to its bound %s in %s.',
					$aliasName,
					$templateType->getName(),
					$importedFromReflection->getDisplayName(),
					$templateType->getBound()->describe(VerbosityLevel::typeOnly()),
					$className,
				))->identifier('typeAlias.importedTemplateType')->build();
			}
		}

		foreach ($phpDoc->getTypeAliasTags() as $typeAliasTag) {
			$aliasName = $typeAliasTag->getAliasName();

			if (in_array($aliasName, $importedAliases, true)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Type alias %s overwrites an imported type alias of the same name.', $aliasName))->identifier('typeAlias.duplicate')->build();
				continue;
			}

			$resolvedName = $resolveName($aliasName);
			if ($this->reflectionProvider->hasClass($resolvedName)) {
				$classReflection = $this->reflectionProvider->getClass($resolvedName);
				$classLikeDescription = 'a class';
				if ($classReflection->isInterface()) {
					$classLikeDescription = 'an interface';
				} elseif ($classReflection->isTrait()) {
					$classLikeDescription = 'a trait';
				} elseif ($classReflection->isEnum()) {
					$classLikeDescription = 'an enum';
				}
				$errors[] = RuleErrorBuilder::message(sprintf('Type alias %s already exists as %s in scope of %s.', $aliasName, $classLikeDescription, $className))->identifier('typeAlias.duplicate')->build();
				continue;
			}

			if ($this->isGlobalTypeAlias($aliasName)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Type alias %s already exists as a global type alias.', $aliasName))->identifier('typeAlias.duplicate')->build();
				continue;
			}

			if (!$this->isAliasNameValid($aliasName, $nameScope)) {
				$errors[] = RuleErrorBuilder::message(sprintf('Type alias has an invalid name: %s.', $aliasName))
					->identifier('typeAlias.invalidName')
					->build();
				continue;
			}

			if ($isFunction && array_key_exists($aliasName, $templateTypes)) {
				$errors[] = $this->shadowsTemplateError($aliasName, $templateOwnerDescription, $templateTypes[$aliasName]);
			}

			// the alias's own parameter wins in its body, like a method's template over the class's
			$typeAlias = $typeAliasTag->getTypeAlias();
			foreach ($typeAlias->getTemplateNames() as $templateName) {
				if (!array_key_exists($templateName, $templateTypes)) {
					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'PHPDoc tag @phpstan-type %s template %s shadows @template %s for %s.',
					$typeAlias->describe(),
					$templateName,
					$templateTypes[$templateName]->describe(VerbosityLevel::typeOnly()),
					$templateOwnerDescription,
				))->identifier('typeAlias.shadowTemplate')->build();
			}

			$resolvedType = $typeAlias->resolve($this->typeNodeResolver);
			if ($this->hasErrorType($resolvedType, $aliasName, $errors)) {
				continue;
			}

			if (!$this->checkMissingTypehints) {
				continue;
			}

			foreach ($this->missingTypehintCheck->getIterableTypesWithMissingValueTypehint($resolvedType) as $iterableTypeDescription) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'%s has type alias %s with no value type specified in %s.',
					$ownerDescription,
					$aliasName,
					$iterableTypeDescription,
				))
					->tip(MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP)
					->identifier('missingType.iterableValue')
					->build();
			}

			foreach ($this->missingTypehintCheck->getNonGenericObjectTypesWithGenericClass($resolvedType) as [$name, $genericTypeNames]) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'%s has type alias %s with generic %s but does not specify its types: %s',
					$ownerDescription,
					$aliasName,
					$name,
					$genericTypeNames,
				))
					->identifier('missingType.generics')
					->build();
			}

			foreach ($this->missingTypehintCheck->getCallablesWithMissingSignature($resolvedType) as $callableType) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'%s has type alias %s with no signature specified for %s.',
					$ownerDescription,
					$aliasName,
					$callableType->describe(VerbosityLevel::typeOnly()),
				))->identifier('missingType.callable')->build();
			}
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function checkInTraitUseContext(
		Scope $scope,
		ClassReflection $reflection,
		ClassReflection $implementingClassReflection,
		ClassLike $node,
	): array
	{
		if ($reflection->getNativeReflection()->getName() === $implementingClassReflection->getName()) {
			$phpDoc = $reflection->getResolvedPhpDoc();
		} else {
			$phpDoc = $reflection->getTraitContextResolvedPhpDoc($implementingClassReflection);
		}
		if ($phpDoc === null) {
			return [];
		}

		return $this->checkTypeAliasTagTypes($scope, $phpDoc->getTypeAliasTags(), $node);
	}

	/**
	 * @param array<TypeAliasTag> $typeAliasTags
	 * @return list<IdentifierRuleError>
	 */
	private function checkTypeAliasTagTypes(Scope $scope, array $typeAliasTags, Node $node): array
	{
		$errors = [];

		foreach ($typeAliasTags as $typeAliasTag) {
			$aliasName = $typeAliasTag->getAliasName();
			$resolvedType = $typeAliasTag->getTypeAlias()->resolve($this->typeNodeResolver);
			$throwawayErrors = [];
			if ($this->hasErrorType($resolvedType, $aliasName, $throwawayErrors)) {
				continue;
			}
			foreach ($resolvedType->getReferencedClasses() as $class) {
				if (!$this->reflectionProvider->hasClass($class)) {
					$errorBuilder = RuleErrorBuilder::message(sprintf('Type alias %s contains unknown class %s.', $aliasName, $class))
						->identifier('class.notFound');

					if ($this->discoveringSymbolsTip) {
						$errorBuilder->discoveringSymbolsTip();
					}

					$errors[] = $errorBuilder->build();
				} elseif ($this->reflectionProvider->getClass($class)->isTrait()) {
					$errors[] = RuleErrorBuilder::message(sprintf('Type alias %s contains invalid type %s.', $aliasName, $class))
						->identifier('typeAlias.trait')
						->build();
				} else {
					$errors = array_merge(
						$errors,
						$this->classCheck->checkClassNames($scope, [
							new ClassNameNodePair($class, $node),
						], ClassNameUsageLocation::from(ClassNameUsageLocation::TYPE_ALIAS, [
							'typeAliasName' => $aliasName,
						]), $this->checkClassCaseSensitivity),
					);
				}
			}

			$unresolvableType = $this->unresolvableTypeHelper->getUnresolvableType($resolvedType);
			if ($unresolvableType !== null) {
				$errorBuilder = RuleErrorBuilder::message(sprintf('Type alias %s contains unresolvable type.', $aliasName))
					->identifier('typeAlias.unresolvableType');
				foreach ($unresolvableType->reasons as $reason) {
					$errorBuilder->addTip($reason);
				}
				$errors[] = $errorBuilder->build();
			}

			$escapedTypeAlias = SprintfHelper::escapeFormatString($aliasName);
			$errors = array_merge($errors, $this->genericObjectTypeCheck->check(
				$resolvedType,
				sprintf(
					'Type alias %s contains generic type %%s but %%s %%s is not generic.',
					$escapedTypeAlias,
				),
				sprintf(
					'Generic type %%s in type alias %s does not specify all template types of %%s %%s: %%s',
					$escapedTypeAlias,
				),
				sprintf(
					'Generic type %%s in type alias %s specifies %%d template types, but %%s %%s supports only %%d: %%s',
					$escapedTypeAlias,
				),
				sprintf(
					'Type %%s in generic type %%s in type alias %s is not subtype of template type %%s of %%s %%s.',
					$escapedTypeAlias,
				),
				sprintf(
					'Call-site variance of %%s in generic type %%s in type alias %s is in conflict with %%s template type %%s of %%s %%s.',
					$escapedTypeAlias,
				),
				sprintf(
					'Call-site variance of %%s in generic type %%s in type alias %s is redundant, template type %%s of %%s %%s has the same variance.',
					$escapedTypeAlias,
				),
			));
		}

		return $errors;
	}

	private function shadowsTemplateError(string $aliasName, string $ownerDescription, Type $templateType): IdentifierRuleError
	{
		$templateDescription = $templateType instanceof TemplateType ? $templateType->getScope()->describe() : $ownerDescription;

		return RuleErrorBuilder::message(sprintf(
			'Type alias %s of %s shadows @template %s of %s.',
			$aliasName,
			$ownerDescription,
			$aliasName,
			$templateDescription,
		))->identifier('typeAlias.shadowTemplate')->build();
	}

	private function isAliasNameValid(string $aliasName, ?NameScope $nameScope): bool
	{
		if ($nameScope === null) {
			return true;
		}

		$aliasNameResolvedType = $this->typeNodeResolver->resolve(new IdentifierTypeNode($aliasName), $nameScope->bypassTypeAliases());
		return ($aliasNameResolvedType->isObject()->yes() && !in_array($aliasName, ['self', 'parent'], true))
			|| $aliasNameResolvedType instanceof TemplateType; // aliases take precedence over type parameters, this is reported by other rules using TemplateTypeCheck
	}

	/**
	 * @param list<IdentifierRuleError> $errors
	 * @param-out list<IdentifierRuleError> $errors
	 */
	private function hasErrorType(Type $type, string $aliasName, array &$errors): bool
	{
		$foundError = false;
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$errors, &$foundError, $aliasName): Type {
			if ($foundError) {
				return $type;
			}

			if ($type instanceof CircularTypeAliasErrorType) {
				$errors[] = RuleErrorBuilder::message(sprintf('Circular definition detected in type alias %s.', $aliasName))
					->identifier('typeAlias.circular')
					->build();
				$foundError = true;
				return $type;
			}

			if ($type instanceof ErrorType) {
				$errorBuilder = RuleErrorBuilder::message(sprintf('Invalid type definition detected in type alias %s.', $aliasName))
					->identifier('typeAlias.invalidType');
				$reason = $type->getReason();
				if ($reason !== null) {
					$errorBuilder->tip($reason);
				}
				$errors[] = $errorBuilder->build();
				$foundError = true;
				return $type;
			}

			return $traverse($type);
		});

		return $foundError;
	}

	private function isGlobalTypeAlias(string $aliasName): bool
	{
		foreach (array_keys($this->globalTypeAliases) as $key) {
			// the key of a generic alias declares its parameters too, like `Foo<T>`
			if (trim(explode('<', $key, 2)[0]) === $aliasName) {
				return true;
			}
		}

		return false;
	}

}
