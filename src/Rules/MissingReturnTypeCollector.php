<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\ShouldNotHappenException;

/**
 * What MissingReturnTypeFixRule needs to know about a method to fix missing return types that depend on other methods:
 * a method that can be overridden in a closed project, whose return type has to be covariant with the overriding methods,
 * and a method of a trait, whose return type has to cover what it returns in all the classes using the trait.
 *
 * - key: see MissingReturnTypeFixer::getKey()
 * - traitMethod: the key of the method in the trait it comes from, a method of a trait has a record in each class using it
 * - class: the class the PHPDoc types are resolved in
 * - overrides: keys of the methods with a body the method overrides
 * - overridable: whether methods in other classes can override the method
 * - returnInfo: what the function returns, see MissingReturnTypeFixer, null when it is not known or the method has no body
 * - parentReturnType, parentNativeReturnType: the return types of the methods it overrides, see MissingReturnTypeFixer::findParentReturnTypes(),
 *   false when they cannot be passed in collected data
 * - nativeReturnType: the declared native return type, false when it cannot be passed in collected data
 * - fixedNatively: whether the error of the method declares its native return type with a fix of its own
 * - errors: the errors of a missing return type MissingReturnTypeFixRule reports with the fix
 * - file, startPos, endPos: where the function node is, the fix finds it there
 * - fileDescription: the file the errors are reported in, with the class using the trait the method comes from
 *
 * Not registered as a collector, the data is emitted by the rules for missing return types.
 *
 * @implements Collector<never, array{key: string, traitMethod: string|null, class: string|null, overrides: list<string>, overridable: bool, returnInfo: array{values: string, void: bool, returnsValue: bool}|null, parentReturnType: string|false|null, parentNativeReturnType: string|false|null, nativeReturnType: string|false|null, fixedNatively: bool, errors: list<array{string, 'missingType.return'|'missingType.iterableValue', string|null}>, file: string, fileDescription: string, line: int, startPos: int, endPos: int}>
 */
final class MissingReturnTypeCollector implements Collector
{

	public function getNodeType(): string
	{
		throw new ShouldNotHappenException();
	}

	public function processNode(Node $node, Scope $scope)
	{
		throw new ShouldNotHappenException();
	}

}
