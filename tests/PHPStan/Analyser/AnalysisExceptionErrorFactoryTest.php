<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\BetterReflection\Identifier\Identifier;
use PHPStan\BetterReflection\Identifier\IdentifierType;
use PHPStan\BetterReflection\Reflection\Exception\CircularReference;
use PHPStan\BetterReflection\Reflector\Exception\IdentifierNotFound;
use PHPStan\Broker\ClassNotFoundException;
use PHPUnit\Framework\TestCase;
use Throwable;

class AnalysisExceptionErrorFactoryTest extends TestCase
{

	public function testAnalysedCodeException(): void
	{
		$e = new ClassNotFoundException('Foo');
		$error = AnalysisExceptionErrorFactory::create($e, '/a.php', 5);

		$this->assertSame($e->getMessage(), $error->getMessage());
		$this->assertSame('phpstan.internal', $error->getIdentifier());
		$this->assertSame($e->getTip(), $error->getTip());
		$this->assertError($error, $e, 5);
	}

	public function testIdentifierNotFound(): void
	{
		$e = new IdentifierNotFound('not found', new Identifier('Foo\Bar', new IdentifierType()));
		$error = AnalysisExceptionErrorFactory::create($e, '/a.php', 5);

		$this->assertSame('Reflection error: Foo\Bar not found.', $error->getMessage());
		$this->assertSame('phpstan.reflection', $error->getIdentifier());
		$this->assertSame('Learn more at https://phpstan.org/user-guide/discovering-symbols', $error->getTip());
		$this->assertError($error, $e, 5);
	}

	public function testCircularReference(): void
	{
		$e = CircularReference::fromClassName('Foo');
		$error = AnalysisExceptionErrorFactory::create($e, '/a.php', null);

		$this->assertSame('Reflection error: ' . $e->getMessage(), $error->getMessage());
		$this->assertSame('phpstan.reflection', $error->getIdentifier());
		$this->assertNull($error->getTip());
		$this->assertError($error, $e, null);
	}

	private function assertError(Error $error, Throwable $e, ?int $line): void
	{
		$this->assertSame('/a.php', $error->getFile());
		$this->assertSame($line, $error->getLine());
		$this->assertFalse($error->canBeIgnored());
		$this->assertTrue($error->hasNonIgnorableException());
		$this->assertSame([
			InternalError::STACK_TRACE_METADATA_KEY => InternalError::prepareTrace($e),
			InternalError::STACK_TRACE_AS_STRING_METADATA_KEY => $e->getTraceAsString(),
		], $error->getMetadata());
	}

}
