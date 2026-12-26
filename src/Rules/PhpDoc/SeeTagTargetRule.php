<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PHPStan\Analyser\NameScope;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\ClassPropertyNode;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Node\InClassNode;
use PHPStan\Node\InFunctionNode;
use PHPStan\Node\VirtualNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\MultipleNodeTypesRule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\FileTypeMapper;
use function explode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function stripos;
use function strlen;
use function strtolower;
use function substr;
use function substr_count;
use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * Reports `@see` and inline `{@see}` PHPDoc references to classes, members,
 * functions and constants that do not exist.
 *
 * Targets follow the PHP-FIG drafts PSR-19 §5.13 (a URI or an FQSEN) and PSR-5
 * (FQSEN notation; a class name is fully qualified or local to the namespace),
 * so names resolve like PHP and PHPDoc types, without a global fallback.
 *
 * Real code also puts file paths and prose after `@see`, so only targets
 * shaped like a symbol are checked. An unqualified bare word is checked only
 * when it is imported, camelCase (`FooBar`, `fooBar`, but not `iPhone`) or
 * contains an underscore, so that `@see below` and `@see Section 3` stay quiet.
 * Code examples are skipped.
 *
 * @implements MultipleNodeTypesRule<Node>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 2),
	if: '%featureToggles.checkSeeTagTargets%',
)]
final class SeeTagTargetRule implements MultipleNodeTypesRule
{

	/** The target may start on the next line of the doc comment, after its leading `*`. */
	private const SEE_TAG_PATTERN = '~(?<![\w@-])@see\s+(?:\*\s+)?(?<target>[^\s{}*]+)~';

	private const CODE_BLOCK_PATTERN = '~```.*?(?:```|$)|<code>.*?(?:</code>|$)~is';

	private const IDENTIFIER = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

	private const SYMBOL_PATTERN = '~^(?<name>\\\\?' . self::IDENTIFIER . '(?:\\\\' . self::IDENTIFIER . ')*)(?:::(?<member>\$?' . self::IDENTIFIER . '))?(?<parens>\(\))?$~';

	private const LANGUAGE_CONSTRUCTS = ['array', 'die', 'echo', 'empty', 'eval', 'exit', 'include', 'include_once', 'isset', 'list', 'print', 'require', 'require_once', 'unset'];

	public function __construct(
		private FileTypeMapper $fileTypeMapper,
		private ReflectionProvider $reflectionProvider,
		#[AutowiredParameter(ref: '%tips.discoveringSymbols%')]
		private bool $discoveringSymbolsTip,
	)
	{
	}

	public function getNodeTypes(): array
	{
		return [
			InClassNode::class,
			InClassMethodNode::class,
			InFunctionNode::class,
			ClassPropertyNode::class,
			Node\Stmt::class,
			Node\PropertyHook::class,
			Node\Expr\Closure::class,
			Node\Expr\ArrowFunction::class,
			Node\Arg::class,
		];
	}

	public function getNodeType(): string
	{
		return Node::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$className = $scope->getClassReflection()?->getName();
		$traitName = $scope->getTraitReflection()?->getName();
		$functionName = null;
		$contextClass = $scope->getClassReflection();

		if ($node instanceof InClassNode) {
			$docComment = $node->getOriginalNode()->getDocComment();
		} elseif ($node instanceof Node\Stmt\Trait_) {
			// visited once, also when no class uses the trait; InTraitNode repeats for each using class
			$docComment = $node->getDocComment();
			if ($docComment === null || !isset($node->namespacedName)) {
				return [];
			}
			$className = $node->namespacedName->toString();
			$traitName = null;
			$contextClass = $this->reflectionProvider->hasClass($className) ? $this->reflectionProvider->getClass($className) : null;
		} elseif ($node instanceof InClassMethodNode) {
			$docComment = $node->getOriginalNode()->getDocComment();
			$functionName = $node->getOriginalNode()->name->toString();
		} elseif ($node instanceof InFunctionNode) {
			$docComment = $node->getOriginalNode()->getDocComment();
			$functionName = $node->getFunctionReflection()->getName();
		} elseif ($node instanceof ClassPropertyNode) {
			// a property that is not promoted is checked on its Property statement
			if (!$node->isPromoted()) {
				return [];
			}
			$docComment = $node->getOriginalNode()->getDocComment();
			$functionName = '__construct';
		} elseif ($node instanceof Node\PropertyHook) {
			$docComment = $node->getDocComment();
			$propertyName = $node->getAttribute('propertyName');
			if ($propertyName !== null) {
				$functionName = sprintf('$%s::%s', $propertyName, $node->name->toString());
			}
		} elseif (
			$node instanceof VirtualNode
			|| $node instanceof Node\Stmt\ClassLike
			|| $node instanceof Node\Stmt\Function_
			|| $node instanceof Node\Stmt\ClassMethod
		) {
			// checked on InClassNode, InFunctionNode and InClassMethodNode
			return [];
		} else {
			$docComment = $node->getDocComment();
			$functionName = $scope->getFunction()?->getName();
		}

		if ($docComment === null) {
			return [];
		}

		$text = $docComment->getText();
		if (!str_contains($text, '@see')) {
			return [];
		}

		$searchedText = $this->blankCodeBlocks($text);
		if (preg_match_all(self::SEE_TAG_PATTERN, $searchedText, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
			return [];
		}

		$nameScope = $this->fileTypeMapper->getResolvedPhpDoc(
			$scope->getFile(),
			$className,
			$traitName,
			$functionName,
			$text,
		)->getNullableNameScope();
		if ($nameScope === null) {
			return [];
		}

		$errors = [];
		foreach ($matches as $match) {
			[$target, $offset] = $match['target'];
			$error = $this->checkTarget(rtrim($target, '.,;'), $nameScope, $scope, $contextClass);
			if ($error === null) {
				continue;
			}

			$errors[] = $error
				->line($this->detectLine($docComment, $offset))
				->build();
		}

		return $errors;
	}

	/** Replaces code examples with spaces, keeping offsets and line breaks. */
	private function blankCodeBlocks(string $text): string
	{
		if (!str_contains($text, '```') && stripos($text, '<code>') === false) {
			return $text;
		}

		return preg_replace_callback(
			self::CODE_BLOCK_PATTERN,
			static fn (array $match): string => preg_replace('~[^\n]~', ' ', $match[0]) ?? $match[0],
			$text,
		) ?? $text;
	}

	/**
	 * @return RuleErrorBuilder<IdentifierRuleError>|null
	 */
	private function checkTarget(string $target, NameScope $nameScope, Scope $scope, ?ClassReflection $contextClass): ?RuleErrorBuilder
	{
		if (preg_match(self::SYMBOL_PATTERN, $target, $parts) !== 1) {
			return null;
		}

		$name = $this->resolveNamespaceKeyword($parts['name'], $nameScope);
		$member = $parts['member'] ?? '';
		$hasParens = ($parts['parens'] ?? '') !== '';

		if ($member !== '') {
			if ($hasParens && str_starts_with($member, '$')) {
				return null;
			}

			return $this->checkMember($name, $member, $hasParens, $nameScope, $contextClass);
		}

		if ($hasParens) {
			return $this->checkFunction($name, $nameScope, $scope, $contextClass);
		}

		return $this->checkBareName($name, $nameScope, $scope, $contextClass);
	}

	/** Turns the `namespace\Foo` relative name into one starting with the current namespace. */
	private function resolveNamespaceKeyword(string $name, NameScope $nameScope): string
	{
		if (stripos($name, 'namespace\\') !== 0) {
			return $name;
		}

		$namespace = $nameScope->getNamespace();
		$relativeName = substr($name, strlen('namespace\\'));

		return '\\' . ($namespace !== null ? $namespace . '\\' . $relativeName : $relativeName);
	}

	/**
	 * @return RuleErrorBuilder<IdentifierRuleError>|null
	 */
	private function checkMember(string $name, string $member, bool $hasParens, NameScope $nameScope, ?ClassReflection $contextClass): ?RuleErrorBuilder
	{
		$lowerName = strtolower($name);
		if (in_array($lowerName, ['self', 'static'], true)) {
			$classReflection = $contextClass;
		} elseif ($lowerName === 'parent') {
			$classReflection = $contextClass?->getParentClass();
		} else {
			$className = $nameScope->resolveStringName($name);
			if (!$this->reflectionProvider->hasClass($className)) {
				return $this->unknownClass($name, $className, $nameScope);
			}
			$classReflection = $this->reflectionProvider->getClass($className);
		}

		if ($classReflection === null) {
			return null;
		}

		$displayName = $classReflection->getDisplayName(false);
		if ($hasParens) {
			if ($classReflection->hasMethod($member)) {
				return null;
			}

			return RuleErrorBuilder::message(sprintf('PHPDoc tag @see references unknown method %s::%s().', $displayName, $member))
				->identifier('seeTag.methodNotFound');
		}

		if (str_starts_with($member, '$')) {
			if ($this->hasProperty($classReflection, substr($member, 1))) {
				return null;
			}

			return RuleErrorBuilder::message(sprintf('PHPDoc tag @see references unknown property %s::%s.', $displayName, $member))
				->identifier('seeTag.propertyNotFound');
		}

		if (strtolower($member) === 'class' || $this->hasMember($classReflection, $member)) {
			return null;
		}

		return RuleErrorBuilder::message(sprintf('PHPDoc tag @see references unknown constant, method or property %s::%s.', $displayName, $member))
			->identifier('seeTag.memberNotFound');
	}

	/**
	 * @return RuleErrorBuilder<IdentifierRuleError>|null
	 */
	private function checkFunction(string $name, NameScope $nameScope, Scope $scope, ?ClassReflection $contextClass): ?RuleErrorBuilder
	{
		$isQualified = str_contains($name, '\\');
		if (!$isQualified) {
			if (in_array(strtolower($name), self::LANGUAGE_CONSTRUCTS, true)) {
				return null;
			}
			if ($contextClass !== null && $contextClass->hasMethod($name)) {
				return null;
			}
		}

		if ($this->functionExists($name, $nameScope, $scope)) {
			return null;
		}

		return RuleErrorBuilder::message(sprintf(
			'PHPDoc tag @see references unknown %s %s().',
			$contextClass !== null && !$isQualified ? 'function or method' : 'function',
			$this->resolveFunctionName($name, $nameScope),
		))->identifier('seeTag.functionNotFound');
	}

	/**
	 * @return RuleErrorBuilder<IdentifierRuleError>|null
	 */
	private function checkBareName(string $name, NameScope $nameScope, Scope $scope, ?ClassReflection $contextClass): ?RuleErrorBuilder
	{
		if (!$this->looksLikeSymbol($name, $nameScope)) {
			return null;
		}

		if (
			$nameScope->hasTypeAlias($name)
			|| $nameScope->resolveTemplateTypeName($name) !== null
			|| $this->reflectionProvider->hasClass($nameScope->resolveStringName($name))
			|| $this->constantExists($name, $nameScope)
			|| $this->functionExists($name, $nameScope, $scope)
		) {
			return null;
		}

		$isQualified = str_contains($name, '\\');
		if (!$isQualified && $contextClass !== null && $this->hasMember($contextClass, $name)) {
			return null;
		}

		if ($isQualified || preg_match('~^[A-Z].*[a-z]~', $name) === 1) {
			$className = $nameScope->resolveStringName($name);
			if ($this->isNamespaceName($className, $nameScope)) {
				return null;
			}

			return $this->unknownClass($name, $className, $nameScope);
		}

		return RuleErrorBuilder::message(sprintf('PHPDoc tag @see references unknown symbol %s.', $name))
			->identifier('seeTag.symbolNotFound');
	}

	/**
	 * @return RuleErrorBuilder<IdentifierRuleError>
	 */
	private function unknownClass(string $writtenName, string $className, NameScope $nameScope): RuleErrorBuilder
	{
		$errorBuilder = RuleErrorBuilder::message(sprintf('PHPDoc tag @see references unknown class %s.', $className))
			->identifier('seeTag.classNotFound');
		if (
			!str_starts_with($writtenName, '\\')
			&& $writtenName !== $className
			&& !$nameScope->hasUseAlias(explode('\\', $writtenName)[0])
			&& $this->reflectionProvider->hasClass($writtenName)
		) {
			return $errorBuilder->tip(sprintf(
				'Did you mean \\%s? A name without a leading backslash resolves against the current namespace.',
				$this->reflectionProvider->getClass($writtenName)->getName(),
			));
		}
		if ($this->discoveringSymbolsTip) {
			$errorBuilder->discoveringSymbolsTip();
		}

		return $errorBuilder;
	}

	private function looksLikeSymbol(string $name, NameScope $nameScope): bool
	{
		if (str_contains($name, '\\') || str_contains($name, '_') || $nameScope->hasUseAlias($name)) {
			return true;
		}

		return preg_match('~[a-z][A-Z]~', $name) === 1 && preg_match('~^[a-z][A-Z]~', $name) !== 1;
	}

	private function functionExists(string $name, NameScope $nameScope, Scope $scope): bool
	{
		$resolvedName = $this->resolveFunctionName($name, $nameScope);
		if ($resolvedName === '') {
			return false;
		}

		return $this->reflectionProvider->hasFunction(
			str_contains($name, '\\') || $nameScope->resolveImportedFunctionName($name) !== null
				? new Node\Name\FullyQualified($resolvedName)
				: new Node\Name($resolvedName),
			$scope,
		);
	}

	/** Resolves a qualified or imported function name; an unqualified one stays as written. */
	private function resolveFunctionName(string $name, NameScope $nameScope): string
	{
		if (str_contains($name, '\\')) {
			return $nameScope->resolveStringName($name);
		}

		return $nameScope->resolveImportedFunctionName($name) ?? $name;
	}

	/**
	 * PSR-5 also lets an FQSEN name a namespace. Without a list of namespaces,
	 * the current one, its parents and the namespaces of imported names count.
	 */
	private function isNamespaceName(string $name, NameScope $nameScope): bool
	{
		$prefix = strtolower($name) . '\\';
		if (str_starts_with(strtolower($nameScope->getNamespace() ?? '') . '\\', $prefix)) {
			return true;
		}

		foreach ($nameScope->getUses() as $usedName) {
			if (str_starts_with(strtolower($usedName), $prefix)) {
				return true;
			}
		}

		return false;
	}

	private function constantExists(string $name, NameScope $nameScope): bool
	{
		foreach ($nameScope->resolveConstantNames($name) as $constantName) {
			if ($constantName === '') {
				continue;
			}
			if ($this->reflectionProvider->hasConstant(new Node\Name\FullyQualified($constantName), null)) {
				return true;
			}
		}

		return false;
	}

	private function hasMember(ClassReflection $classReflection, string $name): bool
	{
		return $classReflection->hasConstant($name)
			|| $classReflection->hasMethod($name)
			|| $this->hasProperty($classReflection, $name);
	}

	private function hasProperty(ClassReflection $classReflection, string $name): bool
	{
		return $classReflection->hasInstanceProperty($name) || $classReflection->hasStaticProperty($name);
	}

	private function detectLine(Doc $docComment, int $offset): int
	{
		return $docComment->getStartLine() + substr_count(substr($docComment->getText(), 0, $offset), "\n");
	}

}
