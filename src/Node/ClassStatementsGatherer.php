<?php declare(strict_types = 1);

namespace PHPStan\Node;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Node\Constant\ClassConstantFetch;
use PHPStan\Node\Expr\SetExistingOffsetValueTypeExpr;
use PHPStan\Node\Expr\SetOffsetValueTypeExpr;
use PHPStan\Node\Printer\ExprPrinter;
use PHPStan\Node\Property\PropertyAssign;
use PHPStan\Node\Property\PropertyRead;
use PHPStan\Node\Property\PropertyWrite;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\TypeUtils;
use ReflectionProperty;
use function array_key_exists;
use function count;
use function in_array;
use function is_string;
use function spl_object_id;
use function strtolower;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ClassStatementsGatherer.cpp')]
final class ClassStatementsGatherer
{

	private const PROPERTY_ENUMERATING_FUNCTIONS = [
		'get_object_vars',
		'array_walk',
	];

	/** @var callable(Node $node, Scope $scope): void */
	private $nodeCallback;

	/** @var ClassPropertyNode[] */
	private array $properties = [];

	/** @var ClassMethod[] */
	private array $methods = [];

	/** @var \PHPStan\Node\Method\MethodCall[] */
	private array $methodCalls = [];

	/** @var array<int, PropertyWrite|PropertyRead> */
	private array $propertyUsages = [];

	/** @var Node\Stmt\ClassConst[] */
	private array $constants = [];

	/** @var ClassConstantFetch[] */
	private array $constantFetches = [];

	/** @var array<string, MethodReturnStatementsNode> */
	private array $returnStatementNodes = [];

	/** @var list<PropertyAssign> */
	private array $propertyAssigns = [];

	/** @var array<string, array<int, array{string, PropertyWrite}>> lowercase method name => AssignRef object id => bound variable name and by-reference write */
	private array $referenceBindings = [];

	/** @var array<string, true> */
	private array $traits = [];

	/**
	 * @param callable(Node $node, Scope $scope): void $nodeCallback
	 */
	public function __construct(
		private ClassReflection $classReflection,
		callable $nodeCallback,
	)
	{
		$this->nodeCallback = $nodeCallback;
	}

	/**
	 * @return ClassPropertyNode[]
	 */
	public function getProperties(): array
	{
		return $this->properties;
	}

	/**
	 * @return ClassMethod[]
	 */
	public function getMethods(): array
	{
		return $this->methods;
	}

	/**
	 * @return Method\MethodCall[]
	 */
	public function getMethodCalls(): array
	{
		return $this->methodCalls;
	}

	/**
	 * @return array<int, PropertyWrite|PropertyRead>
	 */
	public function getPropertyUsages(): array
	{
		return $this->propertyUsages;
	}

	/**
	 * @return Node\Stmt\ClassConst[]
	 */
	public function getConstants(): array
	{
		return $this->constants;
	}

	/**
	 * @return ClassConstantFetch[]
	 */
	public function getConstantFetches(): array
	{
		return $this->constantFetches;
	}

	/**
	 * @return array<string, MethodReturnStatementsNode>
	 */
	public function getReturnStatementsNodes(): array
	{
		return $this->returnStatementNodes;
	}

	/**
	 * @return list<PropertyAssign>
	 */
	public function getPropertyAssigns(): array
	{
		return $this->propertyAssigns;
	}

	public function addTrait(ClassReflection $traitReflection): bool
	{
		if (array_key_exists($traitReflection->getName(), $this->traits)) {
			return false;
		}

		return $this->traits[$traitReflection->getName()] = true;
	}

	public function __invoke(Node $node, Scope $scope): void
	{
		$nodeCallback = $this->nodeCallback;
		$nodeCallback($node, $scope);
		$this->gatherNodes($node, $scope);
	}

	private function gatherNodes(Node $node, Scope $scope): void
	{
		if (!$scope->isInClass()) {
			throw new ShouldNotHappenException();
		}
		if ($scope->getClassReflection()->getName() !== $this->classReflection->getName()) {
			return;
		}
		if ($node instanceof ClassPropertyNode) {
			$this->properties[] = $node;
			if ($node->isPromoted()) {
				$this->propertyUsages[] = new PropertyWrite(
					new PropertyFetch(new Expr\Variable('this'), new Identifier($node->getName())),
					$scope,
					true,
					$node,
				);
			}
			return;
		}
		if ($node instanceof Node\Stmt\ClassMethod) {
			$this->methods[] = new ClassMethod($node, $scope->isInTrait());
			return;
		}
		if ($node instanceof Node\Stmt\ClassConst) {
			$this->constants[] = $node;
			return;
		}
		if ($node instanceof MethodCall || $node instanceof StaticCall) {
			$this->methodCalls[] = new \PHPStan\Node\Method\MethodCall($node, $scope);
			if ($node instanceof StaticCall && $node->name instanceof Identifier && $node->name->toLowerString() === '__construct') {
				$this->tryToApplyPropertyWritesFromAncestorConstructor($node, $scope);
			}
			return;
		}
		if ($node instanceof MethodCallableNode || $node instanceof StaticMethodCallableNode) {
			$this->methodCalls[] = new \PHPStan\Node\Method\MethodCall($node->getOriginalNode(), $scope);
			return;
		}
		if ($node instanceof MethodReturnStatementsNode) {
			$this->returnStatementNodes[strtolower($node->getMethodName())] = $node;
			return;
		}
		if (
			$node instanceof Expr\FuncCall
			&& $node->name instanceof Node\Name
			&& in_array($node->name->toLowerString(), self::PROPERTY_ENUMERATING_FUNCTIONS, true)
		) {
			$this->tryToApplyPropertyReads($node, $scope);
			return;
		}
		if ($node instanceof Array_ && count($node->items) === 2) {
			$this->methodCalls[] = new \PHPStan\Node\Method\MethodCall($node, $scope);
			return;
		}
		if ($node instanceof Expr\ClassConstFetch) {
			$this->constantFetches[] = new ClassConstantFetch($node, $scope);
			return;
		}
		if ($node instanceof PropertyAssignNode) {
			$propertyFetch = $node->getPropertyFetch();
			$assignedExpr = $node->getAssignedExpr();
			if ($assignedExpr instanceof SetOffsetValueTypeExpr || $assignedExpr instanceof SetExistingOffsetValueTypeExpr) {
				$propertyType = $scope->getType($propertyFetch);
				if (!$propertyType->isObject()->no()) {
					$this->propertyUsages[] = new PropertyRead($propertyFetch, $scope);
				}
			}
			$this->propertyUsages[] = new PropertyWrite($propertyFetch, $scope, false, $node);
			$this->propertyAssigns[] = new PropertyAssign($node, $scope);
			return;
		}
		if ($node instanceof VariableWritesNode) {
			$this->resolveReferenceBindings($node, $scope);
			return;
		}
		if (!$node instanceof Expr) {
			return;
		}
		if ($node instanceof Expr\AssignOp\Coalesce) {
			$this->gatherNodes($node->var, $scope);
			return;
		}
		if ($node instanceof Expr\AssignRef) {
			$boundVar = $node->var;
			while ($boundVar instanceof ArrayDimFetch) {
				$boundVar = $boundVar->var;
			}
			if ($boundVar instanceof PropertyFetch || $boundVar instanceof StaticPropertyFetch) {
				$write = new PropertyWrite($boundVar, $scope, false, $node);
				$function = $scope->getFunction();
				if (
					$node->expr instanceof Expr\Variable
					&& is_string($node->expr->name)
					&& $function !== null
					&& !$scope->isInAnonymousFunction()
				) {
					// whether the local is read through elsewhere is known once the method's VariableWritesNode arrives
					$this->referenceBindings[strtolower($function->getName())][spl_object_id($node)] = [$node->expr->name, $write];
				} else {
					$this->propertyUsages[] = $write;
				}
			}
			if (!$node->expr instanceof PropertyFetch && !$node->expr instanceof StaticPropertyFetch) {
				$this->gatherNodes($node->expr, $scope);
				return;
			}

			$this->propertyUsages[] = new PropertyRead($node->expr, $scope);
			$this->propertyUsages[] = new PropertyWrite($node->expr, $scope, false, $node);
			return;
		}
		if ($node instanceof Expr\Variable) {
			$this->tryToApplyPromotedParameterRead($node, $scope);
			return;
		}
		if ($node instanceof FunctionCallableNode) {
			$node = $node->getOriginalNode();
		} elseif ($node instanceof InstantiationCallableNode) {
			$node = $node->getOriginalNode();
		}

		$inAssign = $scope->isInExpressionAssign($node);
		if ($inAssign) {
			return;
		}

		while ($node instanceof ArrayDimFetch) {
			$node = $node->var;
		}
		if (!$node instanceof PropertyFetch && !$node instanceof StaticPropertyFetch) {
			return;
		}

		$this->propertyUsages[] = new PropertyRead($node, $scope);
	}

	/**
	 * A property bound by reference to a local variable ($this->prop = &$local) is read
	 * through that variable only when the method uses the variable apart from the binding:
	 * reads it, passes it on, or shares it as a by-ref parameter, global or static.
	 */
	private function resolveReferenceBindings(VariableWritesNode $node, Scope $scope): void
	{
		if ($this->referenceBindings === [] || $scope->isInAnonymousFunction()) {
			return;
		}
		$function = $scope->getFunction();
		if ($function === null) {
			return;
		}
		$methodKey = strtolower($function->getName());
		if (!array_key_exists($methodKey, $this->referenceBindings)) {
			return;
		}
		$bindings = $this->referenceBindings[$methodKey];
		unset($this->referenceBindings[$methodKey]);

		$sharedVariableNames = [];
		foreach ($node->getFunctionLike()->getParams() as $param) {
			if (!$param->byRef && $param->flags === 0) {
				continue;
			}
			if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
				continue;
			}
			$sharedVariableNames[$param->var->name] = true;
		}

		$bindingCounts = [];
		foreach ($bindings as [$variableName]) {
			$bindingCounts[$variableName] = ($bindingCounts[$variableName] ?? 0) + 1;
		}

		foreach ($bindings as [$variableName, $write]) {
			if (
				!array_key_exists($variableName, $sharedVariableNames)
				&& !$node->areAllVariableNamesReferenced()
				&& !$node->isOpaque()
				// each binding itself reads the variable and lets it escape once
				&& $node->getObservingAccessCount($variableName) <= 2 * $bindingCounts[$variableName]
			) {
				continue;
			}

			$this->propertyUsages[] = $write;
		}
	}

	private function tryToApplyPropertyReads(Expr\FuncCall $node, Scope $scope): void
	{
		$args = $node->getArgs();
		if (count($args) === 0) {
			return;
		}

		$firstArgValue = $args[0]->value;
		if (TypeUtils::findThisType($scope->getType($firstArgValue)) === null) {
			return;
		}

		$classProperties = $this->classReflection->getNativeReflection()->getProperties();
		foreach ($classProperties as $property) {
			if ($property->isStatic()) {
				continue;
			}
			if ($property->getName() === '') {
				throw new ShouldNotHappenException();
			}
			$this->propertyUsages[] = new PropertyRead(
				new PropertyFetch(new Expr\Variable('this'), new Identifier($property->getName())),
				$scope,
			);
		}
	}

	private function tryToApplyPromotedParameterRead(Expr\Variable $node, Scope $scope): void
	{
		if (!is_string($node->name) || $node->name === '') {
			return;
		}
		if ($scope->isInExpressionAssign($node)) {
			return;
		}
		if ($scope->isInAnonymousFunction()) {
			return;
		}
		$function = $scope->getFunction();
		if (!$function instanceof MethodReflection) {
			return;
		}
		if (strtolower($function->getName()) !== '__construct') {
			return;
		}
		if ($function->getDeclaringClass()->getName() !== $this->classReflection->getName()) {
			return;
		}

		$variableName = $node->name;
		$constructorNode = null;
		foreach ($this->methods as $method) {
			$methodNode = $method->getNode();
			if (strtolower($methodNode->name->toString()) !== '__construct') {
				continue;
			}
			$constructorNode = $methodNode;
			break;
		}

		if ($constructorNode === null) {
			return;
		}

		foreach ($constructorNode->params as $param) {
			if ($param->flags === 0 && $param->hooks === []) {
				continue;
			}
			if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
				continue;
			}
			if ($param->var->name !== $variableName) {
				continue;
			}
			$attributes = $node->getAttributes();
			unset($attributes[ExprPrinter::ATTRIBUTE_CACHE_KEY]);
			$this->propertyUsages[] = new PropertyRead(
				new PropertyFetch(new Expr\Variable('this'), new Identifier($variableName), $attributes),
				$scope,
			);
			return;
		}
	}

	private function tryToApplyPropertyWritesFromAncestorConstructor(StaticCall $ancestorConstructorCall, Scope $scope): void
	{
		if (!$ancestorConstructorCall->class instanceof Node\Name) {
			return;
		}

		$calledOnType = $scope->resolveTypeByName($ancestorConstructorCall->class);
		if ($calledOnType->getClassReflection() === null || TypeUtils::findThisType($calledOnType) === null) {
			return;
		}

		$classReflection = $calledOnType->getClassReflection()->getNativeReflection();
		foreach ($classReflection->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED) as $property) {
			if (!$property->isPromoted() || $property->getDeclaringClass()->getName() !== $classReflection->getName()) {
				continue;
			}
			if ($property->getName() === '') {
				throw new ShouldNotHappenException();
			}
			$attributes = $ancestorConstructorCall->getAttributes();
			unset($attributes[ExprPrinter::ATTRIBUTE_CACHE_KEY]);
			$this->propertyUsages[] = new PropertyWrite(
				new PropertyFetch(new Expr\Variable('this'), new Identifier($property->getName()), $attributes),
				$scope,
				false,
			);
		}
	}

}
