<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use Bug4288\MyClass;
use Bug4713\Service;
use ExtendingKnownClassWithCheck\Foo;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\SignatureMap\SignatureMapProvider;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function extension_loaded;
use function sprintf;
use const PHP_VERSION_ID;

#[CoversNothing]
class AnalyserIntegrationTest extends PHPStanTestCase
{

	public function testUndefinedVariableFromAssignErrorHasLine(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/undefined-variable-assign.php');
		$this->assertCount(3, $errors);
		$error = $errors[0];
		$this->assertSame('Undefined variable: $bar', $error->getMessage());
		$this->assertSame(3, $error->getLine());

		$error = $errors[1];
		$this->assertSame('Variable $foo is never read.', $error->getMessage());
		$this->assertSame(3, $error->getLine());

		$error = $errors[2];
		$this->assertSame('Variable $foo might not be defined.', $error->getMessage());
		$this->assertSame(6, $error->getLine());
	}

	public function testMissingPropertyAndMethod(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/../../notAutoloaded/Foo.php');
		$this->assertNoErrors($errors);
	}

	public function testMissingClassErrorAboutMisconfiguredAutoloader(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/../../notAutoloaded/Bar.php');
		$this->assertNoErrors($errors);
	}

	public function testMissingFunctionErrorAboutMisconfiguredAutoloader(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/../../notAutoloaded/functionFoo.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Function doSomething not found.', $errors[0]->getMessage());
		$this->assertSame(7, $errors[0]->getLine());
	}

	public function testAnonymousClassWithInheritedConstructor(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/anonymous-class-with-inherited-constructor.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Variable $a is never read.', $errors[0]->getMessage());
		$this->assertSame(17, $errors[0]->getLine());
		$this->assertSame('Variable $a is never read.', $errors[1]->getMessage());
		$this->assertSame(33, $errors[1]->getLine());
	}

	public function testNestedFunctionCallsDoNotCauseExcessiveFunctionNesting(): void
	{
		if (extension_loaded('xdebug')) {
			$this->markTestSkipped('This test takes too long with Xdebug enabled.');
		}
		$errors = $this->runAnalyse(__DIR__ . '/data/nested-functions.php');
		$this->assertNoErrors($errors);
	}

	public function testMinInForConditionDoesNotCauseInfiniteLoop(): void
	{
		// endless loop
		$errors = $this->runAnalyse(__DIR__ . '/data/min-in-for-condition.php');
		$this->assertNoErrors($errors);
	}

	public function testExtendingUnknownClass(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/extending-unknown-class.php');
		$this->assertCount(1, $errors);

		$this->assertSame(5, $errors[0]->getLine());
		$this->assertSame('Class ExtendingUnknownClass\Foo extends unknown class ExtendingUnknownClass\Bar.', $errors[0]->getMessage());
	}

	public function testExtendingKnownClassWithCheck(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/extending-known-class-with-check.php');
		$this->assertNoErrors($errors);

		$reflectionProvider = self::createReflectionProvider();
		$this->assertTrue($reflectionProvider->hasClass(Foo::class));
	}

	public function testInfiniteRecursionWithCallable(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/Foo-callable.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testConstantArrayCallableDoesNotCauseInfiniteRecursion(): void
	{
		// Previously caused infinite recursion / OOM via ConstantArrayType::isCallable()
		// resolving getMethod() which triggered return type resolution that called isCallable() again
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-constant-array-callable-recursion.php');
		$this->assertCount(3, $errors);
	}

	public function testClassThatExtendsUnknownClassIn3rdPartyPropertyTypeShouldNotCauseAutoloading(): void
	{
		// no error about PHPStan\Tests\Baz not being able to be autoloaded
		$errors = $this->runAnalyse(__DIR__ . '/data/ExtendsClassWithUnknownPropertyType.php');
		$this->assertCount(1, $errors);
		//$this->assertSame(11, $errors[0]->getLine());
		$this->assertSame('Call to an undefined method ExtendsClassWithUnknownPropertyType::foo().', $errors[0]->getMessage());
	}

	public function testAnonymousClassesWithComments(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/AnonymousClassesWithComments.php');
		$this->assertCount(3, $errors);
		foreach ($errors as $error) {
			$this->assertStringContainsString('Call to an undefined method', $error->getMessage());
		}
	}

	public function testUniversalObjectCrateIssue(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/universal-object-crate.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Parameter #1 $i of method UniversalObjectCrate\Foo::doBaz() expects int, string given.', $errors[0]->getMessage());
		$this->assertSame(19, $errors[0]->getLine());
	}

	public function testCustomFunctionWithNameEquivalentInSignatureMap(): void
	{
		$signatureMapProvider = self::getContainer()->getByType(SignatureMapProvider::class);
		if (!$signatureMapProvider->hasFunctionSignature('bcompiler_write_file')) {
			$this->fail();
		}
		require_once __DIR__ . '/data/custom-function-in-signature-map.php';
		$errors = $this->runAnalyse(__DIR__ . '/data/custom-function-in-signature-map.php');
		$this->assertNoErrors($errors);
	}

	public function testAnonymousClassWithWrongFilename(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/anonymous-class-wrong-filename-regression.php');
		$this->assertCount(5, $errors);
		$this->assertStringContainsString('Method', $errors[0]->getMessage());
		$this->assertStringContainsString('has invalid return type', $errors[0]->getMessage());
		$this->assertSame(16, $errors[0]->getLine());
		$this->assertStringContainsString('Method', $errors[1]->getMessage());
		$this->assertStringContainsString('has invalid return type', $errors[1]->getMessage());
		$this->assertSame(16, $errors[1]->getLine());
		$this->assertSame('Instantiated class AnonymousClassWrongFilename\Bar not found.', $errors[2]->getMessage());
		$this->assertSame(18, $errors[2]->getLine());
		$this->assertStringContainsString('Parameter #1 $test of method', $errors[3]->getMessage());
		$this->assertStringContainsString('$this(AnonymousClassWrongFilename\Foo) given', $errors[3]->getMessage());
		$this->assertSame(23, $errors[3]->getLine());
		$this->assertSame('Call to method test() on an unknown class AnonymousClassWrongFilename\Bar.', $errors[4]->getMessage());
		$this->assertSame(24, $errors[4]->getLine());
	}

	public function testExtendsPdoStatementCrash(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/extends-pdo-statement.php');
		$this->assertNoErrors($errors);
	}

	public function testBug14548(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14548.php');
		$this->assertNoErrors($errors);
	}

	public function testBug12803(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12803.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Variable $a is never read.', $errors[0]->getMessage());
		$this->assertSame(14, $errors[0]->getLine());
		$this->assertSame('Variable $b is never read.', $errors[1]->getMessage());
		$this->assertSame(15, $errors[1]->getLine());
	}

	public function testArrayDestructuringArrayDimFetch(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/array-destructuring-array-dim-fetch.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Value assigned to $barcodes[] is never read.', $errors[0]->getMessage());
		$this->assertSame('assign.unused', $errors[0]->getIdentifier());
		$this->assertSame(6, $errors[0]->getLine());
		$this->assertSame('Value assigned to $barcodes[] is never read.', $errors[1]->getMessage());
		$this->assertSame('assign.unused', $errors[1]->getIdentifier());
		$this->assertSame(13, $errors[1]->getLine());
	}

	public function testNestedNamespaces(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/nested-namespaces.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Property y\x::$baz has unknown class x\baz as its type.', $errors[0]->getMessage());
		$this->assertSame(15, $errors[0]->getLine());
		$this->assertSame('Parameter $baz of method y\x::__construct() has invalid type x\baz.', $errors[1]->getMessage());
		$this->assertSame(16, $errors[1]->getLine());
	}

	public function testClassExistsAutoloadingError(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/class-exists.php');
		$this->assertNoErrors($errors);
	}

	public function testCollectWarnings(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/declaration-warning.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Parameter #1 $i of method DeclarationWarning\Bar::doFoo() is not optional.', $errors[0]->getMessage());
		$this->assertSame(22, $errors[0]->getLine());
	}

	public function testPropertyAssignIntersectionStaticTypeBug(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/property-assign-intersection-static-type-bug.php');
		$this->assertNoErrors($errors);
	}

	public function testBug2823(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-2823.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14604(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14604.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Variable $locations is never read.', $errors[0]->getMessage());
		$this->assertSame(17, $errors[0]->getLine());
	}

	public function testBug13424(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13424.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Variable $hello is never read.', $errors[0]->getMessage());
		$this->assertSame(10, $errors[0]->getLine());
		$this->assertSame('Instantiated class Bug13424\Hello not found.', $errors[1]->getMessage());
		$this->assertSame(14, $errors[1]->getLine());
		$this->assertSame('Variable $hello is never read.', $errors[2]->getMessage());
		$this->assertSame(14, $errors[2]->getLine());
	}

	public function testTwoSameClassesInSingleFile(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/two-same-classes.php');
		$this->assertCount(5, $errors);

		$error = $errors[0];
		$this->assertSame('Property TwoSame\Foo::$prop (string) does not accept default value of type int.', $error->getMessage());
		$this->assertSame(9, $error->getLine());

		$error = $errors[1];
		$this->assertSame('Access to undefined constant TwoSame\Foo::FOO_CONST.', $error->getMessage());
		$this->assertSame(13, $error->getLine());

		$error = $errors[2];
		$this->assertSame('If condition is always false.', $error->getMessage());
		$this->assertSame(26, $error->getLine());

		$error = $errors[3];
		$this->assertSame('Property TwoSame\Foo::$prop (int) does not accept default value of type string.', $error->getMessage());
		$this->assertSame(33, $error->getLine());

		$error = $errors[4];
		$this->assertSame('Property TwoSame\Foo::$prop2 (int) does not accept default value of type string.', $error->getMessage());
		$this->assertSame(36, $error->getLine());
	}

	public function testBug3405(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3405.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Magic constant __TRAIT__ is always empty outside a trait.', $errors[0]->getMessage());
		$this->assertSame(16, $errors[0]->getLine());
	}

	public function testBug3415(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/../Rules/Methods/data/bug-3415.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3415Two(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/../Rules/Methods/data/bug-3415-2.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3468(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3468.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Variable $element is never read.', $errors[0]->getMessage());
		$this->assertSame(18, $errors[0]->getLine());
	}

	public function testBug3379(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-3379.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Constant SOME_UNKNOWN_CONST not found.', $errors[0]->getMessage());
	}

	public function testBug3798(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3798.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3909(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3909.php');
		$this->assertNoErrors($errors);
	}

	public function testBug4097(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4097.php');
		$this->assertNoErrors($errors);
	}

	public function testBug4513(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4513.php');
		$this->assertNoErrors($errors);
	}

	public function testBug1871(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-1871.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3309(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3309.php');
		$this->assertNoErrors($errors);
	}

	public function testBug11649(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11649.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Anonymous function should return string but returns string|null.', $errors[0]->getMessage());
		$this->assertSame(27, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug6872(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6872.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3769(): void
	{
		// false positive
		require_once __DIR__ . '/../Rules/Generics/data/bug-3769.php';
		$errors = $this->runAnalyse(__DIR__ . '/../Rules/Generics/data/bug-3769.php');
		$this->assertCount(11, $errors);
		foreach ([13, 29, 30, 31, 40, 75, 76, 77, 78, 108, 111] as $i => $line) {
			$this->assertSame('Variable $a is never read.', $errors[$i]->getMessage());
			$this->assertSame($line, $errors[$i]->getLine());
		}
	}

	public function testBug6301(): void
	{
		// false positive
		require_once __DIR__ . '/../Rules/Generics/data/bug-6301.php';
		$errors = $this->runAnalyse(__DIR__ . '/../Rules/Generics/data/bug-6301.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3922(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3922-integration.php');
		$this->assertNoErrors($errors);
	}

	public function testBug1843(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-1843.php');
		$this->assertNoErrors($errors);
	}

	public function testBug9711(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9711.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Function in_array invoked with 1 parameter, 2-3 required.', $errors[0]->getMessage());
	}

	public function testBug4713(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4713.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Method Bug4713\Service::createInstance() should return Bug4713\Service but returns object.', $errors[0]->getMessage());
		$this->assertSame('Variable $service is never read.', $errors[1]->getMessage());
		$this->assertSame(14, $errors[1]->getLine());

		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(Service::class);
		$parameter = $class->getNativeMethod('createInstance')->getOnlyVariant()->getParameters()[0];
		$defaultValue = $parameter->getDefaultValue();
		$this->assertInstanceOf(ConstantStringType::class, $defaultValue);
		$this->assertSame(Service::class, $defaultValue->getValue());
	}

	public function testBug4288(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4288.php');
		$this->assertNoErrors($errors);

		$reflectionProvider = self::createReflectionProvider();
		$class = $reflectionProvider->getClass(MyClass::class);
		$parameter = $class->getNativeMethod('paginate')->getOnlyVariant()->getParameters()[0];
		$defaultValue = $parameter->getDefaultValue();
		$this->assertInstanceOf(ConstantIntegerType::class, $defaultValue);
		$this->assertSame(10, $defaultValue->getValue());

		$nativeProperty = $class->getNativeReflection()->getProperty('test');
		$initializerExprTypeResolver = self::getContainer()->getByType(InitializerExprTypeResolver::class);
		$defaultValueType = $initializerExprTypeResolver->getType(
			$nativeProperty->getDefaultValueExpression(),
			InitializerExprContext::fromClassReflection($class->getNativeProperty('test')->getDeclaringClass()),
		);
		$this->assertInstanceOf(ConstantIntegerType::class, $defaultValueType);
		$this->assertSame(10, $defaultValueType->getValue());
	}

	public function testBug4702(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4702.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug14100(): void
	{
		// false negative
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14100.php');
		$this->assertNoErrors($errors);
	}

	public function testFunctionThatExistsOn72AndLater(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/ldap-exop-passwd.php');
		if (PHP_VERSION_ID < 80100) {
			$this->assertNoErrors($errors);
			return;
		}

		$this->assertCount(1, $errors);
		$this->assertSame('Parameter #1 $ldap of function ldap_exop_passwd expects LDAP\Connection, resource given.', $errors[0]->getMessage());
	}

	public function testBug4715(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4715.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug4734(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4734.php');
		$this->assertCount(6, $errors); // could be 4

		$this->assertSame('Static property Bug4734\Foo::$httpMethodParameterOverride (bool) is never assigned false so the property type can be changed to true.', $errors[0]->getMessage()); // should not error
		$this->assertSame('Property Bug4734\Foo::$httpMethodParameterOverride2 (bool) is never assigned false so the property type can be changed to true.', $errors[1]->getMessage()); // should not error
		$this->assertSame('Unsafe access to private property Bug4734\Foo::$httpMethodParameterOverride through static::.', $errors[2]->getMessage());
		$this->assertSame('Trying to invoke null but it\'s not a callable.', $errors[3]->getMessage()); // binding a static closure to an object returns null
		$this->assertSame('Access to an undefined static property static(Bug4734\Foo)::$httpMethodParameterOverride3.', $errors[4]->getMessage());
		$this->assertSame('Access to an undefined property Bug4734\Foo::$httpMethodParameterOverride4.', $errors[5]->getMessage());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug12512(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12512.php');
		$this->assertNoErrors($errors);
	}

	public function testBug5529(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-5529.php');
		$this->assertNoErrors($errors);
	}

	public function testBug5527(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5527.php');
		$this->assertNoErrors($errors);
	}

	public function testBug5639(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5639.php');
		$this->assertNoErrors($errors);
	}

	public function testBug5657(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5657.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug5951(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5951.php');
		$this->assertNoErrors($errors);
	}

	public function testBug15355(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15355.php');
		foreach ($errors as $error) {
			$this->assertNotSame('function.resultUnused', $error->getIdentifier(), $error->getMessage());
		}
	}

	public function testBug15790(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15790.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Cannot call method createInverse() on Transliterator|null.', $errors[0]->getMessage());
		$this->assertSame(29, $errors[0]->getLine());
		// the result does not depend on how long it takes
		$this->assertSame('Call to function password_verify() on a separate line has no effect.', $errors[1]->getMessage());
		$this->assertSame(38, $errors[1]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14715(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14715.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testEnums(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/enums-integration.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Access to an undefined property EnumIntegrationTest\Foo::TWO::$value.', $errors[0]->getMessage());
		$this->assertSame(22, $errors[0]->getLine());
		$this->assertSame('Access to undefined constant EnumIntegrationTest\Bar::NONEXISTENT.', $errors[1]->getMessage());
		$this->assertSame(49, $errors[1]->getLine());
		$this->assertSame('Strict comparison using === between EnumIntegrationTest\Foo::ONE and EnumIntegrationTest\Foo::TWO will always evaluate to false.', $errors[2]->getMessage());
		$this->assertSame(79, $errors[2]->getLine());
	}

	public function testBug6255(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6255.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6300(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6300.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Call to an undefined method Bug6300\Bar::get().', $errors[0]->getMessage());
		$this->assertSame(27, $errors[0]->getLine());

		$this->assertSame('Access to an undefined property Bug6300\Bar::$fooProp.', $errors[1]->getMessage());
		$this->assertSame(28, $errors[1]->getLine());
	}

	public function testBug6466(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6466.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug6494(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6494.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6253(): void
	{
		// false positive
		$errors = $this->runAnalyse(
			__DIR__ . '/data/bug-6253.php',
			[
				__DIR__ . '/data/bug-6253.php',
				__DIR__ . '/data/bug-6253-app-scope-trait.php',
				// deliberately unnormalized: setAnalysedFiles() must normalize it, or the
				// trait is silently not analysed in class context (mixed separators on Windows)
				__DIR__ . '/data/../data/bug-6253-collection-trait.php',
			],
		);
		$this->assertCount(1, $errors);
		$this->assertSame('Variable $c is never read.', $errors[0]->getMessage());
		$this->assertSame(9, $errors[0]->getLine());
	}

	public function testBug13057(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13057.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6375(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6375.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6501(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6501.php');
		$this->assertCount(1, $errors);
		$this->assertSame('PHPDoc tag @var with type R of Exception|stdClass is not subtype of native type stdClass.', $errors[0]->getMessage());
		$this->assertSame(24, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug6114(): void
	{
		// false negative
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6114.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6681(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6681.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6212(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6212.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6740(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6740-b.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6866(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6866.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6649(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6649.php');
		$this->assertNoErrors($errors);
	}

	public function testBug12778(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12778.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6842(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6842.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Generator expects value type T of DateTimeInterface, DateTime|DateTimeImmutable|T of DateTimeInterface given.', $errors[0]->getMessage());
		$this->assertSame(28, $errors[0]->getLine());

		$this->assertSame('Generator expects value type T of DateTimeInterface, DateTime|DateTimeImmutable|T of DateTimeInterface given.', $errors[1]->getMessage());
		$this->assertSame(54, $errors[1]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug6896(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6896.php');
		$this->assertCount(4, $errors);
		$this->assertSame('Generic type IteratorIterator<(int|string), mixed> in PHPDoc tag @return does not specify all template types of class IteratorIterator: TKey, TValue, TIterator', $errors[0]->getMessage());
		$this->assertSame(38, $errors[0]->getLine());
		$this->assertSame('Generic type LimitIterator<(int|string), mixed> in PHPDoc tag @return does not specify all template types of class LimitIterator: TKey, TValue, TIterator', $errors[1]->getMessage());
		$this->assertSame(38, $errors[1]->getLine());
		$this->assertSame('Method Bug6896\RandHelper::getPseudoRandomWithUrl() return type with generic class Bug6896\XIterator does not specify its types: TKey, TValue', $errors[2]->getMessage());
		$this->assertSame(38, $errors[2]->getLine());
		$this->assertSame('Method Bug6896\RandHelper::getPseudoRandomWithUrl() should return array<TRandKey of (int|string), TRandVal>|Bug6896\XIterator<TRandKey of (int|string), TRandVal>|IteratorIterator<TRandKey of (int|string), TRandVal>|LimitIterator<TRandKey of (int|string), TRandVal> but returns TRandList of array<TRandKey of (int|string), TRandVal>|Traversable<TRandKey of (int|string), TRandVal>.', $errors[3]->getMessage());
		$this->assertSame(42, $errors[3]->getLine());
	}

	public function testBug6940(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6940.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Loose comparison using == between array{} and array{} will always evaluate to true.', $errors[0]->getMessage());
		$this->assertSame(12, $errors[0]->getLine());
	}

	public function testBug4732(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-4732.php');
		$this->assertNoErrors($errors);
	}

	public function testBug6160(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6160.php');
		$this->assertCount(7, $errors);
		$this->assertSame('Parameter #1 $flags of static method Bug6160\HelloWorld::split() expects 0|1|2, 94561 given.', $errors[0]->getMessage());
		$this->assertSame(19, $errors[0]->getLine());
		$this->assertSame('Variable $a is never read.', $errors[1]->getMessage());
		$this->assertSame(19, $errors[1]->getLine());
		$this->assertSame('Variable $a is never read.', $errors[2]->getMessage());
		$this->assertSame(20, $errors[2]->getLine());
		$this->assertSame('Variable $a is never read.', $errors[3]->getMessage());
		$this->assertSame(21, $errors[3]->getLine());
		$this->assertSame('Variable $a is never read.', $errors[4]->getMessage());
		$this->assertSame(22, $errors[4]->getLine());
		$this->assertSame('Parameter #1 $flags of static method Bug6160\HelloWorld::split() expects 0|1|2, \'sdf\' given.', $errors[5]->getMessage());
		$this->assertSame(23, $errors[5]->getLine());
		$this->assertSame('Variable $a is never read.', $errors[6]->getMessage());
		$this->assertSame(23, $errors[6]->getLine());
	}

	public function testBug6979(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6979.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7030(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7030.php');
		$this->assertCount(1, $errors);
		$this->assertSame('PHPDoc tag @method has invalid value (array  getItemsForID($id, $quantity, $shippingPostCode = null, $wholesalerList = null, $shippingLatitude =
	null, $shippingLongitude = null, $shippingNeutralShipping = null)): Unexpected token "\n * ", expected type at offset 193 on line 6', $errors[0]->getMessage());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug7012(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7012.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Function Bug7012\test() has an unused parameter $f.', $errors[0]->getMessage());
		$this->assertSame(10, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug6192(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-6192.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7068(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-7068.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testDiscussion6993(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-6993.php');
		// the calls with Foo and Bar are lower bounds on TValue, which the
		// constructor argument does not pin (unresolvedTemplateArguments)
		$this->assertNoErrors($errors);
	}

	public function testBug7077(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7077.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug7078(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-7078.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug7116(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7116.php');
		$this->assertNoErrors($errors);
	}

	public function testBug3853(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-3853.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug7135(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7135.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Cannot create callable from the new operator.', $errors[0]->getMessage());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testDiscussion7124(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/discussion-7124.php');
		$this->assertCount(4, $errors);
		$this->assertSame('Parameter #2 $callback of function Discussion7124\filter expects callable(bool, 0|1|2=): bool, Closure(int, bool): bool given.', $errors[0]->getMessage());
		$this->assertSame(38, $errors[0]->getLine());
		$this->assertSame('Parameter #2 $callback of function Discussion7124\filter expects callable(bool, 0|1|2=): bool, Closure(int): bool given.', $errors[1]->getMessage());
		$this->assertSame(45, $errors[1]->getLine());
		$this->assertSame('Parameter #2 $callback of function Discussion7124\filter expects callable(0|1|2): bool, Closure(bool): bool given.', $errors[2]->getMessage());
		$this->assertSame(52, $errors[2]->getLine());
		$this->assertSame('Parameter #2 $callback of function Discussion7124\filter expects callable(bool): bool, Closure(int): bool given.', $errors[3]->getMessage());
		$this->assertSame(59, $errors[3]->getLine());
	}

	public function testBug12327(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12327.php');
		$this->assertCount(1, $errors);

		$this->assertSame('Class Bug12327\DoesNotMatter uses unknown trait Bug12327\ThisTriggersTheIssue.', $errors[0]->getMessage());
		$this->assertSame(15, $errors[0]->getLine());
	}

	public function testBug7215(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7215.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7094(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7094.php');
		$this->assertCount(6, $errors);

		$this->assertSame('Parameter #2 $val of method Bug7094\Foo::setAttribute() contains unresolvable type.', $errors[0]->getMessage());
		$this->assertSame(74, $errors[0]->getLine());
		$this->assertSame('Parameter #2 $val of method Bug7094\Foo::setAttribute() expects string, int given.', $errors[1]->getMessage());
		$this->assertSame(75, $errors[1]->getLine());
		$this->assertSame('Parameter #2 $val of method Bug7094\Foo::setAttribute() expects 5|6|7, 3 given.', $errors[2]->getMessage());
		$this->assertSame(76, $errors[2]->getLine());
		$this->assertSame('Parameter #2 $val of method Bug7094\Foo::setAttribute() expects string, int given.', $errors[3]->getMessage());
		$this->assertSame(78, $errors[3]->getLine());
		$this->assertSame('Return type of call to method Bug7094\Foo::getAttribute() contains unresolvable type.', $errors[4]->getMessage());
		$this->assertSame(79, $errors[4]->getLine());

		$this->assertSame('Parameter #1 $attr of method Bug7094\Foo::setAttributes() expects array{foo?: string, bar?: 5|6|7, baz?: bool}, non-empty-array{foo?: 5|6|7|bool|string, bar?: 5|6|7|bool|string, baz?: 5|6|7|bool|string, ...<K of string, 5|6|7|bool|string>} given.', $errors[5]->getMessage());
		$this->assertSame(29, $errors[5]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testOffsetAccess(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/offset-access.php');
		$this->assertCount(1, $errors);
		$this->assertSame('PHPDoc tag @return contains unresolvable type.', $errors[0]->getMessage());
		$this->assertSame(42, $errors[0]->getLine());
	}

	public function testUnresolvableParameter(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/unresolvable-parameter.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Parameter #2 $array of function array_map expects array, list<string>|false given.', $errors[0]->getMessage());
		$this->assertSame(18, $errors[0]->getLine());
		$this->assertSame('Method UnresolvableParameter\Collection::pipeInto() has parameter $class with no type specified.', $errors[1]->getMessage());
		$this->assertSame(30, $errors[1]->getLine());
		$this->assertSame('PHPDoc tag @param for parameter $class contains unresolvable type.', $errors[2]->getMessage());
		$this->assertSame(30, $errors[2]->getLine());
	}

	public function testBug7248(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7248.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7351(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7351.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7381(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7381.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7153(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-7153.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Function Bug7153\blih() has an unused parameter $blah.', $errors[0]->getMessage());
		$this->assertSame(18, $errors[0]->getLine());
		$this->assertSame('Function Bug7153\blih() has an unused parameter $bleh.', $errors[1]->getMessage());
		$this->assertSame(18, $errors[1]->getLine());
	}

	public function testBug7275(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7275.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7500(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7500.php');
		$this->assertNoErrors($errors);
	}

	public function testBug12767(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12767.php');
		$this->assertCount(3, $errors);

		$this->assertSame('Expected type int, actual: int<1, max>', $errors[0]->getMessage());
		$this->assertSame('Variable $field1 might not be defined.', $errors[1]->getMessage());
		$this->assertSame('Variable $field2 might not be defined.', $errors[2]->getMessage());
	}

	public function testBug7554(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7554.php');
		$this->assertCount(2, $errors);

		$this->assertSame(sprintf('Parameter #1 $%s of function count expects array|Countable, list<array<int, int<0, max>|string>>|false given.', PHP_VERSION_ID < 80000 ? 'var' : 'value'), $errors[0]->getMessage());
		$this->assertSame(26, $errors[0]->getLine());

		$this->assertSame('Cannot access offset int<1, max> on list<array{non-empty-string, int<0, max>}>|false.', $errors[1]->getMessage());
		$this->assertSame(27, $errors[1]->getLine());
	}

	public function testBug7737(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7737.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7762(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7762.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Function json_decode invoked with 0 parameters, 1-4 required.', $errors[0]->getMessage());
		$this->assertSame('Function json_encode invoked with 0 parameters, 1-3 required.', $errors[1]->getMessage());
	}

	public function testPrestashopInfiniteRunXmlLoaderBug(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/prestashop-xml-loader.php');
		$this->assertCount(4, $errors);
		$this->assertSame('Property PrestaShopBundleInfiniteRunBug\XmlLoader::$data_path has no type specified.', $errors[0]->getMessage());
		$this->assertSame('Method PrestaShopBundleInfiniteRunBug\XmlLoader::getEntityInfo() has no return type specified.', $errors[1]->getMessage());
		$this->assertSame('Method PrestaShopBundleInfiniteRunBug\XmlLoader::getEntityInfo() has parameter $entity with no type specified.', $errors[2]->getMessage());
		$this->assertSame('Method PrestaShopBundleInfiniteRunBug\XmlLoader::getEntityInfo() has parameter $exists with no type specified.', $errors[3]->getMessage());
	}

	public function testBug7320(): void
	{
		// false negative
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7320.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Parameter #1 $c of function Bug7320\foo expects callable(int=): void, Closure(int): void given.', $errors[0]->getMessage());
		$this->assertSame(13, $errors[0]->getLine());
	}

	public function testBug7918(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7918.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Foreach key variable $id is never read.', $errors[0]->getMessage());
		$this->assertSame(33, $errors[0]->getLine());
		$this->assertSame('Foreach key variable $id is never read.', $errors[1]->getMessage());
		$this->assertSame(91, $errors[1]->getLine());
	}

	public function testArrayUnion(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/array-union.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7963(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7963.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7963Two(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7963-two.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug8078(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8078.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Variable $closure is never read.', $errors[0]->getMessage());
		$this->assertSame(9, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug8072(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8072.php');
		$this->assertNoErrors($errors);
	}

	public function testBug8082(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8082.php');
		$this->assertSame(
			['Trait Bug8082\\TraitUsesSelf uses itself.'],
			$this->uniqueErrorMessages($errors),
		);
	}

	public function testBug8082TraitCycle(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8082-trait-cycle.php');
		$this->assertSame(
			[
				'Trait Bug8082TraitCycle\\TraitA uses Bug8082TraitCycle\\TraitB, which uses Bug8082TraitCycle\\TraitA.',
				'Trait Bug8082TraitCycle\\TraitB uses Bug8082TraitCycle\\TraitA, which uses Bug8082TraitCycle\\TraitB.',
			],
			$this->uniqueErrorMessages($errors),
		);
	}

	public function testTraitCycleMembers(): void
	{
		// crash: the members of a trait on a cycle use the members of the other trait
		$errors = $this->runAnalyse(__DIR__ . '/data/trait-cycle-members.php');
		$this->assertSame(
			[
				'Trait TraitCycleMembers\\TraitA uses TraitCycleMembers\\TraitB, which uses TraitCycleMembers\\TraitA.',
				'Trait TraitCycleMembers\\TraitB uses TraitCycleMembers\\TraitA, which uses TraitCycleMembers\\TraitB.',
				// a trait on a cycle uses no traits, so the class gets the members of TraitA only
				'Access to an undefined property TraitCycleMembers\\UsesCycle::$b.',
			],
			$this->uniqueErrorMessages($errors),
		);
	}

	public function testCircularParentClass(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/circular-parent-class.php');
		$this->assertSame(
			[
				'Class CircularParentClass\\Foo extends CircularParentClass\\Bar, which extends CircularParentClass\\Foo.',
				'Class CircularParentClass\\Bar extends CircularParentClass\\Foo, which extends CircularParentClass\\Bar.',
			],
			$this->uniqueErrorMessages($errors),
		);
	}

	/**
	 * @param Error[] $errors
	 * @return list<string>
	 */
	private function uniqueErrorMessages(array $errors): array
	{
		return array_values(array_unique(array_map(static fn (Error $error): string => $error->getMessage(), $errors)));
	}

	public function testBug7787(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7787.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Class Bug7787\TestClass extends itself.', $errors[0]->getMessage());
	}

	public function testBug3865(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-3865.php');
		$this->assertCount(1, $errors);
		$this->assertSame('The @extends tag of class Bug3865\RecursiveClass describes Bug3865\RecursiveClass but the class extends Bug3865\EntityRepository.', $errors[0]->getMessage());
		$this->assertSame(14, $errors[0]->getLine());
	}

	public function testBug5312(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5312.php');
		$this->assertNoErrors($errors);
	}

	public function testBug7110(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7110.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Parameter #1 $s of function Bug7110\takesInt expects int, string given.', $errors[0]->getMessage());
		$this->assertSame(34, $errors[0]->getLine());
	}

	public function testBug8376(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8376.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testAssertDocblock(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/assert-docblock.php');
		$this->assertCount(4, $errors);
		$this->assertSame('Call to method AssertDocblock\A::testInt() with string will always evaluate to false.', $errors[0]->getMessage());
		$this->assertSame(218, $errors[0]->getLine());
		$this->assertSame('Call to method AssertDocblock\A::testNotInt() with string will always evaluate to true.', $errors[1]->getMessage());
		$this->assertSame(224, $errors[1]->getLine());
		$this->assertSame('Call to method AssertDocblock\A::testInt() with int will always evaluate to true.', $errors[2]->getMessage());
		$this->assertSame(232, $errors[2]->getLine());
		$this->assertSame('Call to method AssertDocblock\A::testNotInt() with int will always evaluate to false.', $errors[3]->getMessage());
		$this->assertSame(238, $errors[3]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug12934(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12934.php');
		$this->assertNoErrors($errors);
	}

	public function testPr2030(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/pr-2030.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Foreach key variable $index is never read.', $errors[0]->getMessage());
		$this->assertSame(24, $errors[0]->getLine());
		$this->assertSame('Variable $noteTitle is never read.', $errors[1]->getMessage());
		$this->assertSame(25, $errors[1]->getLine());
		$this->assertSame('Variable $noteSource is never read.', $errors[2]->getMessage());
		$this->assertSame(26, $errors[2]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug8537(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8537.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug7927(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-7927.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Enum case Bug7927\Test::One does not have a value but the enum is backed with the "int" type.', $errors[0]->getMessage());
		$this->assertSame('Enum case Bug7927\Test::Two does not have a value but the enum is backed with the "int" type.', $errors[1]->getMessage());
	}

	public static function getAdditionalConfigFiles(): array
	{
		return [
			__DIR__ . '/../../../conf/bleedingEdge.neon',
			__DIR__ . '/bug-16052.neon',
		];
	}

	public function testBug8004(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8004.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Strict comparison using !== between null and DateTimeInterface|string will always evaluate to true.', $errors[0]->getMessage());
		$this->assertSame(49, $errors[0]->getLine());

		$this->assertSame('Strict comparison using !== between null and DateTimeInterface|string will always evaluate to true.', $errors[1]->getMessage());
		$this->assertSame(59, $errors[1]->getLine());
	}

	public function testSkipCheckNoGenericClasses(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/skip-check-no-generic-classes.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Method SkipCheckNoGenericClasses\Foo::doFoo() has parameter $i with generic class LimitIterator but does not specify its types: TKey, TValue, TIterator', $errors[0]->getMessage());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug8983(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8983.php');
		$this->assertNoErrors($errors);
	}

	public function testBug9008(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9008.php');
		$this->assertNoErrors($errors);
	}

	public function testBug5091(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5091.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13507(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13507.php');
		$this->assertNoErrors($errors);
	}

	public function testBug9459(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9459.php');
		$this->assertCount(1, $errors);
		$this->assertSame('PHPDoc tag @var with type callable(): array<mixed> is not subtype of native type Closure(): array{}.', $errors[0]->getMessage());
	}

	public function testBug9573(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9573.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13978(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13978.php');
		$this->assertNoErrors($errors);
	}

	public function testDiscussion13979(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13979.php');
		$this->assertNoErrors($errors);
	}

	public function testBug9039(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9039.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Constant Bug9039\Test::RULES is unused.', $errors[0]->getMessage());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testDiscussion9053(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/discussion-9053.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13492(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13492.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Variable $customer is never read.', $errors[0]->getMessage());
		$this->assertSame(56, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug9428(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9428.php');
		$this->assertNoErrors($errors);
	}

	public function testIgnoreIdentifiers(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/ignore-identifiers.php');
		$this->assertCount(5, $errors);

		$this->assertSame('No error with identifier wrong.id is reported on line 12.', $errors[0]->getMessage());
		$this->assertSame(12, $errors[0]->getLine());

		$this->assertSame('Undefined variable: $foo', $errors[1]->getMessage());
		$this->assertSame(12, $errors[1]->getLine());

		$this->assertSame('Undefined variable: $bar', $errors[2]->getMessage());
		$this->assertSame(14, $errors[2]->getLine());

		$this->assertSame('Undefined variable: $foo', $errors[3]->getMessage());
		$this->assertSame(14, $errors[3]->getLine());

		$this->assertSame('Undefined variable: $bar', $errors[4]->getMessage());
		$this->assertSame(16, $errors[4]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug9994(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9994.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Negated boolean expression is always false.', $errors[0]->getMessage());
		$this->assertSame('Parameter #2 $callback of function array_filter expects (callable(1|2|3|null): bool)|null, false given.', $errors[1]->getMessage());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug13987(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13987.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13982(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13982.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Call to method class@anonymous/tests/PHPStan/Analyser/data/bug-13982.php:6::test2() on a separate line has no effect.', $errors[0]->getMessage());
		$this->assertSame(15, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug10049(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10049-recursive.php');
		$this->assertCount(5, $errors);
		$this->assertSame('PHPDoc tag @template for class Bug10049Recursive\SimpleEntity cannot have existing class Bug10049Recursive\SimpleEntity as its name.', $errors[0]->getMessage());
		$this->assertSame(8, $errors[0]->getLine());
		$this->assertSame('Type Bug10049Recursive\SimpleEntity in generic type Bug10049Recursive\SimpleEntity<Bug10049Recursive\SimpleEntity> in PHPDoc tag @template Bug10049Recursive\SimpleEntity is not subtype of template type SELF of Bug10049Recursive\SimpleEntity<Bug10049Recursive\SimpleEntity> of class Bug10049Recursive\SimpleEntity.', $errors[1]->getMessage());
		$this->assertSame(8, $errors[1]->getLine());
		$this->assertSame('Method Bug10049Recursive\SimpleEntity::__construct() has parameter $table with generic class Bug10049Recursive\SimpleEntity but does not specify its types: SELF', $errors[2]->getMessage());
		$this->assertSame(13, $errors[2]->getLine());
		$this->assertSame('Type Bug10049Recursive\TestEntity in generic type Bug10049Recursive\SimpleEntity<Bug10049Recursive\TestEntity> in PHPDoc tag @extends is not subtype of template type SELF of Bug10049Recursive\SimpleEntity<Bug10049Recursive\SimpleEntity> of class Bug10049Recursive\SimpleEntity.', $errors[3]->getMessage());
		$this->assertSame(46, $errors[3]->getLine());
		$this->assertSame('Type Bug10049Recursive\AnotherEntity in generic type Bug10049Recursive\SimpleEntity<Bug10049Recursive\AnotherEntity> in PHPDoc tag @extends is not subtype of template type SELF of Bug10049Recursive\SimpleEntity<Bug10049Recursive\SimpleEntity> of class Bug10049Recursive\SimpleEntity.', $errors[4]->getMessage());
		$this->assertSame(59, $errors[4]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug10086(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10086.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.2.0')]
	public function testBug10302(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10302.php');
		$this->assertNoErrors($errors);
	}

	public function testBug10358(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10358.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Cannot use Ns\Foo2 as Foo because the name is already in use on line 6', $errors[0]->getMessage());
		$this->assertSame(6, $errors[0]->getLine());
	}

	public function testBug10509(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10509.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Method Bug10509\Foo::doFoo() has no return type specified.', $errors[0]->getMessage());
		$this->assertSame('PHPDoc tag @return contains unresolvable type.', $errors[1]->getMessage());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug10847(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10847.php');
		// The loop appends to $overloads instead of $processedOverloads.
		$this->assertCount(1, $errors);
		$this->assertSame('Value assigned to $overloads[] is never read.', $errors[0]->getMessage());
		$this->assertSame('assign.unused', $errors[0]->getIdentifier());
		$this->assertSame(159, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug10985(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10985.php');
		$this->assertNoErrors($errors);
	}

	public function testBug11026(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11026.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Variable $a is never read.', $errors[0]->getMessage());
		$this->assertSame(6, $errors[0]->getLine());
	}

	public function testBug10867(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10867.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11147(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11147.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Method Bug11147\RedisAdapter::createConnection() has invalid return type Bug11147\NonExistentClass.', $errors[0]->getMessage());
	}

	public function testBug11292(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11292.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug5597(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-5597.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11511(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11511.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Access to an undefined property object::$bar.', $errors[0]->getMessage());
	}

	public function testBug12214(): void
	{
		// false negative
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12214.php');
		$this->assertNoErrors($errors);
	}

	public function testBug11598(): void
	{
		// false negative
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11598.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Variable $foo is never read.', $errors[0]->getMessage());
		$this->assertSame(9, $errors[0]->getLine());
		$this->assertSame('Variable $foo is never read.', $errors[1]->getMessage());
		$this->assertSame(14, $errors[1]->getLine());
	}

	public function testBug11640(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11640.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug11709(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-11709.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testBug12549(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12549.php');
		$this->assertNoErrors($errors);
	}

	public function testBug12627(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12627.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testBug12949(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12949.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Call to an undefined method object::0().', $errors[0]->getMessage());
		$this->assertSame('Call to an undefined static method object::0().', $errors[1]->getMessage());
		$this->assertSame('Access to undefined constant object::0.', $errors[2]->getMessage());
	}

	public function testBug12979(): void
	{
		// false negative
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12979.php');
		$this->assertNoErrors($errors);
	}

	public function testBug12095(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12095.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13279(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13279.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Parameter #2 $offset of function array_splice expects int, string given.', $errors[0]->getMessage());
	}

	public function testBug13714(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13714.php');
		$this->assertCount(7, $errors);
		$this->assertSame('Function Bug13714\curl_setopt invoked with 3 parameters, 0 required.', $errors[0]->getMessage());
		$this->assertSame('Function Bug13714\curl_setopt_array invoked with 2 parameters, 0 required.', $errors[1]->getMessage());
		$this->assertSame('Function Bug13714\implode invoked with 2 parameters, 0 required.', $errors[2]->getMessage());
		$this->assertSame('Function Bug13714\array_map invoked with 2 parameters, 0 required.', $errors[3]->getMessage());
		$this->assertSame('Function Bug13714\array_filter invoked with 2 parameters, 0 required.', $errors[4]->getMessage());
		$this->assertSame('Function Bug13714\array_walk invoked with 2 parameters, 0 required.', $errors[5]->getMessage());
		$this->assertSame('Function Bug13714\array_find invoked with 2 parameters, 0 required.', $errors[6]->getMessage());
	}

	#[RequiresPhp('>= 8.4.0')]
	public function testBug13980(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13980.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13945(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13945.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13945Two(): void
	{
		// false positive
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13945-2.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug12246(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-12246.php');
		$this->assertCount(4, $errors);
		$this->assertSame('Do-while loop condition is always true.', $errors[0]->getMessage());
		$this->assertSame('Do-while loop condition is always true.', $errors[1]->getMessage());
		$this->assertSame('Do-while loop condition is always true.', $errors[2]->getMessage());
		$this->assertSame('Cannot create callable from the new operator.', $errors[3]->getMessage());
	}

	public function testBigPhpdocArrayShape(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/nsrt/bug-14012b.php');
		$this->assertNoErrors($errors);
	}

	public function testBug14324(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14324.php');
		$this->assertNoErrors($errors);
	}

	public function testBug13801(): void
	{
		// endless loop crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-13801.php');
		$this->assertNoErrors($errors);
	}

	public function testBug8835(): void
	{
		// endless loop crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-8835.php');
		$this->assertNoErrors($errors);
	}

	public function testBug14439(): void
	{
		// endless loop crash with @extends parent<T>
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14439.php');
		$this->assertNoErrors($errors);
	}

	public function testBugInfiniteLoopOnFileTypeMapper(): void
	{
		// endless loop crash on self referencing trait
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-self-referenced-trait/BaseModelUseTrait.php');
		$this->assertCount(0, $errors);
	}

	#[RequiresPhp('>= 8.3.0')]
	public function testBug14501(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14501.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug14542(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14542.php');
		$this->assertNoErrors($errors);
	}

	public function testBug14550(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14550.php');
		$this->assertNotCount(0, $errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPartialFunctionApplicationPositions(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/partial-function-application-positions.php');
		$this->assertNotCount(0, $errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug9746(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9746.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Call to method Bug9746\\HelloWorld::sayHello() on a separate line has no effect.', $errors[0]->getMessage());
		$this->assertSame(9, $errors[0]->getLine());
		$this->assertSame('Cannot combine nullsafe operator with Closure creation.', $errors[1]->getMessage());
		$this->assertSame(9, $errors[1]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testUnknownDefaultValueNamedArguments(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/unknown-default-value-named-arguments.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Argument #1 ($min) must be passed explicitly, because the default value is not known.', $errors[0]->getMessage());
		$this->assertSame(7, $errors[0]->getLine());
		$this->assertSame('Argument #1 ($min) must be passed explicitly, because the default value is not known.', $errors[1]->getMessage());
		$this->assertSame(8, $errors[1]->getLine());
		$this->assertSame('Argument #2 ($close) must be passed explicitly, because the default value is not known.', $errors[2]->getMessage());
		$this->assertSame(9, $errors[2]->getLine());
	}

	public function testBug15364(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15364.php');
		if (PHP_VERSION_ID >= 80600) {
			$this->assertCount(0, $errors);
			return;
		}

		$this->assertCount(1, $errors);
		$this->assertSame('Partial function application is supported only on PHP 8.6 and later.', $errors[0]->getMessage());
		$this->assertSame(8, $errors[0]->getLine());
	}

	public function testBug14596(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14596.php');
		$this->assertNotCount(0, $errors);
	}

	public function testBug9172(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-9172.php');
		$this->assertNotCount(0, $errors);
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testPr5880(): void
	{
		// endless loop
		$errors = $this->runAnalyse(__DIR__ . '/data/pr-5880.php');
		$this->assertNoErrors($errors);
	}

	public function testBug14707(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-14707.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15003(): void
	{
		// crash
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15003.php');
		$this->assertNoErrors($errors);
	}

	public function testVariableVariableInDisjunction(): void
	{
		// crash - a variable whose name is an expression is tracked on the scope,
		// but the scope-state read did not look for it among the tracked expressions
		//
		// The reported errors are the sound consequence of `$$n = $o` possibly
		// writing to $n itself (it does when $n === 'n'), which widens $n to
		// string|Foo|null and makes the name of every later $$n non-stringable.
		$errors = $this->runAnalyse(__DIR__ . '/data/variable-variable-disjunction.php');
		$this->assertCount(4, $errors);
		foreach ($errors as $error) {
			$this->assertSame(
				'Variable variable name must be a string, but string|VariableVariableDisjunction\\Foo|null was given.',
				$error->getMessage(),
			);
		}
		$this->assertSame([14, 14, 14, 15], array_map(static fn (Error $error): ?int => $error->getLine(), $errors));
	}

	public function testBug15252(): void
	{
		// name resolution errors in another file must not be reported as parse errors of this file
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15252.php');
		$this->assertCount(4, $errors);
		$this->assertSame('Instantiated class Bug15252\Helper not found.', $errors[0]->getMessage());
		$this->assertSame(10, $errors[0]->getLine());
		$this->assertSame('Call to method name() on an unknown class Bug15252\Helper.', $errors[1]->getMessage());
		$this->assertSame(12, $errors[1]->getLine());
		$this->assertSame('Instantiated class Bug15252\InvalidName not found.', $errors[2]->getMessage());
		$this->assertSame(17, $errors[2]->getLine());
		$this->assertSame('Call to method name() on an unknown class Bug15252\InvalidName.', $errors[3]->getMessage());
		$this->assertSame(19, $errors[3]->getLine());
	}

	public function testBug15252Trait(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15252-trait-user.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Class Bug15252\TraitUser uses unknown trait Bug15252\HelperTrait.', $errors[0]->getMessage());
		$this->assertSame(8, $errors[0]->getLine());
		$this->assertSame('Call to an undefined method Bug15252\TraitUser::name().', $errors[1]->getMessage());
		$this->assertSame(12, $errors[1]->getLine());
	}

	public function testBug15252AnalysedFileWithDuplicateAlias(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15252-helper.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Cannot use Ns\Foo2 as Foo because the name is already in use on line 6', $errors[0]->getMessage());
		$this->assertSame(6, $errors[0]->getLine());
	}

	public function testBug15252AnalysedFileWithInvalidClassName(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15252-invalid-name.php');
		$this->assertCount(1, $errors);
		$this->assertSame("'\\self' is an invalid class name on line 10", $errors[0]->getMessage());
		$this->assertSame(10, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.1.0')]
	public function testBug15310(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15310.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Function Bug15310\\reproduce() return type with generic class Bug15310\\ExampleType does not specify its types: TValue', $errors[0]->getMessage());
		$this->assertSame(39, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15331(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15331.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15520(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15520.php');
		$expected = [
			['Access to an undefined property Bug15520\\Presenter::$undefinedProperty.', 20],
			['Binary operation "+" between 1 and \'x\' results in an error.', 20],
			['Call to an undefined method Bug15520\\Presenter::undefinedMethod().', 20],
			['Method Bug15520\\Category::imageFor() invoked with 2 parameters, 1 required.', 20],
			['Call to an undefined method Bug15520\\Presenter::undefinedWhile().', 33],
			['Call to an undefined method Bug15520\\Presenter::undefinedDoWhile().', 46],
			['Call to an undefined method Bug15520\\Presenter::undefinedFor().', 59],
			['Call to an undefined method Bug15520\\Presenter::undefinedInClosure().', 74],
			['Call to an undefined method Bug15520\\Presenter::undefinedInArrowFunction().', 76],
			['Call to an undefined method Bug15520\\Presenter::undefinedInPropertyName().', 90],
			['Call to an undefined method Bug15520\\Presenter::undefinedInNested().', 104],
			['Call to an undefined method Bug15520\\Presenter::undefinedInMethodName().', 105],
		];
		$this->assertCount(count($expected), $errors);
		foreach ($expected as $i => [$message, $line]) {
			$this->assertSame($message, $errors[$i]->getMessage());
			$this->assertSame($line, $errors[$i]->getLine());
		}
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15754(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15754.php');
		$this->assertCount(2, $errors);
		$this->assertSame('Value assigned to variable $s is never read.', $errors[0]->getMessage());
		$this->assertSame(5, $errors[0]->getLine());
		$this->assertSame('Parameter #1 $string of function strlen expects string, int<1, max>|string given.', $errors[1]->getMessage());
		$this->assertSame(23, $errors[1]->getLine());
	}

	public function testBug10660(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-10660.php');
		$this->assertNoErrors($errors);
	}

	public function testBug16020(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-16020.php');
		$this->assertCount(16, $errors);
		for ($i = 1; $i <= 15; $i++) {
			$this->assertSame(sprintf('Property Bug16020\\Child::$p%d is never read, only written.', $i), $errors[$i - 1]->getMessage());
			$this->assertSame($i + 11, $errors[$i - 1]->getLine());
		}
		$this->assertSame('Value assigned to $body[$key] is never read.', $errors[15]->getMessage());
		$this->assertSame(32, $errors[15]->getLine());
	}

	public function testReflectionMethodOfClassStringOfNonExistentClass(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/reflection-method-of-class-string-of-non-existent-class.php');
		$this->assertCount(1, $errors);
		$this->assertSame('Parameter $object of function ReflectionMethodOfClassStringOfNonExistentClass\\inspect() has invalid type ReflectionMethodOfClassStringOfNonExistentClass\\DoesNotExist.', $errors[0]->getMessage());
		$this->assertSame(5, $errors[0]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug15959(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-15959.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Function Bug15959\\bar() has parameter $data with no value type specified in iterable type array.', $errors[0]->getMessage());
		$this->assertSame(7, $errors[0]->getLine());
		$this->assertSame('Function Bug15959\\foo() has parameter $items with no value type specified in iterable type array.', $errors[1]->getMessage());
		$this->assertSame(12, $errors[1]->getLine());
		$this->assertSame('Foreach value variable $item is never read.', $errors[2]->getMessage());
		$this->assertSame(16, $errors[2]->getLine());
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug16011(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-16011.php');
		$this->assertNoErrors($errors);
	}

	#[RequiresPhp('>= 8.0.0')]
	public function testBug16108(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-16108.php');
		$this->assertNoErrors($errors);
	}

	// a fresh process: the crash needs the TemplateTypeVariance singletons created in this analysis' order.
	// PHPUnit 9 reads the annotation and would otherwise re-include every file the parent process loaded,
	// fixtures that fail to load on purpose among them; PHPUnit 10+ does not preserve global state by default
	/**
	 * @preserveGlobalState disabled
	 */
	#[RunInSeparateProcess]
	public function testBug16052(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/bug-16052.php');
		$this->assertNoErrors($errors);
	}

	public function testDeclareStrictTypesInMethod(): void
	{
		$errors = $this->runAnalyse(__DIR__ . '/data/declare-strict-types-in-method.php');
		$this->assertCount(3, $errors);
		$this->assertSame('Declare strict_types must be the very first statement.', $errors[0]->getMessage());
		$this->assertSame(10, $errors[0]->getLine());
		$this->assertSame('Declare strict_types must be the very first statement.', $errors[1]->getMessage());
		$this->assertSame(15, $errors[1]->getLine());
		$this->assertSame('Method DeclareStrictTypesInMethod\Foo::doBar() should return int but return statement is missing.', $errors[2]->getMessage());
		$this->assertSame(15, $errors[2]->getLine());
	}

	/**
	 * @param string[]|null $allAnalysedFiles
	 * @return list<Error>
	 */
	private function runAnalyse(string $file, ?array $allAnalysedFiles = null): array
	{
		$file = $this->getFileHelper()->normalizePath($file);

		$analyser = self::getContainer()->getByType(Analyser::class);
		$finalizer = self::getContainer()->getByType(AnalyserResultFinalizer::class);
		$errors = $finalizer->finalize(
			$analyser->analyse([$file], null, null, true, $allAnalysedFiles),
			false,
			true,
		)->getErrors();
		foreach ($errors as $error) {
			$this->assertSame($file, $error->getFilePath());
		}

		return $errors;
	}

}
