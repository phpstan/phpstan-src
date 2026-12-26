<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\New_;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\NodeCallbackInvoker;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\SprintfHelper;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Api\ApiRuleHelper;
use PHPStan\ShouldNotHappenException;
use function array_key_exists;
use function count;
use function sprintf;
use function strtolower;

#[AutowiredService]
final class AttributesCheck
{

	public const IS_ATTRIBUTE = 'isAttribute';

	private ?int $flagsContext = null;

	/** @var array<string, int|null> class name => flags, in $flagsContext */
	private array $flags = [];

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		private FunctionCallParametersCheck $functionCallParametersCheck,
		private ClassNameCheck $classCheck,
		private ApiRuleHelper $apiRuleHelper,
		#[AutowiredParameter]
		private bool $deprecationRulesInstalled,
	)
	{
	}

	/**
	 * @param AttributeGroup[] $attrGroups
	 * @param int-mask-of<Attribute::TARGET_*> $requiredTarget
	 * @return list<IdentifierRuleError>
	 */
	public function check(
		Scope&NodeCallbackInvoker&CollectedDataEmitter $scope,
		array $attrGroups,
		int $requiredTarget,
		string $targetName,
	): array
	{
		$errors = [];
		$alreadyPresent = [];
		foreach ($attrGroups as $attrGroup) {
			foreach ($attrGroup->attrs as $attribute) {
				$name = $attribute->name->toString();
				if (!$this->reflectionProvider->hasClass($name)) {
					$errors[] = RuleErrorBuilder::message(sprintf('Attribute class %s does not exist.', $name))
						->line($attribute->getStartLine())
						->identifier('attribute.notFound')
						->build();
					continue;
				}

				$attributeClass = $this->reflectionProvider->getClass($name);
				$flags = $this->findFlags($attributeClass);
				if ($flags === null) {
					$errors[] = RuleErrorBuilder::message(sprintf('%s %s is not an Attribute class.', $attributeClass->getClassTypeDescription(), $attributeClass->getDisplayName()))
						->identifier('attribute.notAttribute')
						->line($attribute->getStartLine())
						->build();
					continue;
				}

				if (
					$this->apiRuleHelper->isPhpStanCode($scope, $attributeClass->getName(), $attributeClass->getFileName())
					&& !$this->isApi($attributeClass)
				) {
					$errors[] = RuleErrorBuilder::message(sprintf(
						'Using attribute %s is not covered by backward compatibility promise. The attribute might change in a minor PHPStan version.',
						$attributeClass->getDisplayName(),
					))->identifier('phpstanApi.attribute')->tip(sprintf(
						"If you think it should be covered by backward compatibility promise, open a discussion:\n   %s\n\n   See also:\n   https://phpstan.org/developing-extensions/backward-compatibility-promise",
						'https://github.com/phpstan/phpstan/discussions',
					))->line($attribute->getStartLine())->build();
				}

				if ($attributeClass->isAbstract()) {
					$errors[] = RuleErrorBuilder::message(sprintf('Attribute class %s is abstract.', $name))
						->identifier('attribute.abstract')
						->line($attribute->getStartLine())
						->build();
				}

				foreach ($this->classCheck->checkClassNames($scope, [new ClassNameNodePair($name, $attribute->name)], ClassNameUsageLocation::from(ClassNameUsageLocation::ATTRIBUTE)) as $caseSensitivityError) {
					$errors[] = $caseSensitivityError;
				}

				if (($flags & $requiredTarget) === 0) {
					$errors[] = RuleErrorBuilder::message(sprintf('Attribute class %s does not have the %s target.', $name, $targetName))
						->identifier('attribute.target')
						->line($attribute->getStartLine())
						->build();
				}

				if (($flags & Attribute::IS_REPEATABLE) === 0) {
					$loweredName = strtolower($name);
					if (array_key_exists($loweredName, $alreadyPresent)) {
						$errors[] = RuleErrorBuilder::message(sprintf('Attribute class %s is not repeatable but is already present above the %s.', $name, $targetName))
							->identifier('attribute.nonRepeatable')
							->line($attribute->getStartLine())
							->build();
					}

					$alreadyPresent[$loweredName] = true;
				}

				if ($this->deprecationRulesInstalled && $attributeClass->isDeprecated() && !$this->isInDeprecatedScope($scope)) {
					if ($attributeClass->getDeprecatedDescription() !== null) {
						$deprecatedError = sprintf('Attribute class %s is deprecated: %s', $name, $attributeClass->getDeprecatedDescription());
					} else {
						$deprecatedError = sprintf('Attribute class %s is deprecated.', $name);
					}
					$errors[] = RuleErrorBuilder::message($deprecatedError)
						->identifier('attribute.deprecated')
						->line($attribute->getStartLine())
						->build();
				}

				if (!$attributeClass->hasConstructor()) {
					if (count($attribute->args) > 0) {
						$errors[] = RuleErrorBuilder::message(sprintf('Attribute class %s does not have a constructor and must be instantiated without any parameters.', $name))
							->identifier('attribute.noConstructor')
							->line($attribute->getStartLine())
							->build();
					}
					continue;
				}

				$attributeConstructor = $attributeClass->getConstructor();
				if (!$attributeConstructor->isPublic()) {
					$errors[] = RuleErrorBuilder::message(sprintf('Constructor of attribute class %s is not public.', $name))
						->identifier('attribute.constructorNotPublic')
						->line($attribute->getStartLine())
						->build();
				}

				$attributeClassName = SprintfHelper::escapeFormatString($attributeClass->getDisplayName());

				$nodeAttributes = $attribute->getAttributes();
				$nodeAttributes[self::IS_ATTRIBUTE] = true;

				$parameterErrors = $this->functionCallParametersCheck->check(
					ParametersAcceptorSelector::selectFromArgs(
						$scope,
						$attribute->args,
						$attributeConstructor->getVariants(),
						$attributeConstructor->getNamedArgumentsVariants(),
					),
					$scope,
					$attributeConstructor->getDeclaringClass()->isBuiltin(),
					new New_($attribute->name, $attribute->args, $nodeAttributes),
					'attribute',
					$attributeConstructor->acceptsNamedArguments(),
					'Attribute class ' . $attributeClassName . ' constructor invoked with %d parameter, %d required.',
					'Attribute class ' . $attributeClassName . ' constructor invoked with %d parameters, %d required.',
					'Attribute class ' . $attributeClassName . ' constructor invoked with %d parameter, at least %d required.',
					'Attribute class ' . $attributeClassName . ' constructor invoked with %d parameters, at least %d required.',
					'Attribute class ' . $attributeClassName . ' constructor invoked with %d parameter, %d-%d required.',
					'Attribute class ' . $attributeClassName . ' constructor invoked with %d parameters, %d-%d required.',
					'%s of attribute class ' . $attributeClassName . ' constructor expects %s, %s given.',
					'', // constructor does not have a return type
					'%s of attribute class ' . $attributeClassName . ' constructor is passed by reference, so it expects variables only',
					'Unable to resolve the template type %s in instantiation of attribute class ' . $attributeClassName,
					'Missing parameter $%s in call to ' . $attributeClassName . ' constructor.',
					'Unknown parameter $%s in call to ' . $attributeClassName . ' constructor.',
					'Return type of call to ' . $attributeClassName . ' constructor contains unresolvable type.',
					'%s of attribute class ' . $attributeClassName . ' constructor contains unresolvable type.',
					'Attribute class ' . $attributeClassName . ' constructor invoked with %s, but it\'s not allowed because of @no-named-arguments.',
					'Constant %s is not allowed for %s of attribute class ' . $attributeClassName . ' constructor.',
					'Constants %s cannot be combined for %s of attribute class ' . $attributeClassName . ' constructor.',
					'Combining constants with | is not allowed for %s of attribute class ' . $attributeClassName . ' constructor.',
					null,
					null,
				);

				foreach ($parameterErrors as $error) {
					$errors[] = $error;
				}
			}
		}

		return $errors;
	}

	/**
	 * Null when the class is not an attribute. The flags come from evaluating a constant expression,
	 * so they are remembered - within a context only, for the files of the constants to be recorded
	 * as dependencies of every file which uses the attribute.
	 */
	private function findFlags(ClassReflection $attributeClass): ?int
	{
		$context = ValueDependencyCollector::getContext();
		if ($this->flagsContext !== $context) {
			$this->flagsContext = $context;
			$this->flags = [];
		}

		$className = $attributeClass->getName();
		if (array_key_exists($className, $this->flags)) {
			return $this->flags[$className];
		}

		try {
			$flags = $attributeClass->getAttributeClassFlags();
		} catch (ShouldNotHappenException $e) {
			if ($attributeClass->isAttributeClass()) {
				throw $e;
			}

			$flags = null;
		}

		return $this->flags[$className] = $flags;
	}

	private function isInDeprecatedScope(Scope $scope): bool
	{
		$class = $scope->getClassReflection();
		if ($class !== null && $class->isDeprecated()) {
			return true;
		}

		$trait = $scope->getTraitReflection();
		if ($trait !== null && $trait->isDeprecated()) {
			return true;
		}

		$function = $scope->getFunction();
		return $function !== null && $function->isDeprecated()->yes();
	}

	private function isApi(ClassReflection $attributeClass): bool
	{
		$phpDoc = $attributeClass->getResolvedPhpDoc();
		if ($phpDoc === null) {
			return false;
		}

		foreach ($phpDoc->getPhpDocNodes() as $phpDocNode) {
			if (count($phpDocNode->getTagsByName('@api')) > 0) {
				return true;
			}
		}

		return false;
	}

}
