<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\ShouldNotHappenException;

/**
 * Not registered as a collector, the data is emitted with PrivateMemberInTraitHelper::emitUsage().
 *
 * @phpstan-import-type MemberUsage from PrivateMemberInTraitHelper
 *
 * @implements Collector<never, array{class: string, kind: PrivateMemberInTraitHelper::KIND_*, members: array<string, MemberUsage>}>
 */
final class PrivateMemberInTraitUsageCollector implements Collector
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
