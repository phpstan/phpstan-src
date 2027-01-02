<?php // lint >= 8.4

declare(strict_types = 1);

namespace OverwrittenPropertyWritesHooks;

class Foo
{

	private int $plain = 0;

	private int $setHook = 0 {
		set {
			echo $this->plain;
			$this->setHook = $value;
		}
	}

	private int $getHook {
		get => $this->plain;
	}

	public function hookedProperty(): void
	{
		$this->setHook = 1;
		$this->setHook = 2;
	}

	public function setHookReads(): void
	{
		$this->plain = 1;
		$this->setHook = 1;
		$this->plain = 2;
	}

	public function getHookReads(): int
	{
		$this->plain = 1;
		$x = $this->getHook;
		$this->plain = 2;

		return $x;
	}

	public function noHook(): void
	{
		$this->plain = 1;
		$this->plain = 2;
	}

}
