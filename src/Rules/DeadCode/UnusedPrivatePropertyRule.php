<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredExtensions;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\ExtensionsCollection;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\ClassPropertiesNode;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Node\Property\PropertyRead;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\Php\PhpMethodFromParserNodeReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Properties\ReadWritePropertiesExtension;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ObjectType;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function is_string;
use function lcfirst;
use function sprintf;
use function str_contains;

/**
 * @phpstan-import-type MemberUsage from PrivateMemberInTraitHelper
 *
 * @implements Rule<ClassPropertiesNode>
 */
#[RegisteredRule(level: 4)]
final class UnusedPrivatePropertyRule implements Rule
{

	/**
	 * @param ExtensionsCollection<ReadWritePropertiesExtension> $extensions
	 * @param string[] $alwaysWrittenTags
	 * @param string[] $alwaysReadTags
	 */
	public function __construct(
		#[AutowiredExtensions(of: ReadWritePropertiesExtension::class)]
		private ExtensionsCollection $extensions,
		#[AutowiredParameter(ref: '%propertyAlwaysWrittenTags%')]
		private array $alwaysWrittenTags,
		#[AutowiredParameter(ref: '%propertyAlwaysReadTags%')]
		private array $alwaysReadTags,
		#[AutowiredParameter]
		private bool $checkUninitializedProperties,
		private PrivateMemberInTraitHelper $privateMemberInTraitHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return ClassPropertiesNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		if (!$node->getClass() instanceof Node\Stmt\Class_) {
			return [];
		}
		$classReflection = $node->getClassReflection();
		$classType = new ObjectType($classReflection->getName(), classReflection: $classReflection);
		// A property node declared in a trait only reaches us when NodeScopeResolver traversed
		// that trait's body, which it does for analysed files only. Its presence therefore
		// proves the trait's own usages are visible.
		$propertyNamesDeclaredInTraitBody = [];
		foreach ($node->getProperties() as $property) {
			if (!$property->isDeclaredInTrait()) {
				continue;
			}

			$propertyNamesDeclaredInTraitBody[$property->getName()] = true;
		}

		$properties = [];
		$ownPropertyNames = [];
		$traitPropertyNames = [];
		foreach ($node->getProperties() as $property) {
			if (!$property->isPrivate()) {
				continue;
			}
			if ($property->isDeclaredInTrait() && !$this->privateMemberInTraitHelper->isClosedProject()) {
				continue;
			}
			if (
				!$property->isDeclaredInTrait()
				&& !array_key_exists($property->getName(), $propertyNamesDeclaredInTraitBody)
				&& $this->isRedeclaringPrivateTraitProperty($classReflection, $property->getName())
			) {
				continue;
			}

			$alwaysRead = !$property->isReadable();
			$alwaysWritten = !$property->isWritable();
			if ($property->getPhpDoc() !== null) {
				$text = $property->getPhpDoc();
				foreach ($this->alwaysReadTags as $tag) {
					if (!str_contains($text, $tag)) {
						continue;
					}

					$alwaysRead = true;
					break;
				}

				foreach ($this->alwaysWrittenTags as $tag) {
					if (!str_contains($text, $tag)) {
						continue;
					}

					$alwaysWritten = true;
					break;
				}
			}

			$propertyName = $property->getName();
			if (!$alwaysRead || !$alwaysWritten) {
				if (!$classReflection->hasNativeProperty($propertyName)) {
					continue;
				}

				$propertyReflection = $classReflection->getNativeProperty($propertyName);

				foreach ($this->extensions->getAll() as $extension) {
					if ($alwaysRead && $alwaysWritten) {
						break;
					}
					if (!$alwaysRead && $extension->isAlwaysRead($propertyReflection, $propertyName)) {
						$alwaysRead = true;
					}
					if ($alwaysWritten || !$extension->isAlwaysWritten($propertyReflection, $propertyName)) {
						continue;
					}

					$alwaysWritten = true;
				}
			}

			if ($property->isDeclaredInTrait()) {
				$traitPropertyNames[$propertyName] = true;
				if (array_key_exists($propertyName, $ownPropertyNames)) {
					// the class redeclares the property
					continue;
				}
			} else {
				$ownPropertyNames[$propertyName] = true;
			}

			$read = $alwaysRead;
			$written = $alwaysWritten || $property->getDefault() !== null;
			$properties[$propertyName] = [
				'read' => $read,
				'written' => $written,
				'node' => $property,
				'hasTrueRead' => $alwaysRead,
			];
		}

		foreach ($node->getPropertyUsages() as $usage) {
			$usageScope = $usage->getScope();
			$fetch = $usage->getFetch();
			if ($fetch->name instanceof Node\Identifier) {
				$propertyName = $fetch->name->toString();
				$propertyNames = [$propertyName];
				if (
					$usageScope->getFunction() !== null
					&& $fetch instanceof Node\Expr\PropertyFetch
					&& $fetch->var instanceof Node\Expr\Variable
					&& is_string($fetch->var->name)
					&& $fetch->var->name === 'this'
				) {
					$methodReflection = $usageScope->getFunction();
					if (
						$methodReflection instanceof PhpMethodFromParserNodeReflection
						&& $methodReflection->isPropertyHook()
						&& $methodReflection->getHookedPropertyName() === $propertyName
						&& (
							$methodReflection->getPropertyHookName() === 'set'
							|| $usage instanceof PropertyRead
						)
					) {
						continue;
					}
				}
			} else {
				$propertyNameType = $usageScope->getType($fetch->name);
				$strings = $propertyNameType->getConstantStrings();
				if (count($strings) === 0) {
					// handle subtractions of a dynamic property fetch
					foreach (array_keys($properties) as $propertyName) {
						if ((new ConstantStringType($propertyName))->isSuperTypeOf($propertyNameType)->no()) {
							continue;
						}

						unset($properties[$propertyName]);
					}

					continue;
				}

				$propertyNames = array_map(static fn (ConstantStringType $type): string => $type->getValue(), $strings);
			}

			if ($fetch instanceof Node\Expr\PropertyFetch) {
				$fetchedOnType = $usageScope->getType($fetch->var);
			} else {
				if ($fetch->class instanceof Node\Name) {
					$fetchedOnType = $usageScope->resolveTypeByName($fetch->class);
				} else {
					$fetchedOnType = $usageScope->getType($fetch->class)->getObjectTypeOrClassStringObjectType();
				}
			}

			foreach ($propertyNames as $propertyName) {
				if (!array_key_exists($propertyName, $properties)) {
					continue;
				}

				$propertyNode = $properties[$propertyName]['node'];
				if ($propertyNode->isStatic()) {
					$propertyReflection = $usageScope->getStaticPropertyReflection($fetchedOnType, $propertyName);
				} else {
					$propertyReflection = $usageScope->getInstancePropertyReflection($fetchedOnType, $propertyName);
				}

				if ($propertyReflection === null) {
					if (!$classType->isSuperTypeOf($fetchedOnType)->no()) {
						if ($usage instanceof PropertyRead) {
							$properties[$propertyName]['read'] = true;
							$properties[$propertyName]['hasTrueRead'] = true;
						} else {
							$properties[$propertyName]['written'] = true;
						}
					}
					continue;
				}
				if ($propertyReflection->getDeclaringClass()->getName() !== $classReflection->getName()) {
					if (!$classType->isSuperTypeOf($fetchedOnType)->no()) {
						if ($usage instanceof PropertyRead) {
							$properties[$propertyName]['read'] = true;
							$properties[$propertyName]['hasTrueRead'] = true;
						} else {
							$properties[$propertyName]['written'] = true;
						}
					}
					continue;
				}

				if ($usage instanceof PropertyRead) {
					$properties[$propertyName]['read'] = true;
					if (!$this->isPropertySelfWrite($usageScope, $propertyName, $propertyNode, $classReflection->getName())) {
						$properties[$propertyName]['hasTrueRead'] = true;
					}
				} else {
					$properties[$propertyName]['written'] = true;
					if ($usage->isByReference()) {
						$properties[$propertyName]['read'] = true;
						$properties[$propertyName]['hasTrueRead'] = true;
					}
				}
			}
		}

		foreach ($properties as $propertyName => $data) {
			if (!$data['read'] || $data['hasTrueRead']) {
				continue;
			}
			if (!$data['node']->isPromoted()) {
				continue;
			}
			$properties[$propertyName]['read'] = false;
		}

		[$uninitializedProperties] = $node->getUninitializedProperties($scope, []);

		$errors = [];
		$traitPropertyUsages = [];
		foreach ($properties as $name => $data) {
			$usage = [
				'read' => $data['read'],
				'written' => $data['written'],
				'uninitialized' => $this->checkUninitializedProperties && array_key_exists($name, $uninitializedProperties),
			];
			if (array_key_exists($name, $traitPropertyNames)) {
				$traitPropertyUsages[$name] = $usage;
			}
			if (!array_key_exists($name, $ownPropertyNames)) {
				continue;
			}

			$propertyNode = $data['node'];
			$errorBuilder = self::createErrorBuilder(
				sprintf('%s %s::$%s', $propertyNode->isStatic() ? 'Static property' : 'Property', $classReflection->getDisplayName(), $name),
				$usage,
				$propertyNode->isReadable(),
				$propertyNode->isWritable(),
			);
			if ($errorBuilder === null) {
				continue;
			}

			$errors[] = $errorBuilder->line($propertyNode->getStartLine())->build();
		}

		$this->privateMemberInTraitHelper->emitUsage($scope, $classReflection, PrivateMemberInTraitHelper::KIND_PROPERTY, $traitPropertyUsages);

		return $errors;
	}

	/**
	 * @param MemberUsage $usage
	 * @return RuleErrorBuilder<IdentifierRuleError>|null null when there is nothing to report
	 */
	public static function createErrorBuilder(string $propertyDescription, array $usage, bool $isReadable, bool $isWritable): ?RuleErrorBuilder
	{
		$tip = sprintf('See: %s', 'https://phpstan.org/developing-extensions/always-read-written-properties');
		if (!$usage['read']) {
			if (!$usage['written']) {
				return RuleErrorBuilder::message(sprintf('%s is unused.', $propertyDescription))
					->tip($tip)
					->identifier('property.unused');
			}

			if ($isReadable && !$isWritable) {
				return RuleErrorBuilder::message(sprintf('Readable %s is never read.', lcfirst($propertyDescription)))
					->identifier('property.neverRead');
			}

			return RuleErrorBuilder::message(sprintf('%s is never read, only written.', $propertyDescription))
				->identifier('property.onlyWritten')
				->tip($tip);
		}

		if ($usage['written'] || $usage['uninitialized']) {
			return null;
		}

		if ($isWritable && !$isReadable) {
			return RuleErrorBuilder::message(sprintf('Writable %s is never written.', lcfirst($propertyDescription)))
				->identifier('property.neverWritten');
		}

		return RuleErrorBuilder::message(sprintf('%s is never written, only read.', $propertyDescription))
			->identifier('property.onlyRead')
			->tip($tip);
	}

	/**
	 * A private property redeclared from a used trait is the very property the trait's
	 * own methods read and write. Callers must only rely on this when the trait's body was
	 * not traversed, otherwise those usages are visible and no guessing is needed.
	 */
	private function isRedeclaringPrivateTraitProperty(ClassReflection $classReflection, string $propertyName): bool
	{
		foreach ($classReflection->getTraits() as $trait) {
			if (!$trait->hasNativeProperty($propertyName)) {
				continue;
			}

			if (!$trait->getNativeProperty($propertyName)->isPrivate()) {
				continue;
			}

			return true;
		}

		return false;
	}

	private function isPropertySelfWrite(
		Scope $usageScope,
		string $propertyName,
		ClassPropertyNode $propertyNode,
		string $className,
	): bool
	{
		if (!$propertyNode->isPromoted()) {
			return false;
		}

		$callStack = $usageScope->getFunctionCallStackWithParameters();
		if ($callStack === []) {
			return false;
		}

		$lastCall = $callStack[count($callStack) - 1];
		[$calleeReflection, $parameterReflection] = $lastCall;

		if (!$calleeReflection instanceof MethodReflection) {
			return false;
		}

		if ($calleeReflection->getName() !== '__construct') {
			return false;
		}

		if ($calleeReflection->getDeclaringClass()->getName() !== $className) {
			return false;
		}

		if ($parameterReflection === null) {
			return false;
		}

		return $parameterReflection->getName() === $propertyName;
	}

}
