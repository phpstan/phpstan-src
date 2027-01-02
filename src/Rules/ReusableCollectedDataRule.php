<?php declare(strict_types = 1);

namespace PHPStan\Rules;

/**
 * Marks a rule on CollectedDataNode whose errors can be reused by default. The rule must
 * depend only on the collectors it reads, the only-files flag and explicitly tracked values.
 *
 * @internal
 */
interface ReusableCollectedDataRule
{

}
