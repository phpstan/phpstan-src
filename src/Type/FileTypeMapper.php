<?php declare(strict_types = 1);

namespace PHPStan\Type;

use Closure;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PHPStan\Analyser\IntermediaryNameScope;
use PHPStan\Analyser\NameScope;
use PHPStan\Analyser\NamespaceUsesTracker;
use PHPStan\BetterReflection\Util\GetLastDocComment;
use PHPStan\Broker\AnonymousClassNameHelper;
use PHPStan\Cache\Cache;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileContentHasher;
use PHPStan\File\FileHelper;
use PHPStan\Internal\ComposerHelper;
use PHPStan\Internal\LruCache;
use PHPStan\Parser\Parser;
use PHPStan\Parser\PathRoutingParser;
use PHPStan\PhpDoc\NameScopeAlreadyBeingCreatedException;
use PHPStan\PhpDoc\PhpDocNodeResolver;
use PHPStan\PhpDoc\PhpDocStringResolver;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\PhpDoc\Tag\TemplateTag;
use PHPStan\PhpDoc\Tag\TypeAliasImportTag;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTagNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ReflectionProvider\ReflectionProviderProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Generic\TemplateTypeVarianceMap;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_last;
use function array_map;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_file;
use function ltrim;
use function md5;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_starts_with;

#[AutowiredService]
final class FileTypeMapper
{

	private const SKIP_NODE = 1;
	private const POP_TYPE_MAP_STACK = 2;

	/**
	 * Matches every tag the name scope map reads from a PHPDoc: the template tags
	 * and the type alias tags (PhpDocParser matches their names case-sensitively).
	 */
	private const NAME_SCOPE_TAGS_REGEX = '~@(?:(?:phpstan|psalm|phan)-)?(?:template|(?:import-)?type)~';

	/** @var LruCache<array{array<string, IntermediaryNameScope>}> */
	private LruCache $memoryCache;

	private ?PhpDocNode $emptyPhpDocNode = null;

	/** @var array<string, true> */
	private array $inProcess = [];

	/** @var array<string, NameScope> */
	private array $inProcessNameScopes = [];

	/** @var array<string, int> */
	private array $classNameScopesBeingCreated = [];

	/** @var array<string, ResolvedPhpDocBlock> */
	private array $resolvedPhpDocBlockCache = [];

	private int $resolvedPhpDocBlockCacheCount = 0;

	public function __construct(
		private ReflectionProviderProvider $reflectionProviderProvider,
		#[AutowiredParameter(ref: '@defaultAnalysisParser')]
		private Parser $phpParser,
		private PhpDocStringResolver $phpDocStringResolver,
		private PhpDocNodeResolver $phpDocNodeResolver,
		private AnonymousClassNameHelper $anonymousClassNameHelper,
		private FileHelper $fileHelper,
		private Cache $cache,
		private FileContentHasher $fileContentHasher,
		#[AutowiredParameter(ref: '%cache.resolvedPhpDocBlockCacheCountMax%')]
		private int $resolvedPhpDocBlockCacheCountMax,
		#[AutowiredParameter(ref: '%cache.nameScopeMapMemoryCacheCountMax%')]
		int $nameScopeMapMemoryCacheCountMax,
	)
	{
		// 0 kept one entry here rather than meaning "no limit" as it does for the other bounded
		// caches: the eviction loop ran before the insertion, emptying the cache and then putting
		// a single entry back. Preserved rather than normalised - see the PR description.
		$this->memoryCache = new LruCache($nameScopeMapMemoryCacheCountMax === 0 ? 1 : $nameScopeMapMemoryCacheCountMax);
	}

	/** @api */
	public function getResolvedPhpDoc(
		?string $fileName,
		?string $className,
		?string $traitName,
		?string $functionName,
		?string $docComment,
	): ResolvedPhpDocBlock
	{
		if ($className === null && $traitName !== null) {
			throw new ShouldNotHappenException();
		}

		if (in_array($docComment, [null, ''], true)) {
			return ResolvedPhpDocBlock::createEmpty();
		}

		if ($fileName !== null) {
			$fileName = $this->fileHelper->normalizePath($fileName);
		}

		$nameScopeKey = $this->getNameScopeKey($fileName, $className, $traitName, $functionName);
		$phpDocKey = $this->getPhpDocKey($nameScopeKey, $docComment);
		if (isset($this->resolvedPhpDocBlockCache[$phpDocKey])) {
			return $this->resolvedPhpDocBlockCache[$phpDocKey];
		}

		while ($this->resolvedPhpDocBlockCacheCount >= $this->resolvedPhpDocBlockCacheCountMax) {
			$oldestKey = array_key_first($this->resolvedPhpDocBlockCache);
			if ($oldestKey === null) {
				break;
			}
			unset($this->resolvedPhpDocBlockCache[$oldestKey]);
			$this->resolvedPhpDocBlockCacheCount--;
		}

		$this->resolvedPhpDocBlockCacheCount++;

		if ($fileName === null) {
			return $this->resolvedPhpDocBlockCache[$phpDocKey] = $this->createResolvedPhpDocBlock($this->phpDocStringResolver->resolve($docComment), new NameScope(null, []), $docComment, null);
		}

		try {
			$nameScope = $this->getNameScope($fileName, $className, $traitName, $functionName);
		} catch (NameScopeAlreadyBeingCreatedException) {
			return $this->resolvedPhpDocBlockCache[$phpDocKey] = ResolvedPhpDocBlock::createEmpty();
		}

		return $this->resolvedPhpDocBlockCache[$phpDocKey] = $this->createResolvedPhpDocBlock(
			$this->phpDocStringResolver->resolve($docComment),
			$nameScope,
			$docComment,
			$fileName,
		);
	}

	/**
	 * While a class's name scope is being created, the PHPDoc resolved for that class
	 * does not have its template tags yet.
	 */
	public function isClassNameScopeBeingCreated(string $className): bool
	{
		return isset($this->classNameScopesBeingCreated[$className]);
	}

	private function createResolvedPhpDocBlock(
		PhpDocNode $phpDocNode,
		NameScope $nameScope,
		string $phpDocString,
		?string $fileName,
	): ResolvedPhpDocBlock
	{
		$docBlockTemplateTypes = [];
		$templateTypeMap = $nameScope->getTemplateTypeMap();
		$templateTags = [];
		$phpDocNodeTemplateTagsByName = [];
		foreach ($phpDocNode->getTags() as $tagNode) {
			$valueNode = $tagNode->value;
			if (!$valueNode instanceof TemplateTagValueNode) {
				continue;
			}

			$phpDocNodeTemplateTagsByName[$valueNode->name] = true;
		}
		foreach ($nameScope->getTemplateTags() as $templateTagName => $templateTag) {
			if (!array_key_exists($templateTagName, $phpDocNodeTemplateTagsByName)) {
				continue;
			}
			$templateTags[$templateTagName] = $templateTag;
			$templateType = $templateTypeMap->getType($templateTagName);
			if ($templateType === null) {
				continue;
			}
			$docBlockTemplateTypes[$templateTagName] = $templateType;
		}

		return ResolvedPhpDocBlock::create(
			$phpDocNode,
			$phpDocString,
			$fileName,
			$nameScope,
			new TemplateTypeMap($docBlockTemplateTypes),
			$templateTags,
			$this->phpDocNodeResolver,
			$this->reflectionProviderProvider->getReflectionProvider(),
		);
	}

	/**
	 * The lexical part of a name scope - the namespace and the uses a PHPDoc's names resolve
	 * against. Unlike getNameScope() it does not resolve the surrounding @template bounds, which
	 * goes through TypeNodeResolver and the ReflectionProvider. A caller that only needs to know
	 * how the names in a PHPDoc text are spelled out should ask for this one.
	 */
	public function getIntermediaryNameScope(
		string $fileName,
		?string $className,
		?string $traitName,
		?string $functionName,
	): ?IntermediaryNameScope
	{
		$fileName = $this->fileHelper->normalizePath($fileName);
		$nameScopeKey = $this->getNameScopeKey($fileName, $className, $traitName, $functionName);
		[$nameScopeMap] = $this->getNameScopeMap($fileName);

		return $nameScopeMap[$nameScopeKey] ?? null;
	}

	/**
	 * @throws NameScopeAlreadyBeingCreatedException
	 */
	public function getNameScope(
		string $fileName,
		?string $className,
		?string $traitName,
		?string $functionName,
	): NameScope
	{
		$nameScopeKey = $this->getNameScopeKey($fileName, $className, $traitName, $functionName);
		if (isset($this->inProcess[$nameScopeKey])) {
			if (isset($this->inProcessNameScopes[$nameScopeKey])) {
				return $this->inProcessNameScopes[$nameScopeKey];
			}
			throw new NameScopeAlreadyBeingCreatedException();
		}

		[$nameScopeMap] = $this->getNameScopeMap($fileName);
		if (!isset($nameScopeMap[$nameScopeKey])) {
			throw new NameScopeAlreadyBeingCreatedException();
		}

		$intermediaryNameScope = $nameScopeMap[$nameScopeKey];

		$this->inProcess[$nameScopeKey] = true;
		$classNameScope = $className !== null && $traitName === null && $functionName === null ? $className : null;
		if ($classNameScope !== null) {
			$this->classNameScopesBeingCreated[$classNameScope] = ($this->classNameScopesBeingCreated[$classNameScope] ?? 0) + 1;
		}

		try {
			$parents = [$intermediaryNameScope];
			$i = $intermediaryNameScope;
			while ($i->getParent() !== null) {
				$parents[] = $i->getParent();
				$i = $i->getParent();
			}

			$phpDocTemplateTypes = [];
			$templateTags = [];
			$functionTypeAliases = [];
			$reflectionProvider = $this->reflectionProviderProvider->getReflectionProvider();
			foreach (array_reverse($parents) as $parent) {
				// an alias of an anonymous class shadows the one of the function it is declared in
				foreach (array_keys($parent->getTypeAliasesMap()) as $classTypeAliasName) {
					unset($functionTypeAliases[$classTypeAliasName]);
				}

				$nameScope = new NameScope(
					$parent->getNamespace(),
					$parent->getUses(),
					$parent->getClassName(),
					$parent->getFunctionName(),
					new TemplateTypeMap($phpDocTemplateTypes),
					$templateTags,
					$parent->getTypeAliasesMap(),
					$parent->shouldBypassTypeAliases(),
					$parent->getConstUses(),
					$parent->getClassNameForTypeAlias(),
					$fileName,
					$functionTypeAliases,
				);
				if ($parent->getTraitData() !== null) {
					[$traitFileName, $traitClassName, $traitName, $lookForTraitName, $traitDocComment] = $parent->getTraitData();
					if (!$reflectionProvider->hasClass($traitName)) {
						continue;
					}
					$traitReflection = $reflectionProvider->getClass($traitName);
					$useTags = $this->getResolvedPhpDoc(
						$traitFileName,
						$traitClassName,
						$lookForTraitName,
						null,
						$traitDocComment,
					)->getUsesTags();
					$useType = null;
					foreach ($useTags as $useTag) {
						$useTagType = $useTag->getType();
						if (!$useTagType instanceof GenericObjectType) {
							continue;
						}

						if ($useTagType->getClassName() !== $traitReflection->getName()) {
							continue;
						}

						$useType = $useTagType;
						break;
					}
					$traitTemplateTypeMap = $traitReflection->getTemplateTypeMap();
					$namesToUnset = [];
					if ($useType === null) {
						foreach ($traitTemplateTypeMap->resolveToBounds()->getTypes() as $name => $templateType) {
							$phpDocTemplateTypes[$name] = $templateType;
							$namesToUnset[] = $name;
						}
					} else {
						$transformedTraitTypeMap = $traitReflection->typeMapFromList($useType->getTypes());
						$nameScopeTemplateTypeMap = $traitTemplateTypeMap->map(
							static fn (string $name, Type $type): Type => TemplateTypeHelper::resolveTemplateTypes($type, $transformedTraitTypeMap, TemplateTypeVarianceMap::createEmpty(), TemplateTypeVariance::createStatic()),
						);
						foreach ($nameScopeTemplateTypeMap->getTypes() as $name => $templateType) {
							$phpDocTemplateTypes[$name] = $templateType;
							$namesToUnset[] = $name;
						}
					}
					$parent = $parent->unsetTemplatePhpDocNodes($namesToUnset);
				}

				$templateTypeScope = $nameScope->getTemplateTypeScope();
				if ($templateTypeScope === null) {
					continue;
				}

				$hasLevelTypeAliases = $parent->getFunctionTypeAliasTagValueNodes() !== [] || $parent->getFunctionTypeAliasImportTagValueNodes() !== [];
				if ($hasLevelTypeAliases) {
					// the bounds and defaults of the templates declared next to the aliases may name them;
					// the aliases that mention those templates are written into them, see TemplateBoundAliasInliner
					$outerFunctionTypeAliases = $functionTypeAliases;
					$nameScope = $nameScope->withFunctionTypeAliases(fn (NameScope $levelNameScope): array => $this->createFunctionTypeAliases($parent, $levelNameScope, $fileName, $outerFunctionTypeAliases, '#bounds'));
				}

				$this->inProcessNameScopes[$nameScopeKey] = $nameScope;

				$templateTags = $this->phpDocNodeResolver->resolveTemplateTags($parent->getTemplatePhpDocNodes(), $nameScope, $templateTypeScope, $parent->getLocalTypeAliasNodes());
				$templateTypeMap = new TemplateTypeMap(array_map(static fn (TemplateTag $tag): Type => TemplateTypeFactory::fromTemplateTag($templateTypeScope, $tag), $templateTags));
				foreach (array_keys($templateTags) as $name) {
					$templateType = $templateTypeMap->getType($name);
					if ($templateType === null) {
						continue;
					}
					$phpDocTemplateTypes[$name] = $templateType;
				}

				if (!$hasLevelTypeAliases) {
					continue;
				}

				$outerFunctionTypeAliases = $functionTypeAliases;
				$functionTypeAliases = (new NameScope(
					$parent->getNamespace(),
					$parent->getUses(),
					$parent->getClassName(),
					$parent->getFunctionName(),
					new TemplateTypeMap($phpDocTemplateTypes),
					$templateTags,
					$parent->getTypeAliasesMap(),
					$parent->shouldBypassTypeAliases(),
					$parent->getConstUses(),
					$parent->getClassNameForTypeAlias(),
					$fileName,
				))->withFunctionTypeAliases(fn (NameScope $levelNameScope): array => $this->createFunctionTypeAliases($parent, $levelNameScope, $fileName, $outerFunctionTypeAliases, ''))->getFunctionTypeAliases();
			}

			return new NameScope(
				$intermediaryNameScope->getNamespace(),
				$intermediaryNameScope->getUses(),
				$intermediaryNameScope->getClassName(),
				$intermediaryNameScope->getFunctionName(),
				new TemplateTypeMap($phpDocTemplateTypes),
				$templateTags,
				$intermediaryNameScope->getTypeAliasesMap(),
				$intermediaryNameScope->shouldBypassTypeAliases(),
				$intermediaryNameScope->getConstUses(),
				$intermediaryNameScope->getClassNameForTypeAlias(),
				$fileName,
				$functionTypeAliases,
			);
		} finally {
			unset($this->inProcess[$nameScopeKey]);
			unset($this->inProcessNameScopes[$nameScopeKey]);
			if ($classNameScope !== null && --$this->classNameScopesBeingCreated[$classNameScope] === 0) {
				unset($this->classNameScopesBeingCreated[$classNameScope]);
			}
		}
	}

	/**
	 * The aliases declared and imported above a function or a method, on top of those of the
	 * functions and methods around it, which they shadow. They resolve in $levelNameScope, so
	 * they may mention the templates of the function and of the class it is in.
	 *
	 * @param array<string, array{TypeAlias|TypeAliasImportTag, string}> $outerFunctionTypeAliases
	 * @return array<string, array{TypeAlias|TypeAliasImportTag, string}>
	 */
	private function createFunctionTypeAliases(
		IntermediaryNameScope $level,
		NameScope $levelNameScope,
		string $fileName,
		array $outerFunctionTypeAliases,
		string $keySuffix,
	): array
	{
		$functionTypeAliases = $outerFunctionTypeAliases;
		$keyPrefix = sprintf('%s::%s::%s::', $fileName, $level->getClassName() ?? '', $level->getFunctionName() ?? '');
		foreach ($level->getFunctionTypeAliasImportTagValueNodes() as $aliasName => $importTagValueNode) {
			$functionTypeAliases[$aliasName] = [
				new TypeAliasImportTag(
					$importTagValueNode->importedAlias,
					$levelNameScope->resolveStringName((string) $importTagValueNode->importedFrom),
					$importTagValueNode->importedAs,
				),
				$keyPrefix . $aliasName . $keySuffix,
			];
		}
		foreach ($level->getFunctionTypeAliasTagValueNodes() as $aliasName => $tagValueNode) {
			$functionTypeAliases[$aliasName] = [
				new TypeAlias($tagValueNode->type, $levelNameScope, $aliasName, array_values($tagValueNode->templateTypes)),
				$keyPrefix . $aliasName . $keySuffix,
			];
		}

		return $functionTypeAliases;
	}

	/**
	 * @return array{array<string, IntermediaryNameScope>}
	 */
	private function getNameScopeMap(string $fileName): array
	{
		$cachedEntry = $this->memoryCache->get($fileName);
		if ($cachedEntry !== null) {
			return $cachedEntry;
		}

		// a map built from the simplified AST of a file outside the analysed paths lacks
		// the name scopes of classes declared inside function bodies, so it must not be
		// reused once the file gets analysed, nor the other way around
		$cacheKey = sprintf('ftm-%s%s', $this->returnsSimplifiedAst($fileName) ? 'simplified-' : '', $fileName);
		// v6: v5 entries may be poisoned by the turbo comment-loss bug
		// (https://github.com/phpstan/phpstan/issues/15037) - a parse that
		// silently dropped every comment cached PHPDoc-less name-scope maps,
		// and the content hashes cannot tell them apart from real ones.
		// v7: IntermediaryNameScope refers to a NamespaceUses shared with the other name scopes
		// created under the same use statements
		// v8: the files are recorded with whether the map was built from their simplified AST;
		// v7 entries may be built from it even under the key of the full AST
		// v9: the anonymous class names in the map depend on the PHPStan installation directory
		// v10: class-level IntermediaryNameScope carries the type alias nodes of the class
		// v11: function-level IntermediaryNameScope carries the type aliases declared and imported above the function
		// v12: a file whose only top-level statements are functions and classes has a name scope too
		$variableCacheKey = sprintf('v12-%s-%s', ComposerHelper::getPhpDocParserVersion(), $this->anonymousClassNameHelper->getCacheKey());
		$cached = $this->loadCachedPhpDocNodeMap($cacheKey, $variableCacheKey);
		if ($cached === null) {
			[$nameScopeMap, $files] = $this->createPhpDocNodeMap($fileName, null, null, [], $fileName);
			$filesWithHashes = [];
			foreach ($files as $file) {
				$newHash = $this->fileContentHasher->hash($file);
				$filesWithHashes[$file] = [$newHash, $this->returnsSimplifiedAst($file)];
			}
			$this->cache->save($cacheKey, $variableCacheKey, [$nameScopeMap, $filesWithHashes]);
		} else {
			[$nameScopeMap] = $cached;
		}
		$entry = [$nameScopeMap];
		$this->memoryCache->set($fileName, $entry, 0);

		return $entry;
	}

	/**
	 * @param non-empty-string $cacheKey
	 * @return array{array<string, IntermediaryNameScope>, list<string>}|null
	 */
	private function loadCachedPhpDocNodeMap(string $cacheKey, string $variableCacheKey): ?array
	{
		$cached = $this->cache->load($cacheKey, $variableCacheKey);
		if ($cached !== null) {
			/**
			 * @var array<string, array{string, bool}> $filesWithHashes
			 */
			[$nameScopeMap, $filesWithHashes] = $cached;
			$useCache = true;
			foreach ($filesWithHashes as $file => [$hash, $simplifiedAst]) {
				$newHash = $this->fileContentHasher->hash($file);
				if ($newHash === false) {
					$useCache = false;
					break;
				}
				if ($newHash === $hash && $this->returnsSimplifiedAst($file) === $simplifiedAst) {
					continue;
				}
				$useCache = false;
				break;
			}

			if ($useCache) {
				return [$nameScopeMap, array_keys($filesWithHashes)];
			}
		}

		return null;
	}

	private function returnsSimplifiedAst(string $fileName): bool
	{
		return $this->phpParser instanceof PathRoutingParser && $this->phpParser->returnsSimplifiedAst($fileName);
	}

	/**
	 * @param array<string, string> $traitMethodAliases
	 * @param array<string, true> $activeTraitResolutions
	 * @return array{array<string, IntermediaryNameScope>, list<string>}
	 */
	private function createPhpDocNodeMap(string $fileName, ?string $lookForTrait, ?string $traitUseClass, array $traitMethodAliases, string $originalClassFileName, array $activeTraitResolutions = []): array
	{
		/** @var array<string, IntermediaryNameScope> $nameScopeMap */
		$nameScopeMap = [];

		/** @var array<int, IntermediaryNameScope> $typeMapStack */
		$typeMapStack = [];

		/** @var array<int, array<string, true>> $typeAliasStack */
		$typeAliasStack = [];

		/** @var string[] $classStack */
		$classStack = [];
		if ($lookForTrait !== null && $traitUseClass !== null) {
			$classStack[] = $traitUseClass;
			$typeAliasStack[] = [];
		}
		$namespaceUsesTracker = new NamespaceUsesTracker();

		$traitFound = false;

		$files = [$fileName];

		/** @var array<string|null> $functionStack */
		$functionStack = [];
		$this->processNodes(
			$this->phpParser->parseFile($fileName),
			function (Node $node) use ($fileName, $lookForTrait, &$traitFound, $traitMethodAliases, $originalClassFileName, $activeTraitResolutions, &$nameScopeMap, &$typeMapStack, &$typeAliasStack, &$classStack, $namespaceUsesTracker, &$functionStack, &$files): ?int {
				$namespaceUsesTracker->enterNode($node);
				if ($node instanceof Node\Stmt\ClassLike) {
					if ($traitFound && $fileName === $originalClassFileName) {
						return self::SKIP_NODE;
					}

					if ($lookForTrait !== null && !$traitFound) {
						if (!$node instanceof Node\Stmt\Trait_) {
							return self::SKIP_NODE;
						}
						if ((string) $node->namespacedName !== $lookForTrait) {
							return self::SKIP_NODE;
						}

						$traitFound = true;
						$functionStack[] = null;
					} else {
						if ($node->name === null) {
							if (!$node instanceof Node\Stmt\Class_) {
								throw new ShouldNotHappenException();
							}

							$className = $this->anonymousClassNameHelper->getAnonymousClassName($node, $fileName);
						} elseif ($node instanceof Node\Stmt\Class_ && $node->isAnonymous()) {
							$className = $node->name->name;
						} else {
							if ($traitFound) {
								return self::SKIP_NODE;
							}
							$className = ltrim(sprintf('%s\\%s', $namespaceUsesTracker->getNamespaceUses()->getNamespace(), $node->name->name), '\\');
						}
						$classStack[] = $className;
						$functionStack[] = null;
					}
				} elseif ($node instanceof Node\Stmt\ClassMethod) {
					if (array_key_exists($node->name->name, $traitMethodAliases)) {
						$functionStack[] = $traitMethodAliases[$node->name->name];
					} else {
						$functionStack[] = $node->name->name;
					}
				} elseif ($node instanceof Node\Stmt\Function_) {
					if (count($classStack) === 0 && count($functionStack) === 0) {
						// closures in the attributes and parameter defaults of a function are analysed in the scope of the file
						$nameScopeMap[$this->getNameScopeKey($originalClassFileName, null, $lookForTrait, null)] ??= new IntermediaryNameScope(
							$namespaceUsesTracker->getNamespaceUses(),
							typeAliasClassName: $lookForTrait,
						);
					}
					$functionStack[] = ltrim(sprintf('%s\\%s', $namespaceUsesTracker->getNamespaceUses()->getNamespace(), $node->name->name), '\\');
				} elseif ($node instanceof Node\PropertyHook) {
					$propertyName = $node->getAttribute('propertyName');
					if ($propertyName !== null) {
						$functionStack[] = sprintf('$%s::%s', $propertyName, $node->name->toString());
					}
				}

				$className = array_last($classStack);
				$functionName = array_last($functionStack);
				$nameScopeKey = $this->getNameScopeKey($originalClassFileName, $className, $lookForTrait, $functionName);

				$phpDocNode = null;
				$docComment = null;
				if (
					$node instanceof Node\Stmt
					|| ($node instanceof Node\PropertyHook && $node->getAttribute('propertyName') !== null)
				) {
					$docComment = GetLastDocComment::forNode($node);
					if (
						$docComment !== null
						// only these nodes read the parsed PHPDoc below
						&& ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_ || $node instanceof Node\PropertyHook)
					) {
						// The map is built for the whole file as soon as one of its PHPDocs is asked for,
						// and most PHPDocs declare neither templates nor type aliases. Those are not parsed
						// here: a file of stubs with thousands of documented functions costs seconds otherwise.
						$phpDocNode = preg_match(self::NAME_SCOPE_TAGS_REGEX, $docComment) === 1
							? $this->phpDocStringResolver->resolve($docComment)
							: $this->emptyPhpDocNode ??= new PhpDocNode([]);
					}
				}

				if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_ || $node instanceof Node\PropertyHook) {
					if ($phpDocNode !== null) {
						if ($node instanceof Node\Stmt\ClassLike) {
							$typeAliasStack[] = $this->getTypeAliasesMap($phpDocNode);
						}

						$parentNameScope = array_last($typeMapStack);

						$typeMapStack[] = new IntermediaryNameScope(
							$namespaceUsesTracker->getNamespaceUses(),
							$className,
							$functionName,
							$this->chooseTemplateTagValueNodesByPriority($phpDocNode->getTags()),
							$parentNameScope,
							array_last($typeAliasStack) ?? [],
							typeAliasClassName: $lookForTrait,
							localTypeAliasNodes: $this->getLocalTypeAliasNodes($phpDocNode),
							functionTypeAliasTagValueNodes: $node instanceof Node\Stmt\ClassLike ? [] : $this->getTypeAliasTagValueNodes($phpDocNode),
							functionTypeAliasImportTagValueNodes: $node instanceof Node\Stmt\ClassLike ? [] : $this->getTypeAliasImportTagValueNodes($phpDocNode),
						);
					} elseif ($node instanceof Node\Stmt\ClassLike) {
						$typeAliasStack[] = [];
					} else {
						$parentNameScope = array_last($typeMapStack);
						$typeMapStack[] = new IntermediaryNameScope(
							$namespaceUsesTracker->getNamespaceUses(),
							$className,
							$functionName,
							[],
							$parentNameScope,
							array_last($typeAliasStack) ?? [],
							typeAliasClassName: $lookForTrait,
						);
					}
				}

				if (
					(
						$node instanceof Node\PropertyHook
						|| (
							$node instanceof Node\Stmt
							&& !$node instanceof Node\Stmt\Namespace_
							&& !$node instanceof Node\Stmt\Declare_
							&& !$node instanceof Node\Stmt\Use_
							&& !$node instanceof Node\Stmt\GroupUse
							&& !$node instanceof Node\Stmt\TraitUse
							&& !$node instanceof Node\Stmt\TraitUseAdaptation
							&& !$node instanceof Node\Stmt\InlineHTML
							&& !($node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\Include_)
						)
					) && !array_key_exists($nameScopeKey, $nameScopeMap)
				) {
					$parentNameScope = array_last($typeMapStack);
					$typeAliasesMap = array_last($typeAliasStack) ?? [];
					$nameScopeMap[$nameScopeKey] = new IntermediaryNameScope(
						$namespaceUsesTracker->getNamespaceUses(),
						$className,
						$functionName,
						$parentNameScope !== null ? $parentNameScope->getTemplatePhpDocNodes() : [],
						$parentNameScope?->getParent(),
						$typeAliasesMap,
						typeAliasClassName: $lookForTrait,
						localTypeAliasNodes: $parentNameScope !== null ? $parentNameScope->getLocalTypeAliasNodes() : [],
						functionTypeAliasTagValueNodes: $parentNameScope !== null ? $parentNameScope->getFunctionTypeAliasTagValueNodes() : [],
						functionTypeAliasImportTagValueNodes: $parentNameScope !== null ? $parentNameScope->getFunctionTypeAliasImportTagValueNodes() : [],
					);
				}

				if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_ || $node instanceof Node\PropertyHook) {
					if ($phpDocNode !== null || !$node instanceof Node\Stmt\ClassLike) {
						return self::POP_TYPE_MAP_STACK;
					}

					return null;
				}

				if ($node instanceof Node\Stmt\TraitUse) {
					$traitMethodAliases = [];
					foreach ($node->adaptations as $traitUseAdaptation) {
						if (!$traitUseAdaptation instanceof Node\Stmt\TraitUseAdaptation\Alias) {
							continue;
						}

						if ($traitUseAdaptation->newName === null) {
							continue;
						}

						$methodName = $traitUseAdaptation->method->toString();
						$newTraitName = $traitUseAdaptation->newName->toString();

						if ($traitUseAdaptation->trait === null) {
							foreach ($node->traits as $traitName) {
								$traitMethodAliases[$traitName->toString()][$methodName] = $newTraitName;
							}
							continue;
						}

						$traitMethodAliases[$traitUseAdaptation->trait->toString()][$methodName] = $newTraitName;
					}

					foreach ($node->traits as $traitName) {
						/** @var class-string $traitName */
						$traitName = (string) $traitName;
						$reflectionProvider = $this->reflectionProviderProvider->getReflectionProvider();
						if (!$reflectionProvider->hasClass($traitName)) {
							continue;
						}

						$traitReflection = $reflectionProvider->getClass($traitName);
						if (!$traitReflection->isTrait()) {
							continue;
						}
						if ($traitReflection->getFileName() === null) {
							continue;
						}
						if (!is_file($traitReflection->getFileName())) {
							continue;
						}

						$className = array_last($classStack);
						if ($className === null) {
							throw new ShouldNotHappenException();
						}

						$traitResolutionKey = $this->getTraitResolutionKey($traitReflection->getFileName(), $traitName, $className, $originalClassFileName);
						if (isset($activeTraitResolutions[$traitResolutionKey])) {
							continue;
						}

						$nestedActiveTraitResolutions = $activeTraitResolutions;
						$nestedActiveTraitResolutions[$traitResolutionKey] = true;

						[$traitNameScopeMap, $traitFiles] = $this->createPhpDocNodeMap(
							$traitReflection->getFileName(),
							$traitName,
							$className,
							$traitMethodAliases[$traitName] ?? [],
							$originalClassFileName,
							$nestedActiveTraitResolutions,
						);
						$nameScopeMap = array_merge($nameScopeMap, array_map(static fn ($originalNameScope) => $originalNameScope->getTraitData() === null ? $originalNameScope->withTraitData($originalClassFileName, $className, $traitName, $lookForTrait, $docComment) : $originalNameScope, $traitNameScopeMap));
						$files = array_merge($files, $traitFiles);
					}
				}

				return null;
			},
			static function (Node $node, $callbackResult) use (&$functionStack, &$classStack, &$typeAliasStack, &$typeMapStack): void {
				if ($node instanceof Node\Stmt\ClassLike) {
					if (count($classStack) === 0) {
						throw new ShouldNotHappenException();
					}
					array_pop($classStack);

					if (count($typeAliasStack) === 0) {
						throw new ShouldNotHappenException();
					}

					array_pop($typeAliasStack);

					if (count($functionStack) === 0) {
						throw new ShouldNotHappenException();
					}

					array_pop($functionStack);
				} elseif ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
					if (count($functionStack) === 0) {
						throw new ShouldNotHappenException();
					}

					array_pop($functionStack);
				} elseif ($node instanceof Node\PropertyHook) {
					$propertyName = $node->getAttribute('propertyName');
					if ($propertyName !== null) {
						if (count($functionStack) === 0) {
							throw new ShouldNotHappenException();
						}

						array_pop($functionStack);
					}
				}
				if ($callbackResult !== self::POP_TYPE_MAP_STACK) {
					return;
				}

				if (count($typeMapStack) === 0) {
					throw new ShouldNotHappenException();
				}
				array_pop($typeMapStack);
			},
		);

		if (count($typeMapStack) > 0) {
			throw new ShouldNotHappenException();
		}

		return [$nameScopeMap, $files];
	}

	/**
	 * @param PhpDocTagNode[] $tags
	 * @return array<string, array{string, TemplateTagValueNode}>
	 */
	private function chooseTemplateTagValueNodesByPriority(array $tags): array
	{
		$resolved = [];
		$resolvedPrefix = [];

		$prefixPriority = [
			'' => 0,
			'phan' => 1,
			'psalm' => 2,
			'phpstan' => 3,
		];
		foreach ($tags as $phpDocTagNode) {
			$valueNode = $phpDocTagNode->value;
			if (!$valueNode instanceof TemplateTagValueNode) {
				continue;
			}

			$tagName = $phpDocTagNode->name;
			if (str_starts_with($tagName, '@phan-')) {
				$prefix = 'phan';
			} elseif (str_starts_with($tagName, '@psalm-')) {
				$prefix = 'psalm';
			} elseif (str_starts_with($tagName, '@phpstan-')) {
				$prefix = 'phpstan';
			} else {
				$prefix = '';
			}

			if (isset($resolved[$valueNode->name])) {
				$setPrefix = $resolvedPrefix[$valueNode->name];
				if ($prefixPriority[$prefix] <= $prefixPriority[$setPrefix]) {
					continue;
				}
			}

			$resolved[$valueNode->name] = [$phpDocTagNode->name, $valueNode];
			$resolvedPrefix[$valueNode->name] = $prefix;
		}

		return $resolved;
	}

	/**
	 * @return array<string, TypeNode>
	 */
	private function getLocalTypeAliasNodes(PhpDocNode $phpDocNode): array
	{
		$nodes = [];
		foreach (['@phan-type', '@psalm-type', '@phpstan-type'] as $tagName) {
			foreach ($phpDocNode->getTypeAliasTagValues($tagName) as $typeAliasTagValue) {
				$nodes[$typeAliasTagValue->alias] = $typeAliasTagValue->type;
			}
		}

		return $nodes;
	}

	/**
	 * @return array<string, TypeAliasTagValueNode>
	 */
	private function getTypeAliasTagValueNodes(PhpDocNode $phpDocNode): array
	{
		$nodes = [];
		foreach (['@phan-type', '@psalm-type', '@phpstan-type'] as $tagName) {
			foreach ($phpDocNode->getTypeAliasTagValues($tagName) as $typeAliasTagValue) {
				$nodes[$typeAliasTagValue->alias] = $typeAliasTagValue;
			}
		}

		return $nodes;
	}

	/**
	 * @return array<string, TypeAliasImportTagValueNode>
	 */
	private function getTypeAliasImportTagValueNodes(PhpDocNode $phpDocNode): array
	{
		$nodes = [];
		foreach (['@psalm-import-type', '@phpstan-import-type'] as $tagName) {
			foreach ($phpDocNode->getTypeAliasImportTagValues($tagName) as $typeAliasImportTagValue) {
				$nodes[$typeAliasImportTagValue->importedAs ?? $typeAliasImportTagValue->importedAlias] = $typeAliasImportTagValue;
			}
		}

		return $nodes;
	}

	/**
	 * @return array<string, true>
	 */
	private function getTypeAliasesMap(PhpDocNode $phpDocNode): array
	{
		$nameScope = new NameScope(null, []);

		$aliasesMap = [];
		foreach (array_keys($this->phpDocNodeResolver->resolveTypeAliasImportTags($phpDocNode, $nameScope)) as $key) {
			$aliasesMap[$key] = true;
		}

		foreach (array_keys($this->phpDocNodeResolver->resolveTypeAliasTags($phpDocNode, $nameScope)) as $key) {
			$aliasesMap[$key] = true;
		}

		return $aliasesMap;
	}

	/**
	 * @param Node[]|Node|scalar|null $node
	 * @param Closure(Node $node): mixed $nodeCallback
	 * @param Closure(Node $node, mixed $callbackResult): void $endNodeCallback
	 */
	private function processNodes($node, Closure $nodeCallback, Closure $endNodeCallback): void
	{
		if ($node instanceof Node) {
			$callbackResult = $nodeCallback($node);
			if ($callbackResult === self::SKIP_NODE) {
				return;
			}
			foreach ($node->getSubNodeNames() as $subNodeName) {
				$subNode = $node->{$subNodeName};
				$this->processNodes($subNode, $nodeCallback, $endNodeCallback);
			}
			$endNodeCallback($node, $callbackResult);
		} elseif (is_array($node)) {
			foreach ($node as $subNode) {
				$this->processNodes($subNode, $nodeCallback, $endNodeCallback);
			}
		}
	}

	private function getNameScopeKey(
		?string $file,
		?string $class,
		?string $trait,
		?string $function,
	): string
	{
		if ($class === null && $trait === null && $function === null) {
			return md5(sprintf('%s', $file ?? 'no-file'));
		}

		if ($class !== null && str_contains($class, 'class@anonymous')) {
			throw new ShouldNotHappenException('Wrong anonymous class name, FilTypeMapper should be called with ClassReflection::getName().');
		}

		return md5(sprintf('%s-%s-%s-%s', $file ?? 'no-file', $class, $trait, $function));
	}

	private function getPhpDocKey(string $nameScopeKey, string $docComment): string
	{
		$doc = new Doc($docComment);
		return md5(sprintf('%s-%s', $nameScopeKey, $doc->getReformattedText()));
	}

	private function getTraitResolutionKey(string $fileName, string $traitName, string $className, string $originalClassFileName): string
	{
		return md5(sprintf('%s-%s-%s-%s', $fileName, $traitName, $className, $originalClassFileName));
	}

}
