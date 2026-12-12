<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use Closure;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeScope;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;

class NameScopeTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{Closure(NameScope): NameScope}>
	 */
	public static function dataWithersKeepTypeAliasClassName(): iterable
	{
		$templateTypeScope = TemplateTypeScope::createWithMethod('NameScopeTest\UsesTrait', 'doFoo');
		$map = new TemplateTypeMap([
			'U' => TemplateTypeFactory::create($templateTypeScope, 'U', null, TemplateTypeVariance::createInvariant()),
		]);

		yield 'withTemplateTypeMap' => [static fn (NameScope $nameScope): NameScope => $nameScope->withTemplateTypeMap($map, [])];
		yield 'withoutNamespaceAndUses' => [static fn (NameScope $nameScope): NameScope => $nameScope->withoutNamespaceAndUses()];
		yield 'withClassName' => [static fn (NameScope $nameScope): NameScope => $nameScope->withClassName('NameScopeTest\OtherClass')];
		yield 'unsetTemplateType' => [static fn (NameScope $nameScope): NameScope => $nameScope->unsetTemplateType('T')];
		yield 'bypassTypeAliases' => [static fn (NameScope $nameScope): NameScope => $nameScope->bypassTypeAliases()];
	}

	/**
	 * @param Closure(NameScope): NameScope $wither
	 */
	#[DataProvider('dataWithersKeepTypeAliasClassName')]
	public function testWithersKeepTypeAliasClassName(Closure $wither): void
	{
		$templateTypeScope = TemplateTypeScope::createWithMethod('NameScopeTest\UsesTrait', 'doFoo');
		$nameScope = new NameScope(
			'NameScopeTest',
			[],
			'NameScopeTest\UsesTrait',
			'doFoo',
			new TemplateTypeMap([
				'T' => TemplateTypeFactory::create($templateTypeScope, 'T', null, TemplateTypeVariance::createInvariant()),
			]),
			typeAliasClassName: 'NameScopeTest\WithAlias',
		);

		$this->assertSame('NameScopeTest\WithAlias', $wither($nameScope)->getClassNameForTypeAlias());
	}

}
