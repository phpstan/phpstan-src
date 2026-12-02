<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node\ComplexType;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\UnionType;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Fixable\PhpDoc\PhpDocEditor;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDoc\PhpDocStringResolver;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDocParser\Ast\Node as PhpDocAstNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTagNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ReturnTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Methods\ParentMethodHelper;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ParserNodeTypeToPHPStanType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use function array_diff;
use function array_intersect;
use function array_key_exists;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function strtolower;

/**
 * Fixes the return.unusedType and return.tooWideBool errors of TooWideTypeCheck by removing the members
 * of the return type the function does not return, first from the native type, then from the @return tags.
 * The types are not rewritten otherwise, and bool is changed to true or false only where PHP allows it.
 * Experimental, enabled by the fixMissingReturnTypes feature toggle.
 *
 * The plan of a fix lists for each member of the native type and of each @return tag which members of the checked
 * return type it overlaps, the type TooWideTypeCheck::checkFunctionReturnType() narrows. It is made from the analysed
 * node and can be passed in collected data, the fix is created from it once the members to keep are known.
 *
 * @phpstan-type PlanMember array{overlaps: list<int>, true: int|null, false: int|null, null: bool}
 * @phpstan-type Plan array{native: list<PlanMember>|null, tags: list<list<PlanMember>>}
 */
#[AutowiredService]
final class TooWideReturnTypeFixer
{

	private const RETURN_TAG_NAMES = ['@return', '@phpstan-return', '@psalm-return'];

	public function __construct(
		#[AutowiredParameter(ref: '%featureToggles.fixMissingReturnTypes%')]
		private bool $enabled,
		private PhpDocEditor $phpDocEditor,
		private PhpDocStringResolver $phpDocStringResolver,
		private TypeNodeResolver $typeNodeResolver,
		private FileTypeMapper $fileTypeMapper,
		private ParentMethodHelper $parentMethodHelper,
		private PhpVersion $phpVersion,
	)
	{
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function supportsReturnCovariance(): bool
	{
		return $this->phpVersion->supportsReturnCovariance();
	}

	/**
	 * Whether the function declares a @return tag of its own, a method without one inherits the PHPDoc of its parent.
	 */
	public static function hasOwnReturnTag(ClassMethod|Function_ $node): bool
	{
		$docComment = $node->getDocComment();

		return $docComment !== null && preg_match('~@(?:phpstan-|psalm-)?return\b~i', $docComment->getText()) === 1;
	}

	/**
	 * Before PHP 7.4 the native return type of a method has to be the same as the ones of the methods it overrides.
	 */
	public function canNarrowNativeReturnType(?ClassReflection $classReflection, string $functionName): bool
	{
		if ($classReflection === null || $this->phpVersion->supportsReturnCovariance()) {
			return true;
		}

		foreach ($this->parentMethodHelper->collectParentMethods($functionName, $classReflection) as [$parentMethod]) {
			foreach ($parentMethod->getVariants() as $variant) {
				$nativeReturnType = $variant->getNativeReturnType();
				if (!$nativeReturnType instanceof MixedType || $nativeReturnType->isExplicitMixed()) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether the return types of the methods the method overrides overlap with the type it returns.
	 * A narrowed return type keeps what the method returns, so when they do not overlap,
	 * narrowing the method would make it incompatible with its parents.
	 */
	public function isCompatibleWithParentMethods(ClassReflection $classReflection, string $functionName, Type $returnedType): bool
	{
		foreach ($this->parentMethodHelper->collectParentMethods($functionName, $classReflection) as [$parentMethod]) {
			foreach ($parentMethod->getVariants() as $variant) {
				if (TypeUtils::resolveLateResolvableTypes($variant->getReturnType())->isSuperTypeOf($returnedType)->no()) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param list<Type> $members the members of the checked return type
	 * @param bool $checkedPhpDoc whether the checked return type is the PHPDoc one
	 * @return Plan|null null when the function cannot be fixed, like when its checked PHPDoc type is inherited
	 */
	public function createPlan(
		ClassMethod|Function_ $node,
		array $members,
		bool $checkedPhpDoc,
		bool $narrowsNative,
		?ClassReflection $classReflection,
		string $file,
		string $functionName,
	): ?array
	{
		$native = null;
		if ($narrowsNative && $node->returnType !== null) {
			$native = [];
			foreach (self::getNativeMembers($node->returnType) as $memberNode) {
				$memberType = $memberNode === null ? new NullType() : ParserNodeTypeToPHPStanType::resolve($memberNode, $classReflection);
				$native[] = self::createPlanMember($memberType, $members);
			}
		}

		$tags = [];
		$docComment = $node->getDocComment();
		if ($docComment !== null && self::hasOwnReturnTag($node)) {
			$nameScope = $this->fileTypeMapper->getResolvedPhpDoc(
				$file,
				$classReflection?->getName(),
				null,
				$functionName,
				$docComment->getText(),
			)->getNullableNameScope();
			if ($nameScope === null) {
				return null;
			}

			foreach ($this->findReturnTags($this->phpDocStringResolver->resolve($docComment->getText())) as $tag) {
				$tagMembers = [];
				foreach (self::getPhpDocMembers($tag->type) as $memberNode) {
					$memberType = $memberNode === null ? new NullType() : $this->typeNodeResolver->resolve($memberNode, $nameScope);
					$tagMembers[] = self::createPlanMember($memberType, $members);
				}
				$tags[] = $tagMembers;
			}
		} elseif ($checkedPhpDoc) {
			// the PHPDoc type is inherited, narrowing only the native type would make it wider than the native one
			return null;
		}

		if ($native === null && $tags === []) {
			return null;
		}

		return ['native' => $native, 'tags' => $tags];
	}

	/**
	 * @param Plan $plan
	 * @param list<int> $phpDocKept the members of the checked return type the @return tags keep
	 * @param list<int> $nativeKept the members of the checked return type the native type keeps, a superset of $phpDocKept
	 * @return (callable(ClassMethod|Function_): (ClassMethod|Function_))|null null when nothing changes or the result would be invalid
	 */
	public function createFix(array $plan, array $phpDocKept, array $nativeKept): ?callable
	{
		$changes = false;
		$nativeDecisions = null;
		$nativeOverlaps = null;
		if ($plan['native'] !== null) {
			$nativeDecisions = $this->decide($plan['native'], $nativeKept, $this->phpVersion->supportsTrueFalseNullStandaloneType());
			if ($nativeDecisions === null) {
				return null;
			}
			$changes = self::isChanged($nativeDecisions);
			$nativeOverlaps = self::getKeptOverlaps($plan['native'], $nativeDecisions);
		}

		$tagDecisions = [];
		foreach ($plan['tags'] as $tagMembers) {
			$decisions = $this->decide($tagMembers, $phpDocKept, true);
			if ($decisions === null) {
				return null;
			}

			// the PHPDoc type has to stay a subtype of the native type
			if ($nativeOverlaps !== null && array_diff(self::getKeptOverlaps($tagMembers, $decisions), $nativeOverlaps) !== []) {
				return null;
			}

			$changes = $changes || self::isChanged($decisions);
			$tagDecisions[] = $decisions;
		}

		if (!$changes) {
			return null;
		}

		$phpDocEditor = $this->phpDocEditor;

		return static function (ClassMethod|Function_ $node) use ($nativeDecisions, $tagDecisions, $phpDocEditor): ClassMethod|Function_ {
			if ($nativeDecisions !== null && $node->returnType !== null) {
				$node->returnType = self::narrowNativeType($node->returnType, $nativeDecisions);
			}

			if ($tagDecisions === [] || $node->getDocComment() === null) {
				return $node;
			}

			$phpDocEditor->edit($node, static function (PhpDocAstNode $phpDocNode) use ($tagDecisions): PhpDocAstNode {
				if (!$phpDocNode instanceof PhpDocNode) {
					return $phpDocNode;
				}

				$i = 0;
				foreach ($phpDocNode->children as $child) {
					if (!$child instanceof PhpDocTagNode || !$child->value instanceof ReturnTagValueNode || !self::isReturnTag($child) || !array_key_exists($i, $tagDecisions)) {
						continue;
					}

					$child->value->type = self::narrowPhpDocType($child->value->type, $tagDecisions[$i]);
					$i++;
				}

				return $phpDocNode;
			});

			return $node;
		};
	}

	/**
	 * The fix of an error reported in a CollectedDataNode rule is made on the node at this position, see ReplacingNodeVisitor.
	 */
	public static function createFixedNode(int $startPos, int $endPos): ClassMethod
	{
		return new ClassMethod('fixed', attributes: ['startFilePos' => $startPos, 'endFilePos' => $endPos]);
	}

	/**
	 * @param list<Type> $members
	 * @return PlanMember
	 */
	private static function createPlanMember(Type $memberType, array $members): array
	{
		$overlaps = [];
		$true = null;
		$false = null;
		foreach ($members as $i => $member) {
			if ($memberType->isSuperTypeOf($member)->no()) {
				continue;
			}

			$overlaps[] = $i;
			if ($member->isTrue()->yes()) {
				$true = $i;
			} elseif ($member->isFalse()->yes()) {
				$false = $i;
			}
		}

		$isBool = $memberType->isBoolean()->yes() && !$memberType->isTrue()->yes() && !$memberType->isFalse()->yes();

		return [
			'overlaps' => $overlaps,
			'true' => $isBool && $false !== null ? $true : null,
			'false' => $isBool && $true !== null ? $false : null,
			'null' => $memberType->isNull()->yes(),
		];
	}

	/**
	 * What happens to each member: kept, removed, or changed from bool to true or false.
	 * Null when no member would be left, or only null in a native type.
	 *
	 * @param list<PlanMember> $planMembers
	 * @param list<int> $kept
	 * @return list<'keep'|'remove'|'true'|'false'>|null
	 */
	private function decide(array $planMembers, array $kept, bool $allowsTrueAndFalse): ?array
	{
		$decisions = [];
		$hasNonNull = false;
		foreach ($planMembers as $member) {
			if ($member['true'] !== null && $member['false'] !== null) {
				$keepsTrue = in_array($member['true'], $kept, true);
				$keepsFalse = in_array($member['false'], $kept, true);
				if ($keepsTrue && $keepsFalse) {
					$decision = 'keep';
				} elseif ($keepsTrue || $keepsFalse) {
					$decision = $allowsTrueAndFalse ? ($keepsTrue ? 'true' : 'false') : 'keep';
				} else {
					$decision = 'remove';
				}
			} else {
				$decision = array_intersect($member['overlaps'], $kept) === [] ? 'remove' : 'keep';
			}

			if ($decision !== 'remove' && !$member['null']) {
				$hasNonNull = true;
			}
			$decisions[] = $decision;
		}

		if (!in_array('keep', $decisions, true) && !in_array('true', $decisions, true) && !in_array('false', $decisions, true)) {
			return null;
		}

		if (!$hasNonNull && !$allowsTrueAndFalse) {
			return null;
		}

		return $decisions;
	}

	/**
	 * @param list<'keep'|'remove'|'true'|'false'> $decisions
	 */
	private static function isChanged(array $decisions): bool
	{
		foreach ($decisions as $decision) {
			if ($decision !== 'keep') {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<PlanMember> $planMembers
	 * @param list<'keep'|'remove'|'true'|'false'> $decisions
	 * @return list<int>
	 */
	private static function getKeptOverlaps(array $planMembers, array $decisions): array
	{
		$overlaps = [];
		foreach ($planMembers as $i => $member) {
			$decision = $decisions[$i];
			if ($decision === 'keep') {
				$overlaps[] = $member['overlaps'];
			} elseif ($decision !== 'remove' && $member[$decision] !== null) {
				$overlaps[] = [$member[$decision]];
			}
		}

		return array_values(array_unique(array_merge([], ...$overlaps)));
	}

	/**
	 * The members of a native type, null stands for the null of a nullable type.
	 *
	 * @return list<Identifier|Name|ComplexType|null>
	 */
	private static function getNativeMembers(Identifier|Name|ComplexType $type): array
	{
		if ($type instanceof NullableType) {
			return [$type->type, null];
		}

		if ($type instanceof UnionType) {
			return array_values($type->types);
		}

		return [$type];
	}

	/**
	 * @param list<'keep'|'remove'|'true'|'false'> $decisions
	 */
	private static function narrowNativeType(Identifier|Name|ComplexType $type, array $decisions): Identifier|Name|ComplexType
	{
		$kept = [];
		foreach (self::getNativeMembers($type) as $i => $member) {
			$decision = $decisions[$i];
			if ($decision === 'remove') {
				continue;
			}

			if ($member === null) {
				$kept[] = new Identifier('null');
				continue;
			}

			$kept[] = $decision === 'keep' ? $member : new Identifier($decision);
		}

		if ($type instanceof NullableType && count($kept) === 2 && ($kept[0] instanceof Identifier || $kept[0] instanceof Name)) {
			return new NullableType($kept[0]);
		}

		if (count($kept) === 1) {
			return $kept[0];
		}

		/** @var list<Identifier|Name|IntersectionType> $kept */
		return new UnionType($kept);
	}

	/**
	 * @return list<TypeNode|null>
	 */
	private static function getPhpDocMembers(TypeNode $type): array
	{
		if ($type instanceof NullableTypeNode) {
			return [$type->type, null];
		}

		if ($type instanceof UnionTypeNode) {
			return array_values($type->types);
		}

		return [$type];
	}

	/**
	 * @param list<'keep'|'remove'|'true'|'false'> $decisions
	 */
	private static function narrowPhpDocType(TypeNode $type, array $decisions): TypeNode
	{
		$kept = [];
		foreach (self::getPhpDocMembers($type) as $i => $member) {
			$decision = $decisions[$i];
			if ($decision === 'remove') {
				continue;
			}

			if ($member === null) {
				$kept[] = new IdentifierTypeNode('null');
				continue;
			}

			$kept[] = $decision === 'keep' ? $member : new IdentifierTypeNode($decision);
		}

		if ($type instanceof NullableTypeNode && count($kept) === 2) {
			return new NullableTypeNode($kept[0]);
		}

		if (count($kept) === 1) {
			return $kept[0];
		}

		return new UnionTypeNode($kept);
	}

	/**
	 * @return list<ReturnTagValueNode>
	 */
	private function findReturnTags(PhpDocNode $phpDocNode): array
	{
		$tags = [];
		foreach ($phpDocNode->children as $child) {
			if (!$child instanceof PhpDocTagNode || !$child->value instanceof ReturnTagValueNode || !self::isReturnTag($child)) {
				continue;
			}

			$tags[] = $child->value;
		}

		return $tags;
	}

	private static function isReturnTag(PhpDocTagNode $node): bool
	{
		return in_array(strtolower($node->name), self::RETURN_TAG_NAMES, true);
	}

}
