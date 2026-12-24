<?php declare(strict_types = 1);

namespace PHPStan\Rules\Api;

use PHPStan\Rules\RestrictedUsage\RestrictedStaticMethodUsageRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use function sprintf;

/**
 * @extends RuleTestCase<RestrictedStaticMethodUsageRule>
 */
class ApiMethodUsageExtensionStaticCallTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return self::getContainer()->getByType(RestrictedStaticMethodUsageRule::class);
	}

	public function testRuleInPhpStan(): void
	{
		$this->analyse([__DIR__ . '/data/static-call-in-phpstan.php'], []);
	}

	public function testRuleOutOfPhpStan(): void
	{
		$tip = sprintf(
			"If you think it should be covered by backward compatibility promise, open a discussion:\n   %s\n\n   See also:\n   https://phpstan.org/developing-extensions/backward-compatibility-promise",
			'https://github.com/phpstan/phpstan/discussions',
		);

		$this->analyse([__DIR__ . '/data/static-call-out-of-phpstan.php'], [
			[
				'Calling PHPStan\Command\CommandHelper::begin() is not covered by backward compatibility promise. The method might change in a minor PHPStan version.',
				18,
				$tip,
			],
			[
				'Calling PHPStan\Analyser\VariableFlow::sequence() is not covered by backward compatibility promise. The method might change in a minor PHPStan version.',
				56,
				$tip,
			],
		]);
	}

}
