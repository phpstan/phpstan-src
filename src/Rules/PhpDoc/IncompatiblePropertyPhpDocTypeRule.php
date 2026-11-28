<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Internal\SprintfHelper;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Rules\Generics\CallableCircularTemplateCheck;
use PHPStan\Rules\Generics\GenericObjectTypeCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ClassConstantAccessType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\VerbosityLevel;
use function array_merge;
use function sprintf;

/**
 * @implements Rule<ClassPropertyNode>
 */
#[RegisteredRule(level: 2)]
#[ValidatesStubFiles]
final class IncompatiblePropertyPhpDocTypeRule implements Rule
{

	public function __construct(
		private GenericObjectTypeCheck $genericObjectTypeCheck,
		private UnresolvableTypeHelper $unresolvableTypeHelper,
		private CallableCircularTemplateCheck $callableCircularTemplateCheck,
		private NestedTemplateTypeRuleHelper $nestedTemplateTypeRuleHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return ClassPropertyNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$phpDocType = $node->getPhpDocType();
		if ($phpDocType === null) {
			return [];
		}

		$propertyName = $node->getName();

		$description = 'PHPDoc tag @var';
		if ($node->isPromoted()) {
			$description = 'PHPDoc type';
		}

		$classReflection = $node->getClassReflection();

		$messages = [];
		$unresolvableType = $this->unresolvableTypeHelper->getUnresolvableType($phpDocType);
		if ($unresolvableType !== null) {
			$errorBuilder = RuleErrorBuilder::message(sprintf(
				'%s for property %s::$%s contains unresolvable type.',
				$description,
				$classReflection->getDisplayName(),
				$propertyName,
			))->identifier('property.unresolvableType');
			foreach ($unresolvableType->reasons as $reason) {
				$errorBuilder->addTip($reason);
			}
			$messages[] = $errorBuilder->build();
		}

		$nativeType = $node->getNativeType();
		// static::FOO_* or T::* - which constants it stands for is known only for the class of the
		// object, so it cannot be compared with the native type here
		$isDeferred = $phpDocType instanceof ClassConstantAccessType && !$phpDocType->isResolvable();
		if ($nativeType !== null && !$isDeferred) {
			$isSuperType = $nativeType->isSuperTypeOf($phpDocType);
			if ($isSuperType->no()) {
				$messages[] = RuleErrorBuilder::message(sprintf(
					'%s for property %s::$%s with type %s is incompatible with native type %s.',
					$description,
					$classReflection->getDisplayName(),
					$propertyName,
					$phpDocType->describe(VerbosityLevel::typeOnly()),
					$nativeType->describe(VerbosityLevel::typeOnly()),
				))->identifier('property.phpDocType')->build();

			} elseif ($isSuperType->maybe()) {
				$errorBuilder = RuleErrorBuilder::message(sprintf(
					'%s for property %s::$%s with type %s is not subtype of native type %s.',
					$description,
					$classReflection->getDisplayName(),
					$propertyName,
					$phpDocType->describe(VerbosityLevel::typeOnly()),
					$nativeType->describe(VerbosityLevel::typeOnly()),
				))->identifier('property.phpDocType');

				if ($phpDocType instanceof TemplateType) {
					$errorBuilder->tip(sprintf('Write @template %s of %s to fix this.', $phpDocType->getName(), $nativeType->describe(VerbosityLevel::typeOnly())));
				}

				$messages[] = $errorBuilder->build();
			}
		}

		$className = SprintfHelper::escapeFormatString($classReflection->getDisplayName());
		$escapedPropertyName = SprintfHelper::escapeFormatString($propertyName);

		if ($node->isPromoted() === false) {
			$messages = array_merge($messages, $this->nestedTemplateTypeRuleHelper->check(
				$node,
				$scope,
				'@var',
				$phpDocType,
				null,
				[],
				$classReflection,
			));
		} else {
			$messages = array_merge($messages, $this->callableCircularTemplateCheck->check(
				$phpDocType,
				sprintf('%s for property %s::$%s', $description, $classReflection->getDisplayName(), $propertyName),
			));
		}

		$messages = array_merge($messages, $this->genericObjectTypeCheck->check(
			$phpDocType,
			sprintf(
				'%s for property %s::$%s contains generic type %%s but %%s %%s is not generic.',
				$description,
				$className,
				$escapedPropertyName,
			),
			sprintf(
				'Generic type %%s in %s for property %s::$%s does not specify all template types of %%s %%s: %%s',
				$description,
				$className,
				$escapedPropertyName,
			),
			sprintf(
				'Generic type %%s in %s for property %s::$%s specifies %%d template types, but %%s %%s supports only %%d: %%s',
				$description,
				$className,
				$escapedPropertyName,
			),
			sprintf(
				'Type %%s in generic type %%s in %s for property %s::$%s is not subtype of template type %%s of %%s %%s.',
				$description,
				$className,
				$escapedPropertyName,
			),
			sprintf(
				'Call-site variance of %%s in generic type %%s in %s for property %s::$%s is in conflict with %%s template type %%s of %%s %%s.',
				$description,
				$className,
				$escapedPropertyName,
			),
			sprintf(
				'Call-site variance of %%s in generic type %%s in %s for property %s::$%s is redundant, template type %%s of %%s %%s has the same variance.',
				$description,
				$className,
				$escapedPropertyName,
			),
		));

		return $messages;
	}

}
