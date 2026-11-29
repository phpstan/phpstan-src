<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ConditionalType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function count;
use function sprintf;
use function substr;
use function ucfirst;

#[AutowiredService]
final class ConditionalReturnTypeRuleHelper
{

	public function __construct(
		#[AutowiredParameter(ref: '%featureToggles.checkConditionalParameterTypes%')]
		private bool $checkConditionalParameterTypes = false,
	)
	{
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	public function check(ExtendedParametersAcceptor $acceptor): array
	{
		/** @var list<array{ConditionalType|ConditionalTypeForParameter, string|null, string|null}> $conditionalTypes the type, the PHPDoc tag it is in, and the name of the parameter whose type it is */
		$conditionalTypes = [];
		$parametersByName = [];
		foreach ($acceptor->getParameters() as $parameter) {
			$this->collectConditionalTypes($parameter->getType(), '@param', $parameter->getName(), $conditionalTypes);
			if ($parameter->getOutType() !== null) {
				$this->collectConditionalTypes($parameter->getOutType(), '@param-out', $parameter->getName(), $conditionalTypes);
			}
			if ($parameter->getClosureThisType() !== null) {
				$this->collectConditionalTypes($parameter->getClosureThisType(), '@param-closure-this', $parameter->getName(), $conditionalTypes);
			}

			$parametersByName[$parameter->getName()] = $parameter;
		}

		$this->collectConditionalTypes($acceptor->getReturnType(), null, null, $conditionalTypes);

		$errors = [];
		foreach ($conditionalTypes as [$conditionalType, $tagName, $tagParameterName]) {
			$description = $tagName === null || !$this->checkConditionalParameterTypes
				? 'conditional return type'
				: sprintf('conditional type in PHPDoc tag %s for parameter $%s', $tagName, $tagParameterName);
			if ($conditionalType instanceof ConditionalType) {
				$subjectType = $conditionalType->getSubject();
				if ($subjectType instanceof StaticType) {
					continue;
				}
				$templateTypes = [];
				TypeTraverser::map($subjectType, static function (Type $type, callable $traverse) use (&$templateTypes): Type {
					if ($type instanceof TemplateType) {
						$templateTypes[] = $type;
						return $type;
					}

					return $traverse($type);
				});

				if (count($templateTypes) === 0) {
					$errors[] = RuleErrorBuilder::message(sprintf('%s uses subject type %s which is not part of PHPDoc @template tags.', ucfirst($description), $subjectType->describe(VerbosityLevel::typeOnly())))
						->identifier('conditionalType.subjectNotFound')
						->build();
					continue;
				}
			} else {
				$parameterName = substr($conditionalType->getParameterName(), 1);
				if (!array_key_exists($parameterName, $parametersByName)) {
					$errors[] = RuleErrorBuilder::message(sprintf('%s references unknown parameter $%s.', ucfirst($description), $parameterName))
						->identifier('parameter.notFound')
						->build();
					continue;
				}
				$subjectType = $parametersByName[$parameterName]->getType();
			}

			$targetType = $conditionalType->getTarget();
			$isTargetSuperType = $targetType->isSuperTypeOf($subjectType);
			if ($isTargetSuperType->maybe()) {
				continue;
			}

			$verbosity = VerbosityLevel::getRecommendedLevelByType($subjectType, $targetType);

			$errors[] = RuleErrorBuilder::message(sprintf(
				'Condition "%s" in %s is always %s.',
				sprintf('%s %s %s', $subjectType->describe($verbosity), $conditionalType->isNegated() ? 'is not' : 'is', $targetType->describe($verbosity)),
				$description,
				$conditionalType->isNegated()
					? ($isTargetSuperType->yes() ? 'false' : 'true')
					: ($isTargetSuperType->yes() ? 'true' : 'false'),
			))
				->identifier(sprintf('conditionalType.always%s', $conditionalType->isNegated()
					? ($isTargetSuperType->yes() ? 'False' : 'True')
					: ($isTargetSuperType->yes() ? 'True' : 'False')))
				->build();
		}

		return $errors;
	}

	/**
	 * @param list<array{ConditionalType|ConditionalTypeForParameter, string|null, string|null}> $conditionalTypes
	 */
	private function collectConditionalTypes(Type $type, ?string $tagName, ?string $parameterName, array &$conditionalTypes): void
	{
		// conditional types are late-resolvable, so a type without any cannot contain one
		if (!$type->hasTemplateOrLateResolvableType()) {
			return;
		}

		TypeTraverser::map($type, static function (Type $type, callable $traverse) use ($tagName, $parameterName, &$conditionalTypes): Type {
			if ($type instanceof ConditionalType || $type instanceof ConditionalTypeForParameter) {
				$conditionalTypes[] = [$type, $tagName, $parameterName];
			}

			return $traverse($type);
		});
	}

}
