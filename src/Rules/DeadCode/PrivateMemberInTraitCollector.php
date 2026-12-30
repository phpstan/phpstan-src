<?php declare(strict_types = 1);

namespace PHPStan\Rules\DeadCode;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\CollectorWithPaths;
use PHPStan\DependencyInjection\RegisteredCollector;
use PHPStan\Node\InTraitNode;
use PHPStan\Reflection\ClassReflection;
use function is_string;
use function sprintf;

/**
 * Collects the private members of a trait once for each class using the trait.
 *
 * @phpstan-type PrivateMember array{kind: PrivateMemberInTraitHelper::KIND_*, name: string, description: string, line: int, readable: bool, writable: bool}
 *
 * @implements CollectorWithPaths<InTraitNode, array{trait: string, file: string, class: string, members: non-empty-list<PrivateMember>}>
 */
#[RegisteredCollector(level: 4)]
final class PrivateMemberInTraitCollector implements CollectorWithPaths
{

	public function __construct(private PrivateMemberInTraitHelper $helper)
	{
	}

	public function getNodeType(): string
	{
		return InTraitNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope)
	{
		if (!$this->helper->isClosedProject()) {
			return null;
		}

		$classReflection = $node->getImplementingClassReflection();
		$this->helper->emitAdaptedMethods($scope, $classReflection, $node->getOriginalNode());

		$traitReflection = $node->getTraitReflection();
		$file = $traitReflection->getFileName();
		if ($file === null) {
			return null;
		}

		$traitName = $traitReflection->getDisplayName();
		$members = [];
		foreach ($node->getOriginalNode()->stmts as $stmt) {
			if ($stmt instanceof Node\Stmt\ClassConst && $stmt->isPrivate()) {
				foreach ($stmt->consts as $const) {
					$name = $const->name->toString();
					$members[] = $this->createMember(PrivateMemberInTraitHelper::KIND_CONSTANT, $name, sprintf('Constant %s::%s', $traitName, $name), $const);
				}
			} elseif ($stmt instanceof Node\Stmt\Property && $stmt->isPrivate()) {
				foreach ($stmt->props as $prop) {
					$members[] = $this->createProperty($traitReflection, $prop->name->toString(), $stmt->isStatic(), $prop);
				}
			} elseif ($stmt instanceof Node\Stmt\ClassMethod) {
				if ($stmt->isPrivate() && !$stmt->isAbstract()) {
					$members[] = $this->createMember(
						PrivateMemberInTraitHelper::KIND_METHOD,
						$stmt->name->toLowerString(),
						sprintf('%s %s::%s()', $stmt->isStatic() ? 'Static method' : 'Method', $traitName, $stmt->name->toString()),
						$stmt,
					);
				}
				foreach ($stmt->params as $param) {
					if (!$param->isPrivate() || !$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
						continue;
					}
					if (!$traitReflection->hasNativeProperty($param->var->name)) {
						// promoted outside of the constructor
						continue;
					}

					$members[] = $this->createProperty($traitReflection, $param->var->name, false, $param);
				}
			}
		}

		if ($members === []) {
			return null;
		}

		return [
			'trait' => $traitReflection->getName(),
			'file' => $file,
			'class' => $classReflection->getName(),
			'members' => $members,
		];
	}

	/**
	 * @param PrivateMemberInTraitHelper::KIND_* $kind
	 * @return PrivateMember
	 */
	private function createMember(string $kind, string $name, string $description, Node $node, bool $readable = true, bool $writable = true): array
	{
		return [
			'kind' => $kind,
			'name' => $name,
			'description' => $description,
			'line' => $node->getStartLine(),
			'readable' => $readable,
			'writable' => $writable,
		];
	}

	/**
	 * @return PrivateMember
	 */
	private function createProperty(ClassReflection $traitReflection, string $name, bool $isStatic, Node $node): array
	{
		$property = $traitReflection->getNativeProperty($name);

		return $this->createMember(
			PrivateMemberInTraitHelper::KIND_PROPERTY,
			$name,
			sprintf('%s %s::$%s', $isStatic ? 'Static property' : 'Property', $traitReflection->getDisplayName(), $name),
			$node,
			$property->isReadable(),
			$property->isWritable(),
		);
	}

	/**
	 * @param array{trait: string, file: string, class: string, members: non-empty-list<PrivateMember>} $data
	 * @param callable(string): string $transformPath
	 * @return array{trait: string, file: string, class: string, members: non-empty-list<PrivateMember>}
	 */
	public static function transformCollectedDataPaths($data, callable $transformPath)
	{
		$data['file'] = $transformPath($data['file']);

		return $data;
	}

}
