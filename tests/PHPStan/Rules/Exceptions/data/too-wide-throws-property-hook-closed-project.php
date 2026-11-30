<?php // lint >= 8.4

namespace TooWideThrowsPropertyHookClosedProject;

class ParentClass
{

	public int $a {
		/** @throws \InvalidArgumentException|\DomainException|\RuntimeException */
		get {
			throw new \InvalidArgumentException();
		}
	}

}

class ChildClass extends ParentClass
{

	public int $a {
		/** @throws \DomainException */
		get {
			throw new \DomainException();
		}
	}

}
