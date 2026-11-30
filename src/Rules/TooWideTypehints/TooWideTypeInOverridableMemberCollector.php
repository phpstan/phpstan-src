<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\ShouldNotHappenException;

/**
 * Not registered as a collector, the data is emitted with OverridableMemberHelper::emitDeclaration().
 *
 * @implements Collector<never, array{kind: string, class: string, member: string, slot: int, file: string|null, fileDescription: string|null, line: int, used: list<int>, errors: list<array{string, string, string|null}>, usedMembersTip: string|null, memberDescriptions: list<string>}>
 */
final class TooWideTypeInOverridableMemberCollector implements Collector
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
