<?php declare(strict_types = 1);

namespace PHPStan\Fixable;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ReindentRule>
 */
class ReindentRuleTest extends RuleTestCase
{

	protected function getRule(): Rule
	{
		return new ReindentRule();
	}

	public function testTabs(): void
	{
		$this->fix(__DIR__ . '/data/reindent-tabs.php', __DIR__ . '/data/reindent-tabs.php.fixed');
	}

	public function testSpaces(): void
	{
		$this->fix(__DIR__ . '/data/reindent-spaces.php', __DIR__ . '/data/reindent-spaces.php.fixed');
	}

}
