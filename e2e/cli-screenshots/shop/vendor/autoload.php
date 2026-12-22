<?php

spl_autoload_register(static function (string $class): void {
	foreach (['App\\' => 'src', 'Rules\\' => 'rules'] as $namespace => $directory) {
		if (strpos($class, $namespace) !== 0) {
			continue;
		}

		$file = __DIR__ . '/../' . $directory . '/' . strtr(substr($class, strlen($namespace)), '\\', '/') . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
});

// pretends that phpstan/extension-installer generated this configuration
if (getenv('SHOP_GENERATED_CONFIG') !== false) {
	require_once __DIR__ . '/phpstan/extension-installer/src/' . getenv('SHOP_GENERATED_CONFIG') . '.php';
}

// a development version is compatible with every extension
if (getenv('SHOP_PHPSTAN_VERSION') !== false) {
	(new ReflectionProperty(\PHPStan\Internal\ComposerHelper::class, 'phpstanVersion'))->setValue(null, getenv('SHOP_PHPSTAN_VERSION'));
}
