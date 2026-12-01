<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\ShouldNotHappenException;

/**
 * Not registered as a collector, the data is emitted with OverridableMemberHelper::emitUsage().
 *
 * @implements Collector<never, array{kind: string, class: string, member: string, slot: int, used: list<int>, declared: array{list<int>, list<int>, int}|null}>
 */
final class TypeUsedInOverridingMemberCollector implements Collector
{

	public function getNodeType(): string
	{
		throw new ShouldNotHappenException();
	}

	public function processNode(Node $node, Scope $scope)
	{
		throw new ShouldNotHappenException();
	}

}
