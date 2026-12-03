<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\ShouldNotHappenException;

/**
 * @phpstan-import-type Plan from TooWideReturnTypeFixer
 * @phpstan-import-type MemberError from TooWideTypeCheck
 *
 * Not registered as a collector, the data is emitted with OverridableMemberHelper::emitDeclaration().
 *
 * @implements Collector<never, array{kind: string, class: string, member: string, slot: int, file: string|null, fileDescription: string|null, line: int, used: list<int>, errors: list<MemberError>, usedMembersTip: string|null, memberDescriptions: list<string>, ownOnly: bool, fix: array{plan: Plan, nativeUsed: list<int>, startPos: int, endPos: int}|null}>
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
