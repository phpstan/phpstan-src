<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16108;

class Settings
{
	public ?string $name = null;
}

class Config
{
	public Settings $settings;

	public function __construct()
	{
		$this->settings = new Settings();
	}
}

class User
{
	public function getConfig(): Config
	{
		return new Config();
	}
}

function test(?User $user): void
{
	$a = $user?->getConfig()->settings->name;
	echo $a;
	$b = $user?->getConfig()->settings->name;
	echo $b;
}
