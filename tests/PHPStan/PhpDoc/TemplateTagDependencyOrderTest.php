<?php declare(strict_types = 1);

namespace PHPStan\PhpDoc;

use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function array_flip;
use function array_merge;
use function implode;

class TemplateTagDependencyOrderTest extends PHPStanTestCase
{

	/**
	 * @return iterable<string, array{list<string>, list<list<string>>}>
	 */
	public static function dataOrder(): iterable
	{
		yield 'in declaration order' => [['A', 'B of A', 'C of B'], [['A'], ['B'], ['C']]];
		yield 'reversed' => [['D of C', 'C of B', 'B of A', 'A of int'], [['A'], ['B'], ['C'], ['D']]];
		yield 'mixed' => [['B of A', 'A of C', 'C of int', 'D of B|null'], [['C'], ['A'], ['B'], ['D']]];
		yield 'inside a generic type' => [['B of list<A>', 'A of int'], [['A'], ['B']]];
		yield 'independent tags keep declaration order' => [['Y of int', 'X'], [['Y'], ['X']]];
		yield 'default referring back' => [['T', 'U = T'], [['T'], ['U']]];
		yield 'default referring forward' => [['T = U', 'U = int'], [['U'], ['T']]];
		yield 'self-referencing bound' => [['T of Comparable<T>'], [['T']]];
	}

	/**
	 * @param list<string> $tags
	 * @param list<list<string>> $expected
	 */
	#[DataProvider('dataOrder')]
	public function testOrder(array $tags, array $expected): void
	{
		$this->assertSame($expected, TemplateTagDependencyOrder::order($this->parse($tags)));
	}

	public function testDiamondRespectsEveryDependency(): void
	{
		$order = array_merge(...TemplateTagDependencyOrder::order($this->parse(['D of B&C', 'C of A', 'B of A', 'A of object'])));
		$position = array_flip($order);

		$this->assertCount(4, $order);
		$this->assertLessThan($position['B'], $position['A']);
		$this->assertLessThan($position['C'], $position['A']);
		$this->assertLessThan($position['D'], $position['B']);
		$this->assertLessThan($position['D'], $position['C']);
	}

	/**
	 * Tags that refer to each other only through generic types (F-bounds) form one group,
	 * resolved together; inside it a tag comes after the tags its bound mentions bare.
	 *
	 * @return iterable<string, array{list<string>, list<list<string>>}>
	 */
	public static function dataOrderInsideGroup(): iterable
	{
		yield 'bare reference first' => [['T of U', 'U of list<T>'], [['U', 'T']]];
		yield 'bare reference last' => [['U of list<T>', 'T of U'], [['U', 'T']]];
		yield 'group after its dependency' => [['T of U', 'U of list<T>|V', 'V of int'], [['V'], ['U', 'T']]];
	}

	/**
	 * @param list<string> $tags
	 * @param list<list<string>> $expected
	 */
	#[DataProvider('dataOrderInsideGroup')]
	public function testOrderInsideGroup(array $tags, array $expected): void
	{
		$this->assertSame($expected, TemplateTagDependencyOrder::order($this->parse($tags)));
	}

	/**
	 * @param list<string> $tags
	 * @return array<non-empty-string, TemplateTagValueNode>
	 */
	private function parse(array $tags): array
	{
		$phpDoc = self::getContainer()->getByType(PhpDocStringResolver::class)->resolve(
			"/**\n * @template " . implode("\n * @template ", $tags) . "\n */",
		);

		$nodes = [];
		foreach ($phpDoc->getTemplateTagValues() as $node) {
			$nodes[$node->name] = $node;
		}

		return $nodes;
	}

}
