<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PHPStan\Rules\Methods\CallMethodsRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\CompositeRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<CompositeRule>
 */
class ClassTemplateTypeRuleWithStubTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		$container = self::getContainer();

		// MethodTagTemplateTypeRule resolves the PHPDoc of the class before its stub is loaded
		// @phpstan-ignore argument.type
		return new CompositeRule([
			$container->getByType(MethodTagTemplateTypeRule::class),
			$container->getByType(ClassTemplateTypeRule::class),
			$container->getByType(CallMethodsRule::class),
		]);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/class-template-stub.php'], [
			[
				"Parameter #1 \$key of method ClassTemplateStub\Query<string>::bind() expects 'select'|'where', 'bad' given.",
				42,
			],
			[
				'Parameter #1 $value of method ClassTemplateStub\Tree<array<Node>|string>::add() expects array<Node>|string, int given.',
				43,
			],
		]);
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/class-template-stub.neon',
		];
	}

}
