<?php // lint >= 8.0

namespace ConstantParameterCheckMethods;

// finfo::file - correct constant
$finfo = new \finfo(FILEINFO_MIME);
$finfo->file('test.txt', FILEINFO_MIME_TYPE);

// finfo::file - wrong constant
$finfo->file('test.txt', SORT_REGULAR);

// PDOStatement::fetch - correct class constant
/** @var \PDOStatement $stmt */
$stmt->fetch(\PDO::FETCH_ASSOC);

// PDOStatement::fetch - wrong class constant
$stmt->fetch(\PDO::ATTR_ERRMODE);

// Collator::sort - correct class constant
/** @var \Collator $collator */
$arr = [];
$collator->sort($arr, \Collator::SORT_STRING);

// Collator::sort - wrong class constant
$collator->sort($arr, \Collator::FRENCH_COLLATION);

// PDOStatement::fetch - wrong class constant via named argument (multi-variant method)
$stmt->fetch(mode: \PDO::ATTR_ERRMODE);

// PDOStatement::setFetchMode - exclusive base modes via named argument (multi-variant method)
$stmt->setFetchMode(mode: \PDO::FETCH_ASSOC | \PDO::FETCH_NUM);

// methods previously missing from the map
/** @var \ArrayObject<int, int> $arrayObject */
$arrayObject->setFlags(\ArrayObject::ARRAY_AS_PROPS);
$arrayObject->setFlags(\ArrayIterator::ARRAY_AS_PROPS);

/** @var \SplFileObject $file */
$file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY);
$file->setFlags(FILE_SKIP_EMPTY_LINES);

/** @var \SplQueue<int> $queue */
$queue->setIteratorMode(\SplQueue::IT_MODE_FIFO | \SplQueue::IT_MODE_DELETE);
$queue->setIteratorMode(\SplQueue::IT_MODE_LIFO);

/** @var \SplStack<int> $stack */
$stack->setIteratorMode(\SplStack::IT_MODE_LIFO | \SplStack::IT_MODE_KEEP);
$stack->setIteratorMode(\SplStack::IT_MODE_LIFO | \SplStack::IT_MODE_DELETE | \SplStack::IT_MODE_KEEP);

/** @var \SplDoublyLinkedList<int> $list */
$list->setIteratorMode(\SplDoublyLinkedList::IT_MODE_FIFO | \SplDoublyLinkedList::IT_MODE_LIFO);

/** @var \CachingIterator<int, int, \Iterator<int, int>> $caching */
$caching->setFlags(\CachingIterator::FULL_CACHE | \CachingIterator::TOSTRING_USE_KEY);
$caching->setFlags(\CachingIterator::CALL_TOSTRING | \CachingIterator::TOSTRING_USE_KEY);

/** @var \RegexIterator<int, string, \Iterator<int, string>> $regex */
$regex->setMode(\RegexIterator::GET_MATCH);
$regex->setMode(\RegexIterator::USE_KEY);

/** @var \MultipleIterator $multiple */
$multiple->setFlags(\MultipleIterator::MIT_NEED_ANY | \MultipleIterator::MIT_NEED_ALL);

/** @var \ReflectionClass<object> $reflection */
$reflection->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_STATIC);
$reflection->getProperties(\ReflectionMethod::IS_PUBLIC);
$reflection->getAttributes(null, \ReflectionAttribute::IS_INSTANCEOF);

/** @var \mysqli_result $result */
$result->fetch_array(MYSQLI_ASSOC);
$result->fetch_all(MYSQLI_USE_RESULT);

/** @var \SQLite3Result $sqliteResult */
$sqliteResult->fetchArray(SQLITE3_ASSOC);
$sqliteResult->fetchArray(SQLITE3_INTEGER);

\DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'CZ');
