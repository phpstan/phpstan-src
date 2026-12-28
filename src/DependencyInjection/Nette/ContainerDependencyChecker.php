<?php declare(strict_types = 1);

namespace PHPStan\DependencyInjection\Nette;

use Nette\DI\Attributes\Inject;
use Nette\DI\DependencyChecker;
use Nette\Utils\Reflection;
use Nette\Utils\Type;
use Override;
use PhpParser\Lexer;
use PHPStan\ShouldNotHappenException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionProperty;
use function array_combine;
use function array_fill_keys;
use function array_map;
use function array_merge;
use function array_shift;
use function array_unique;
use function array_values;
use function class_exists;
use function class_implements;
use function class_parents;
use function class_uses;
use function count;
use function end;
use function enum_exists;
use function explode;
use function file_get_contents;
use function function_exists;
use function get_class;
use function get_parent_class;
use function in_array;
use function is_object;
use function is_string;
use function ltrim;
use function md5;
use function rtrim;
use function serialize;
use function strlen;
use function strpos;
use function substr;
use function token_get_all;
use const PHP_VERSION_ID;
use const SORT_REGULAR;
use const T_AS;
use const T_ATTRIBUTE;
use const T_CLASS;
use const T_COMMENT;
use const T_CURLY_OPEN;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_ENUM;
use const T_INTERFACE;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAMESPACE;
use const T_NS_SEPARATOR;
use const T_STRING;
use const T_TRAIT;
use const T_USE;
use const T_WHITESPACE;

/**
 * Exports exactly the same data as the parent, DependencyChecker::isExpired() of Nette
 * reads them. The parent tokenizes the whole file of every class because of the use
 * statements, this tokenizes only what precedes the class.
 */
final class ContainerDependencyChecker extends DependencyChecker
{

	private const IGNORED_TOKENS = [
		T_WHITESPACE => true,
		T_COMMENT => true,
		T_DOC_COMMENT => true,
	];

	/** @var array<string, array<string, string>> class name => use statements, remembered like Reflection::getUseStatements() does */
	private static array $useStatements = [];

	/** @var array<ReflectionClass<covariant object>|ReflectionFunctionAbstract|string> */
	private array $dependencies = [];

	/**
	 * @param mixed[] $deps
	 */
	#[Override]
	public function add(array $deps): self
	{
		$this->dependencies = array_merge($this->dependencies, $deps);

		return $this;
	}

	/**
	 * @return array{int, array<string, int|false>, array<string, int|false>, list<string>, array<string>, string}
	 */
	#[Override]
	public function export(): array
	{
		$files = [];
		$phpFiles = [];
		$classes = [];
		$functions = [];
		foreach ($this->dependencies as $dep) {
			if (is_string($dep)) {
				$files[] = $dep;
			} elseif ($dep instanceof ReflectionClass) {
				$name = $dep->name;
				if (isset($classes[$name])) {
					continue;
				}

				$related = [$name => $name] + class_parents($name) + class_implements($name);
				$queue = $related;
				while (($item = array_shift($queue)) !== null) {
					$traits = class_uses($item);
					if ($traits === false) {
						throw new ShouldNotHappenException();
					}
					foreach ($traits as $trait) {
						if (isset($related[$trait])) {
							continue;
						}

						$related[$trait] = $trait;
						$queue[] = $trait;
					}
					$phpFiles[] = (string) (new ReflectionClass($item))->getFileName();
					$classes[$item] = $item;
				}
			} else {
				$phpFiles[] = (string) $dep->getFileName();
				$functions[] = rtrim(Reflection::toString($dep), '()');
			}
		}

		$classes = array_values($classes);
		$functions = array_unique($functions, SORT_REGULAR);
		$hash = self::calculateHash($classes, $functions);
		$files = @array_map('filemtime', array_combine($files, $files)); // @ - file may not exist
		$phpFiles = @array_map('filemtime', array_combine($phpFiles, $phpFiles)); // @ - file may not exist

		return [self::Version, $files, $phpFiles, $classes, $functions, $hash];
	}

	/**
	 * @param list<class-string> $classes
	 * @param array<string> $functions
	 */
	public static function calculateHash(array $classes, array $functions): string
	{
		$hash = [];
		foreach ($classes as $name) {
			$class = new ReflectionClass($name);
			$hash[] = [
				$name,
				self::getUseStatements($class),
				$class->isAbstract(),
				get_parent_class($name),
				class_implements($name),
				class_uses($name),
			];

			if (function_exists('enum_exists') && enum_exists($name, false)) {
				// the parent compares ReflectionClass of the enum with ReflectionEnum
				// of the member's declaring class, so it never finds any members
				continue;
			}

			foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
				if ($prop->class !== $name) {
					continue;
				}

				$hash[] = [
					$name,
					$prop->name,
					$prop->getDocComment(),
					(string) Type::fromReflection($prop),
					PHP_VERSION_ID >= 80000 ? count($prop->getAttributes(Inject::class)) : null,
				];
			}

			foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				if ($method->class !== $name) {
					continue;
				}

				$hash[] = [
					$name,
					$method->name,
					$method->getDocComment(),
					self::hashParameters($method),
					(string) Type::fromReflection($method),
				];
			}
		}

		$knownClasses = array_fill_keys($classes, true);
		foreach ($functions as $name) {
			$parts = explode('::', $name, 2);
			if (isset($parts[1])) {
				$method = new ReflectionMethod($parts[0], $parts[1]);
				$class = $method->getDeclaringClass();
				if (isset($knownClasses[$class->name])) {
					continue;
				}

				$uses = self::getUseStatements($class);
			} else {
				$method = new ReflectionFunction($name);
				$uses = null;
			}

			$hash[] = [
				$name,
				$uses,
				$method->getDocComment(),
				self::hashParameters($method),
				(string) Type::fromReflection($method),
			];
		}

		return md5(serialize($hash));
	}

	/**
	 * @return list<array{string, string, bool, array{object: class-string}|array{value: mixed}|null}>
	 */
	private static function hashParameters(ReflectionFunctionAbstract $function): array
	{
		$result = [];
		foreach ($function->getParameters() as $parameter) {
			$default = null;
			if ($parameter->isDefaultValueAvailable()) {
				$value = Reflection::getParameterDefaultValue($parameter);
				$default = is_object($value) ? ['object' => get_class($value)] : ['value' => $value];
			}
			$result[] = [
				$parameter->name,
				(string) Type::fromReflection($parameter),
				$parameter->isVariadic(),
				$default,
			];
		}

		return $result;
	}

	/**
	 * @param ReflectionClass<object> $class
	 * @return array<string, string>
	 */
	private static function getUseStatements(ReflectionClass $class): array
	{
		if ($class->isInternal()) {
			return [];
		}

		if (isset(self::$useStatements[$class->name])) {
			return self::$useStatements[$class->name];
		}

		$file = $class->getFileName();
		if ($file === false) {
			throw new ShouldNotHappenException();
		}

		$code = file_get_contents($file);
		if ($code !== false) {
			$length = 0;
			for ($line = (int) $class->getStartLine(); $line > 0; $line--) {
				$newLine = strpos($code, "\n", $length);
				if ($newLine === false) {
					$length = strlen($code);
					break;
				}
				$length = $newLine + 1;
			}

			$uses = self::parseUseStatements(substr($code, 0, $length), $class->name);
			if ($uses !== null) {
				return self::$useStatements[$class->name] = $uses;
			}
		}

		return Reflection::getUseStatements($class);
	}

	/**
	 * Returns null when it is not certain that Reflection::getUseStatements() would say the same.
	 *
	 * @return array<string, string>|null
	 */
	private static function parseUseStatements(string $code, string $forClass): ?array
	{
		// defines the constants of the tokens the running PHP does not have,
		// so they must not be in a constant of this class
		class_exists(Lexer::class);

		$tokens = [];
		foreach (@token_get_all($code) as $token) { // @ - the code can end inside of a comment
			if (is_string($token)) {
				$tokens[] = [$token, $token];
			} elseif (!isset(self::IGNORED_TOKENS[$token[0]])) {
				$tokens[] = $token;
			}
		}
		$tokens[] = [null, ''];

		$namespace = '';
		$uses = [];
		$attributes = false;
		$i = 0;
		while ($tokens[$i][0] !== null) {
			switch ($tokens[$i++][0]) {
				case T_NAMESPACE:
					if ($attributes) {
						// can be also a name in an attribute
						return null;
					}
					$name = self::fetchName($tokens, $i);
					if ($name === '') {
						// the name of a constant, a method or an argument
						return null;
					}
					$namespace = ltrim($name . '\\', '\\');
					$uses = [];
					break;

				case T_ATTRIBUTE:
					$attributes = true;
					break;

				case T_CLASS:
				case T_INTERFACE:
				case T_TRAIT:
				case T_ENUM:
					if ($tokens[$i][0] === T_STRING && $namespace . $tokens[$i][1] === $forClass) {
						return $uses;
					}
					break;

				case T_USE:
					if ($attributes) {
						return null;
					}
					while (($name = self::fetchName($tokens, $i)) !== '') {
						$name = ltrim($name, '\\');
						if ($tokens[$i][0] === '{') {
							$i++;
							while (($suffix = self::fetchName($tokens, $i)) !== '') {
								$uses[self::fetchAlias($tokens, $i, $suffix)] = $name . $suffix;
								if ($tokens[$i][0] !== ',') {
									break;
								}
								$i++;
							}
							if ($tokens[$i][0] !== '}') {
								return null;
							}
							$i++;
						} else {
							$uses[self::fetchAlias($tokens, $i, $name)] = $name;
						}

						if ($tokens[$i][0] !== ',') {
							break;
						}
						$i++;
					}
					break;

				case '{':
				case T_CURLY_OPEN:
				case T_DOLLAR_OPEN_CURLY_BRACES:
					// something else is declared before the class
					return null;
			}
		}

		return null;
	}

	/**
	 * @param list<array{int|string|null, string, 2?: int}> $tokens
	 */
	private static function fetchName(array $tokens, int &$i): string
	{
		$name = '';
		while (in_array($tokens[$i][0], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
			$name .= $tokens[$i++][1];
		}

		return $name;
	}

	/**
	 * @param list<array{int|string|null, string, 2?: int}> $tokens
	 */
	private static function fetchAlias(array $tokens, int &$i, string $name): string
	{
		if ($tokens[$i][0] === T_AS) {
			$alias = $tokens[$i + 1][1];
			$i += 2;

			return $alias;
		}

		$parts = explode('\\', $name);

		return end($parts);
	}

}
