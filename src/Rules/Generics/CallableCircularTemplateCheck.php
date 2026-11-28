<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\VerbosityLevel;
use function implode;
use function sprintf;

/**
 * Reports templates of generic callable and Closure types inside a PHPDoc type whose
 * bound or default is circular, e.g. `callable<A of B, B of A>(A): B`. Places that run
 * NestedTemplateTypeRuleHelper get this through TemplateTypeCheck already.
 */
#[AutowiredService]
final class CallableCircularTemplateCheck
{

	/**
	 * @param string $location e.g. "PHPDoc tag @var for constant Foo::BAR"
	 * @return list<IdentifierRuleError>
	 */
	public function check(Type $type, string $location): array
	{
		$errors = [];
		TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$errors, $location): Type {
			if (!$type instanceof CallableType && !$type instanceof ClosureType) {
				return $traverse($type);
			}

			$typeDescription = $type->describe(VerbosityLevel::precise());
			foreach ($type->getTemplateTags() as $name => $templateTag) {
				foreach ([
					'bound' => $templateTag->getCircularBoundPath(),
					'default' => $templateTag->getCircularDefaultPath(),
				] as $what => $circularPath) {
					if ($circularPath === null) {
						continue;
					}

					$errors[] = RuleErrorBuilder::message(sprintf(
						'%s template %s of %s has a circular %s: %s.',
						$location,
						$name,
						$typeDescription,
						$what,
						implode(' → ', $circularPath),
					))->identifier($what === 'bound' ? 'generics.circularBound' : 'generics.circularDefault')->build();
				}
			}

			return $traverse($type);
		});

		return $errors;
	}

}
