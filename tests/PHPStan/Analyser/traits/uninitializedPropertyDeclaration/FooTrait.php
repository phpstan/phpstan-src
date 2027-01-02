<?php // lint >= 8.1

namespace TraitsUninitializedPropertyDeclaration;

trait FooTrait
{

	private readonly int $ignored; // @phpstan-ignore property.uninitializedReadonly

	private readonly int $native;

	/** @readonly */
	private int $phpDoc;

	private int $plain;

	private readonly int $assignedTwice;

	/** @readonly */
	private int $phpDocAssignedTwice;

	public function __construct()
	{
		$this->assignedTwice = 1;
		$this->assignedTwice = 2;
		$this->phpDocAssignedTwice = 1;
		$this->phpDocAssignedTwice = 2;
	}

	public function sum(): int
	{
		return $this->ignored + $this->native + $this->phpDoc + $this->plain + $this->assignedTwice + $this->phpDocAssignedTwice;
	}

}
