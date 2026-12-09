<?php declare(strict_types = 1);

namespace RecursiveTypeAliasesRule;

/**
 * @phpstan-type Selection array<string, true|Selection>
 * @phpstan-type Json null|bool|int|float|string|array<Json>
 * @phpstan-type Even array{next: Odd|null}
 * @phpstan-type Odd array{next: Even}
 * @phpstan-type ItselfOrInt ItselfOrInt|int
 * @phpstan-type Ping Pong
 * @phpstan-type Pong Ping
 * @phpstan-type ThroughUnion int|ThroughUnion2
 * @phpstan-type ThroughUnion2 ThroughUnion|string
 * @phpstan-type IntOrList int|list<IntOrList>
 * @phpstan-type IntOrListOfArrays int|list<array|IntOrListOfArrays>
 */
class Foo
{

}
