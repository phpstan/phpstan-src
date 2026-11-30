<?php declare(strict_types = 1);

namespace PHPStan\Node;

use Override;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeAbstract;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\StatementResult;
use PHPStan\Reflection\Php\PhpFunctionFromParserNodeReflection;
use PHPStan\Turbo\ReferencedByTurboExtension;
use function array_map;
use function count;

/**
 * @api
 */
#[ReferencedByTurboExtension(key: 'functionReturnStatementsNode')]
final class FunctionReturnStatementsNode extends NodeAbstract implements ReturnStatementsNode
{

	/**
	 * @param list<ReturnStatement> $returnStatements
	 * @param list<ReturnStatement> $returnStatementsAfterFinally
	 * @param list<YieldStatement> $yieldStatements
	 * @param list<ExecutionEndNode> $executionEnds
	 * @param ImpurePoint[] $impurePoints
	 */
	public function __construct(
		private Function_ $function,
		private array $returnStatements,
		private array $returnStatementsAfterFinally,
		private array $yieldStatements,
		private StatementResult $statementResult,
		private array $executionEnds,
		private array $impurePoints,
		private PhpFunctionFromParserNodeReflection $functionReflection,
	)
	{
		parent::__construct($function->getAttributes());
	}

	public function getFunction(): Function_
	{
		return $this->function;
	}

	public function getReturnStatements(): array
	{
		return $this->returnStatements;
	}

	public function getReturnStatementsAfterFinally(): array
	{
		return $this->returnStatementsAfterFinally;
	}

	public function getStatementResult(): StatementResult
	{
		return $this->statementResult;
	}

	public function getExecutionEnds(): array
	{
		return $this->executionEnds;
	}

	public function getImpurePoints(): array
	{
		return $this->impurePoints;
	}

	public function returnsByRef(): bool
	{
		return $this->function->byRef;
	}

	public function hasNativeReturnTypehint(): bool
	{
		return $this->function->returnType !== null;
	}

	public function getYieldStatements(): array
	{
		return array_map(static fn (YieldStatement $statement): Yield_|YieldFrom => $statement->getYieldNode(), $this->yieldStatements);
	}

	/**
	 * The yields with the scopes they are in.
	 *
	 * @return list<YieldStatement>
	 */
	public function getYieldStatementsWithScope(): array
	{
		return $this->yieldStatements;
	}

	public function isGenerator(): bool
	{
		return count($this->yieldStatements) > 0;
	}

	#[Override]
	public function getType(): string
	{
		return 'PHPStan_Node_FunctionReturnStatementsNode';
	}

	/**
	 * @return string[]
	 */
	#[Override]
	public function getSubNodeNames(): array
	{
		return [];
	}

	public function getFunctionReflection(): PhpFunctionFromParserNodeReflection
	{
		return $this->functionReflection;
	}

	/**
	 * @return Stmt[]
	 */
	public function getStatements(): array
	{
		return $this->function->getStmts();
	}

}
