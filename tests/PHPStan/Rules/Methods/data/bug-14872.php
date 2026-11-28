<?php // lint >= 8.3

declare(strict_types = 1);

namespace Bug14872;

/**
 * @template T
 */
abstract class Column
{
    public string $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    /**
     *
     * @return string
     */
	#[Override]
    public function __toString(): string
    {
        return $this->name;
    }
}

/**
 * @extends Column<int>
 */
class IntColumn extends Column
{
    public function __construct(string $name)
    {
        parent::__construct($name);
    }
}

/**
 * @extends Column<string>
 */
final class StringColumn extends Column
{
    public function __construct(string $name)
    {
        parent::__construct($name);
    }
}

final class Builder
{
    private ?string $select = null;
    /** @var array<string> */
    private array $from = [];
    /** @var array<string> */
    private array $where = [];
    /** @var array<string, mixed> */
    private array $params = [];

    public function select(string ...$columns): self
    {
        $this->select = implode(', ', $columns);
        return $this;
    }
    
    public function from(string $tableName, string $alias): self
    {
        $this->from[] = "{$tableName} AS {$alias}";
        return $this;
    }

    /**
     * $column and $value same type
     * @template T
     * @param Column<T> $column
     * @param string $operator
     * @param T $value
     * @return self
     */
    public function where($column, string $operator, $value): self
    {
        // Use a simple placeholder based on the column name to avoid collisions
        $placeholder = ':' . str_replace('.', '_', $column->name) . '_' . count($this->params);
        $this->where[] = "{$column->name} {$operator} {$placeholder}";
        $this->params[$placeholder] = $value;
        return $this;
    }
}

class BoardTable
{
    public const string TABLE_NAME = 'test_table';
    public IntColumn $id;
	public StringColumn $title;

    public function __construct()
    {
        $this->id = new IntColumn('id');
		$this->title = new StringColumn('title');
    }

}


// Create a new Builder instance
$builder = new Builder();
$board = (new BoardTable());

// 1. Build the query using the new builder object
$queryBuilder = $builder
    ->select('*')
    ->from(BoardTable::TABLE_NAME, 'b')

    // psalm is error shown, phpstan message is wrong
	->where($board->id, '=', 'test_string_value') // Type error (id is Column<int>)
	->where($board->id, '>', 100) //pass  
    ->where($board->title, '=', 3) // Type error (title is Column<string>) 
    ->where($board->title, '=', 'sometitle');

