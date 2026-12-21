<?php declare(strict_types = 1);

/*
 * instructions: 684.1M
 * cycles: 849.6M
 * memory: 2.240MiB
 */

namespace BenchInstanceofListAppendsInLoop;

/**
 * A list appended to in mutually exclusive branches of a loop body is an exact
 * union of a shape per combination of the appends; without a cap on the shapes
 * a union keeps, every pass of the loop joined a growing union.
 */
abstract class Claim
{

}

final class ClaimA extends Claim
{

}

final class ClaimB extends Claim
{

}

final class ClaimC extends Claim
{

}

final class ClaimD extends Claim
{

}

final class ClaimE extends Claim
{

}

final class ClaimF extends Claim
{

}

final class ClaimG extends Claim
{

}

final class Checker
{

	/**
	 * @param list<Claim> $claims
	 */
	public function check(array $claims, bool $a, bool $b, bool $c, bool $d, bool $e, bool $f, bool $g): void
	{
		$marked = [];
		foreach ($claims as $claim) {
			if ($claim instanceof ClaimA && $a) {
				$marked[] = $claim;
			}
			if ($claim instanceof ClaimB && $b) {
				$marked[] = $claim;
			}
			if ($claim instanceof ClaimC && $c) {
				$marked[] = $claim;
			}
			if ($claim instanceof ClaimD && $d) {
				$marked[] = $claim;
			}
			if ($claim instanceof ClaimE && $e) {
				$marked[] = $claim;
			}
			if ($claim instanceof ClaimF && $f) {
				$marked[] = $claim;
			}
			if ($claim instanceof ClaimG && $g) {
				$marked[] = $claim;
			}
		}
		foreach ($marked as $claim) {
			$this->drop($claim);
		}
	}

	private function drop(Claim $claim): void
	{
	}

}
