<?php

namespace DeadCatchUnionReceiver;

class Documented
{

	/** @throws \RuntimeException */
	public function m(): void
	{
		throw new \RuntimeException();
	}

	/** @throws \RuntimeException */
	public static function sm(): void
	{
		throw new \RuntimeException();
	}

	/** @throws \RuntimeException */
	public function __toString(): string
	{
		throw new \RuntimeException();
	}

}

class Undocumented
{

	public function m(): void
	{
		throw new \LogicException();
	}

	public static function sm(): void
	{
		throw new \LogicException();
	}

	public function __toString(): string
	{
		throw new \LogicException();
	}

}

class ThrowsNothing
{

	/** @throws void */
	public function m(): void
	{
	}

}

/**
 * @param Documented|Undocumented $documentedOrUndocumented
 * @param ThrowsNothing|Undocumented $nothingOrUndocumented
 * @param Documented|ThrowsNothing $documentedOrNothing
 */
function doFoo(object $documentedOrUndocumented, object $nothingOrUndocumented, object $documentedOrNothing): void
{
	try {
		$documentedOrUndocumented->m();
	} catch (\LogicException $e) {

	}

	try {
		$documentedOrUndocumented::sm();
	} catch (\LogicException $e) {

	}

	try {
		echo (string) $documentedOrUndocumented;
	} catch (\LogicException $e) {

	}

	try {
		$nothingOrUndocumented->m();
	} catch (\LogicException $e) {

	}

	try {
		$documentedOrNothing->m();
	} catch (\LogicException $e) {

	}
}
