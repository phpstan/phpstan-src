<?php

// intl can be left out of a PHP build, so this fallback can be the class that runs
if (!class_exists('Collator', false)) {
	class Collator
	{

		public function __construct(string $locale)
		{
		}

		public function compareIgnoringCase(string $a, string $b): int
		{
			return strcasecmp($a, $b);
		}

	}
}
