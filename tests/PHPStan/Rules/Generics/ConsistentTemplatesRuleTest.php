<?php declare(strict_types = 1);

namespace PHPStan\Rules\Generics;

use PHPStan\Reflection\ConsistentTemplatesHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ConsistentTemplatesRule>
 */
class ConsistentTemplatesRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ConsistentTemplatesRule(new ConsistentTemplatesHelper(), true);
	}

	public function testRule(): void
	{
		$this->analyse([__DIR__ . '/data/consistent-templates.php'], [
			[
				'Bound type int of template type T of class ConsistentTemplates\IntBoundVec is narrower than bound type mixed of template type T of interface ConsistentTemplates\Coll with @phpstan-consistent-templates.',
				27,
			],
			[
				'Class ConsistentTemplates\IntVec declares 0 template types, but interface ConsistentTemplates\Coll with @phpstan-consistent-templates declares 1.',
				35,
			],
			[
				'Class ConsistentTemplates\Dict declares 2 template types, but interface ConsistentTemplates\Coll with @phpstan-consistent-templates declares 1.',
				45,
			],
			[
				'Class ConsistentTemplates\Wrapped does not pass its template types to interface ConsistentTemplates\Coll with @phpstan-consistent-templates in the order it declares them.',
				54,
			],
			[
				'Bound type object of template type T of class ConsistentTemplates\ObjVec is narrower than bound type mixed of template type T of class ConsistentTemplates\Vec with @phpstan-consistent-templates from interface ConsistentTemplates\Coll.',
				72,
			],
			[
				'Class ConsistentTemplates\Flipped does not pass its template types to interface ConsistentTemplates\Pair with @phpstan-consistent-templates in the order it declares them.',
				110,
			],
			[
				'Class ConsistentTemplates\PsalmIntVec declares 0 template types, but interface ConsistentTemplates\PsalmColl with @phpstan-consistent-templates declares 1.',
				137,
			],
			[
				'Interface ConsistentTemplates\IntSequence declares 0 template types, but interface ConsistentTemplates\Coll with @phpstan-consistent-templates declares 1.',
				154,
			],
			[
				'Class ConsistentTemplates\NoTag does not pass its template types to interface ConsistentTemplates\Sequence with @phpstan-consistent-templates from interface ConsistentTemplates\Coll in the order it declares them.',
				162,
			],
		]);
	}

}
