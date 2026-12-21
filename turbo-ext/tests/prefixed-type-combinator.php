<?php declare(strict_types = 1);

/**
 * The native classes call the PHP classes of the type algebra that are not
 * ported yet (StringRefinement, ArrayAlgebra, IntersectionAlgebra,
 * ClassStringAlgebra), which name the Type classes they build and tell
 * apart. Under the prefixed activation the native classes are
 * PHPStanTurbo\*, which those PHP bodies do not know, so this declares a
 * copy of each over the prefixed names:
 * PHPStanTurbo\<ShortName>, every reference to a shadowed class rewritten
 * to the native class's prefixed name. The class map routes the native
 * code's references to these classes to the copies, so a native Type graph
 * is combined by an algebra of its own classes, as in production.
 *
 * @param array<string, array{turboClass: string}> $manifest
 * @param array<string, string> $classMap
 * @return array<string, string> the class map routing the copied classes to the copies
 */
return static function (array $manifest, array $classMap): array {
	$root = dirname(__DIR__, 2);
	$copies = [
		'PHPStan\\Type\\StringRefinement' => $root . '/src/Type/StringRefinement.php',
		'PHPStan\\Type\\ArrayAlgebra' => $root . '/src/Type/ArrayAlgebra.php',
		'PHPStan\\Type\\IntersectionAlgebra' => $root . '/src/Type/IntersectionAlgebra.php',
		'PHPStan\\Type\\ClassStringAlgebra' => $root . '/src/Type/ClassStringAlgebra.php',
		'PHPStan\\Type\\Combinator\\UnionRule' => $root . '/src/Type/Combinator/UnionRule.php',
		'PHPStan\\Type\\Combinator\\RemoveRule' => $root . '/src/Type/Combinator/RemoveRule.php',
		'PHPStan\\Type\\Combinator\\UnionRemoveRule' => $root . '/src/Type/Combinator/UnionRemoveRule.php',
		'PHPStan\\Type\\Combinator\\IntersectRule' => $root . '/src/Type/Combinator/IntersectRule.php',
		'PHPStan\\Type\\Combinator\\WideningStep' => $root . '/src/Type/Combinator/WideningStep.php',
	];
	// every class-map key naming a copied class names its copy
	$routed = static function () use ($copies, $classMap): array {
		foreach ($classMap as $key => $class) {
			if (!isset($copies[$class])) {
				continue;
			}
			$classMap[$key] = 'PHPStanTurbo\\' . substr($class, strrpos($class, '\\') + 1);
		}
		return $classMap;
	};
	if (class_exists('PHPStanTurbo\\StringRefinement', false)) {
		return $routed();
	}

	$prefixed = static function (string $class) use ($manifest, $copies): ?string {
		if (isset($manifest[$class])) {
			return $manifest[$class]['turboClass'];
		}
		if (isset($copies[$class])) {
			return 'PHPStanTurbo\\' . substr($class, strrpos($class, '\\') + 1);
		}
		return null;
	};

	foreach ($copies as $phpClass => $file) {
		$namespace = substr($phpClass, 0, strrpos($phpClass, '\\'));
		$imported = [];
		$names = [];
		$code = '';
		$tokens = token_get_all(file_get_contents($file));
		foreach ($tokens as $i => $token) {
			if (!is_array($token)) {
				$code .= $token;
				continue;
			}
			[$id, $text] = $token;
			if ($id === T_NAME_QUALIFIED && ($tokens[$i - 2][0] ?? null) === T_NAMESPACE) {
				// namespace PHPStan\Type; - the copy lives next to the native classes
				$code .= 'PHPStanTurbo';
				continue;
			}
			if ($id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) {
				$class = ltrim($text, '\\');
				$target = $prefixed($class);
				if ($target !== null) {
					$imported[substr($class, strrpos($class, '\\') + 1)] = true;
					$code .= ($id === T_NAME_FULLY_QUALIFIED ? '\\' : '') . $target;
					continue;
				}
				$imported[substr($class, strrpos($class, '\\') + 1)] = true;
			}
			if ($id === T_STRING) {
				$names[$text] = true;
			}
			$code .= $text;
		}

		// a class of the original namespace named without a use statement
		// resolved there; in the copy it names the prefixed class when
		// shadowed, else it is imported from where it lives
		$uses = '';
		foreach (array_keys($names) as $name) {
			$class = $namespace . '\\' . $name;
			if (isset($imported[$name]) || $prefixed($class) !== null) {
				continue;
			}
			if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
				continue;
			}
			$uses .= "use {$class};\n";
		}
		$code = preg_replace('~^namespace PHPStanTurbo;\n~m', "namespace PHPStanTurbo;\n\n" . $uses, $code, 1);

		$copyFile = sys_get_temp_dir() . '/phpstan-turbo-prefixed-' . getmypid() . '-' . substr($phpClass, strrpos($phpClass, '\\') + 1) . '.php';
		file_put_contents($copyFile, $code);
		require $copyFile;
		unlink($copyFile);
	}

	return $routed();
};
