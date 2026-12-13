<?php declare(strict_types = 1);

namespace DateTimeInvalidLiteral;

class Foo
{

	public function validDateTime(): void
	{
		try {
			new \DateTime('2026-12-13');
		} catch (\Exception $e) {

		}
	}

	public function invalidDateTime(): void
	{
		try {
			new \DateTime('garbage');
		} catch (\Exception $e) {

		}
	}

	public function validDateTimeZone(): void
	{
		try {
			new \DateTimeZone('Europe/Berlin');
		} catch (\Exception $e) {

		}
	}

	public function invalidDateTimeZone(): void
	{
		try {
			new \DateTimeZone('Nope/Nowhere');
		} catch (\Exception $e) {

		}
	}

}
