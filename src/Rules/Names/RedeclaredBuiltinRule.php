<?php declare(strict_types = 1);

namespace PHPStan\Rules\Names;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\SignatureMap\UnconditionalBuiltinProvider;
use PHPStan\Rules\MultipleNodeTypesRule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\IntegerRangeType;
use function array_map;
use function array_unique;
use function sprintf;

/**
 * Reports a function or class declared with the name of a built-in that every build of the
 * analysed PHP versions has. A declaration only reachable on PHP versions without the built-in,
 * or guarded by a function_exists() or class_exists() check, is fine.
 *
 * @implements MultipleNodeTypesRule<Node\Stmt>
 */
#[Conditional(
	attribute: new RegisteredRule(level: 0),
	if: '%featureToggles.reportRedeclaredBuiltins%',
)]
final class RedeclaredBuiltinRule implements MultipleNodeTypesRule
{

	public function __construct(
		private UnconditionalBuiltinProvider $unconditionalBuiltinProvider,
		#[AutowiredParameter(ref: '%featureToggles.checkWholePhpVersionRange%')]
		private bool $checkWholePhpVersionRange,
	)
	{
	}

	public function getNodeTypes(): array
	{
		return [Function_::class, ClassLike::class];
	}

	public function getNodeType(): string
	{
		return Node\Stmt::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof Function_) {
			$type = 'function';
		} elseif ($node instanceof ClassLike) {
			$type = 'class';
			if ($node instanceof Interface_) {
				$type = 'interface';
			} elseif ($node instanceof Trait_) {
				$type = 'trait';
			} elseif ($node instanceof Enum_) {
				$type = 'enum';
			}
		} else {
			return [];
		}

		if ($node->namespacedName === null) {
			return [];
		}

		$name = $node->namespacedName->toString();
		$sinceVersionId = $type === 'function'
			? $this->unconditionalBuiltinProvider->getFunctionSinceVersionId($name)
			: $this->unconditionalBuiltinProvider->getClassSinceVersionId($name);
		if ($sinceVersionId === null) {
			return [];
		}

		$declaredByPhp = IntegerRangeType::fromInterval($sinceVersionId, null)->isSuperTypeOf($scope->getPhpVersion()->getType())->result;
		if ($this->checkWholePhpVersionRange ? $declaredByPhp->no() : !$declaredByPhp->yes()) {
			return [];
		}

		foreach ($this->getExistenceChecks($type, $node->namespacedName) as $existenceCheck) {
			if ($scope->getType($existenceCheck)->toBoolean()->isFalse()->yes()) {
				return [];
			}
		}

		return [
			RuleErrorBuilder::message(sprintf(
				'Cannot declare %s %s because %s.',
				$type,
				$type === 'function' ? $name . '()' : $name,
				$declaredByPhp->yes()
					? 'PHP already declares it'
					: sprintf('PHP %s and later declare it', (new PhpVersion($sinceVersionId))->getVersionString()),
			))
				->identifier(sprintf('%s.redeclaredBuiltin', $type))
				->build(),
		];
	}

	/**
	 * The calls that a guard around the declaration narrows to false, in the forms it can be written in.
	 *
	 * @return list<FuncCall>
	 */
	private function getExistenceChecks(string $type, Name $name): array
	{
		$stringArgs = [new String_($name->toString()), new String_('\\' . $name->toString())];
		if ($type === 'function') {
			return array_map(static fn (String_ $arg): FuncCall => new FuncCall(new FullyQualified('function_exists'), [new Arg($arg)]), $stringArgs);
		}

		$nameArgs = [$stringArgs[0], new ClassConstFetch(new FullyQualified($name), 'class')];
		$checks = [];
		$typeExistsFunction = $type . '_exists';
		foreach (array_unique([$typeExistsFunction, 'class_exists']) as $functionName) {
			$guardArgs = $nameArgs;
			if ($functionName === $typeExistsFunction || $type === 'enum') {
				$guardArgs[] = $stringArgs[1];
			}

			foreach ($guardArgs as $nameArg) {
				foreach ([[], [new Arg(new ConstFetch(new FullyQualified('false')))], [new Arg(new ConstFetch(new FullyQualified('true')))]] as $autoloadArgs) {
					$checks[] = new FuncCall(new FullyQualified($functionName), [new Arg($nameArg), ...$autoloadArgs]);
				}
			}
		}

		return $checks;
	}

}
