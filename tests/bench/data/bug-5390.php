<?php declare(strict_types = 1);

/*
 * instructions: 22.82M
 * cycles: 35.30M
 * memory: 615.8KiB
 */

namespace Bug5390;

/** @mixin B */
class A
{
	/** @var B */
	private $b;

	public function infiniteRecursion() {
		return $this->b->someMethod();
	}
}
/** @mixin A */
class B
{

}
