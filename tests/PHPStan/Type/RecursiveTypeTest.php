<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Broker\ClassNotFoundException;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\ClassMemberAccessAnswerer;
use PHPStan\Reflection\MissingConstantFromReflectionException;
use PHPStan\Reflection\MissingMethodFromReflectionException;
use PHPStan\Reflection\MissingPropertyFromReflectionException;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\ShouldNotHappenException;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use function array_map;
use function sprintf;

class RecursiveTypeTest extends PHPStanTestCase
{

	private const RECURSIVE_TYPES = [
		'__recursive<array<string, string|__recursion>>',
		'__recursive<array{value: int, children: list<__recursion>}>',
		'__recursive<array<int|__recursive<array<string, string|__recursion>>|__recursion>>',
		'__recursive<list<__recursion>>',
		'__recursive<non-empty-array<int, __recursion|null>>',
		'__recursive<iterable<__recursion|int>>',
		'__recursive<callable(__recursion): __recursion>',
		'__recursive<object{next: __recursion|null}>',
		'__recursive<array<string, string|__recursion>>&non-empty-array',
		'__recursive<array<string, string|__recursion>>|false',
		// no value ends, so it has none, like never
		'__recursive<array{a: array{a: __recursion, b: list<null>}, b: array{a: int, b: __recursion}}>',
		'__recursive<array{a: __recursion, b: array{a: __recursion, b: __recursion}|array{a: __recursive<list<null>>, b: string|__recursion}|int}>',
	];

	/**
	 * @return iterable<array{string}>
	 */
	public static function dataRecursiveTypes(): iterable
	{
		foreach (self::RECURSIVE_TYPES as $type) {
			yield $type => [$type];
		}
	}

	/**
	 * Rules and extensions read types through the Type API without knowing that a type
	 * contains itself, so every method has to return on a recursive type, and on
	 * a recursive type compared with another one.
	 */
	#[DataProvider('dataRecursiveTypes')]
	public function testEveryMethodReturns(string $typeString): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $resolver->resolve($typeString);
		$others = array_map(static fn (string $other): Type => $resolver->resolve($other), [
			...self::RECURSIVE_TYPES,
			'mixed',
			'int',
			'array<string, mixed>',
			'array{a: array{b: string}}',
			'array<int|array<string|array<int|array<string|array<int|array<string>>>>>>',
			'array{a: list<string>, b: null}',
			'array{a: null, b: string}',
		]);
		$others[] = $type;

		foreach ((new ReflectionClass(Type::class))->getMethods() as $method) {
			$takesType = false;
			foreach ($method->getParameters() as $parameter) {
				$parameterType = $parameter->getType();
				if (!($parameterType instanceof ReflectionNamedType) || $parameterType->getName() !== Type::class) {
					continue;
				}

				$takesType = true;
			}
			foreach ($takesType ? $others : [$type] as $other) {
				$arguments = $this->createArguments($method, $other);
				if ($arguments === null) {
					continue 2;
				}

				$this->callMethod($type, $method, $arguments);
			}
		}

		foreach ($others as $other) {
			TypeCombinator::union($type, $other);
			TypeCombinator::intersect($type, $other);
			TypeCombinator::remove($type, $other);
			TypeCombinator::widen(TypeCombinator::union($type, $other));
			VerbosityLevel::getRecommendedLevelByType($type, $other);
			$other->isSuperTypeOf($type);
			$other->accepts($type, true);
			$other->inferTemplateTypes($type);
		}
		TypeUtils::flattenTypes($type);
		TypeUtils::resolveLateResolvableTypes($type);

		$this->assertTrue($type->isSuperTypeOf($type)->yes(), $typeString);
		$this->assertTrue($type->equals($resolver->resolve($typeString)), $typeString);
	}

	/**
	 * @param list<mixed> $arguments
	 */
	private function callMethod(Type $type, ReflectionMethod $method, array $arguments): void
	{
		try {
			(new ReflectionMethod($type, $method->getName()))->invokeArgs($type, $arguments);
		} catch (MissingPropertyFromReflectionException | MissingMethodFromReflectionException | MissingConstantFromReflectionException | ClassNotFoundException) {
			// the type has no such member, which the has*() methods tell
		} catch (ShouldNotHappenException) {
			// called without the has*() or is*() method that has to come first
		}
	}

	/**
	 * @return iterable<string, array{string, string, string|null}>
	 */
	public static function dataFromRepetition(): iterable
	{
		yield 'nested in itself' => [
			'array{value: int, next: null}',
			'array{value: int, next: array{value: int, next: null}|null}',
			'__recursive<array{value: int, next: __recursion|null}(unordered)>',
		];
		yield 'nested twice' => [
			'array{array{1}}',
			'array{array{1|array{array{1}}}}',
			'__recursive<array{array{1|__recursion}}>',
		];
		yield 'a scalar' => [
			'1',
			'1|array{1}',
			null,
		];
		yield 'an empty array that is a value of its own' => [
			'array{}',
			'array{}|array{array{0, 1, array{}}}',
			null,
		];
		yield 'holds the previous value only partly' => [
			'int',
			'array{x: int}',
			null,
		];
		yield 'holds the previous value only next to something else' => [
			'array{a: int}',
			'array{a: array{a: int}|string}',
			null,
		];
		yield 'does not hold the previous value' => [
			'array{value: int, previous: null}',
			'array{value: int, previous: int}',
			null,
		];
	}

	#[DataProvider('dataFromRepetition')]
	public function testFromRepetition(string $previous, string $next, ?string $expected): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$recursiveType = RecursiveType::fromRepetition($resolver->resolve($previous), $resolver->resolve($next));
		$this->assertSame($expected, $recursiveType?->describe(VerbosityLevel::cache()));
	}

	public function testFromRepetitionNextToAnotherOne(): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$inner = RecursiveType::fromRepetition(
			$resolver->resolve('array{cell: int, next: null}'),
			$resolver->resolve('array{cell: int, next: array{cell: int, next: null}|null}'),
		);
		$this->assertNotNull($inner);

		// the references of the new type do not get bound by the one it holds
		$previous = new ConstantArrayType([new ConstantStringType('cells'), new ConstantStringType('next')], [$inner, new NullType()]);
		$next = new ConstantArrayType([new ConstantStringType('cells'), new ConstantStringType('next')], [$inner, TypeCombinator::union($previous, new NullType())]);
		$this->assertSame(
			'__recursive<array{cells: __recursive<array{cell: int, next: __recursion|null}(unordered)>, next: __recursion|null}>',
			RecursiveType::fromRepetition($previous, $next)?->describe(VerbosityLevel::cache()),
		);
	}

	/**
	 * @return iterable<string, array{string, string, string|null}>
	 */
	public static function dataFromNestedShapes(): iterable
	{
		yield 'one shape in another' => ['array{0}', 'array{array{0}}', '__recursive<array{0|__recursion}>'];
		yield 'shapes of every pass' => ['array{array{0}}|array{0}', 'array{array{array{0}}}', '__recursive<array{0|__recursion}>'];
		yield 'what an earlier pass folded' => ['__recursive<array{0|__recursion}>', 'array{__recursive<array{0|__recursion}>}', '__recursive<array{0|__recursion}>'];
		yield 'next to another shape' => ['__recursive<array{0|__recursion}>|array{1}', 'array{__recursive<array{0|__recursion}>}', '__recursive<array{0|__recursion}|array{1}>'];
		yield 'the same keys in another order' => ['array{a: 0, b: 1}', 'array{b: array{a: 0, b: 1}, a: 0}', '__recursive<array{a: 0, b: 1|__recursion}>'];
		yield 'in a shape with other keys' => ['array{a: 0}', 'array{b: array{a: 0}}', '__recursive<array{a: 0}|array{b: __recursion}>'];
		yield 'where the nesting ends' => ['array{x: 1, n: null}', 'array{x: 1, n: array{x: 1, n: null}|null}', '__recursive<array{x: 1, n: __recursion|null}>'];
		yield 'next to a value of the nested shape' => ['array{0}', 'array{array{0}|null}', '__recursive<array{0|__recursion|null}>'];
		yield 'with a key more' => ['array{array{0}}', "array{array{array{0}}, 'x'}", "__recursive<array{0: 0|__recursion, 1?: 'x'}>"];
		yield 'next to a scalar' => ['array{0}', 'array{array{0}}|int', '__recursive<array{__recursion}|int>'];
		yield 'empty arrays all the way down' => ['array{}|array{array{}}', 'array{array{array{}}}', '__recursive<array{}|array{__recursion}>'];

		yield 'an empty array is where nesting ends, not a sign of it' => ['array{}', 'array{array{}}', null];
		yield 'a list collecting pairs' => ['array{array{string, int}}', 'array{0: array{string, int}, 1?: array{string, int}}', null];
		yield 'not nested' => ['array{0}', 'array{1}', null];
		yield 'widened before' => ['array{0}|list<int>', 'array{array{0}}', null];
		yield 'widened now' => ['array{0}', 'array{array{0}}|list<int>', null];
	}

	#[DataProvider('dataFromNestedShapes')]
	public function testFromNestedShapes(string $previous, string $next, ?string $expected): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$previousType = $resolver->resolve($previous);
		$nextType = $resolver->resolve($next);
		$recursiveType = RecursiveType::fromNestedShapes($previousType, $nextType);
		$this->assertSame($expected, $recursiveType?->describe(VerbosityLevel::precise()));
		if ($recursiveType === null) {
			return;
		}

		$this->assertTrue($recursiveType->isSuperTypeOf($previousType)->yes());
		$this->assertTrue($recursiveType->isSuperTypeOf($nextType)->yes());
	}

	/**
	 * @return iterable<string, array{string, string, string, string}>
	 */
	public static function dataDescribe(): iterable
	{
		yield 'one recursive type' => [
			'__recursive<array<string, string|__recursion>>',
			'array<string, *RECURSION*|string>',
			'__recursive<array<string, __recursion|string>>',
			'__recursive<array<string, __recursion|string>>',
		];
		yield 'a shape' => [
			'__recursive<array{value: int, next: __recursion|null}>',
			'array{value: int, next: *RECURSION*|null}',
			'__recursive<array{value: int, next: __recursion|null}>',
			'__recursive<array{value: int, next: __recursion|null}(unordered)>',
		];
		yield 'one in another one, referring to both' => [
			'__recursive<array<int, __recursive<array<string, __recursion|__recursion<2>|int>>>>',
			'array<int, array<string, *RECURSION*|int>>',
			'__recursive<array<int, __recursive<array<string, __recursion|__recursion<2>|int>>>>',
			'__recursive<array<int, __recursive<array<string, __recursion|__recursion<2>|int>>>>',
		];
	}

	/** Error messages show where a type repeats, a precise description which part repeats. */
	#[DataProvider('dataDescribe')]
	public function testDescribe(string $typeString, string $value, string $precise, string $cache): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $resolver->resolve($typeString);
		$this->assertSame($value, $type->describe(VerbosityLevel::value()));
		$this->assertSame($precise, $type->describe(VerbosityLevel::precise()));
		$this->assertSame($cache, $type->describe(VerbosityLevel::cache()));
		$this->assertSame($precise, $resolver->resolve($precise)->describe(VerbosityLevel::precise()));
	}

	/**
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function dataIntersectedReference(): iterable
	{
		yield 'non-empty values' => [
			'__recursive<array<string, (__recursion&non-empty-array)|string>>',
			'array<string, non-empty-array<string, non-empty-array<string, string>|string>|string>',
			'array{a: array{}}',
		];
		yield 'a non-empty next node' => [
			'__recursive<array{value: int, next: (__recursion&non-empty-array)|null}>',
			'array{value: int, next: array{value: int, next: null}|null}',
			'array{value: int, next: array{}}',
		];
		yield 'non-empty lists' => [
			'__recursive<list<(__recursion&non-empty-list)|int>>',
			'list<non-empty-list<non-empty-list<int>|int>|int>',
			'array{array{}}',
		];
	}

	/** A reference keeps what it is intersected with, which it is not known to be until it is bound. */
	#[DataProvider('dataIntersectedReference')]
	public function testIntersectedReference(string $typeString, string $accepted, string $rejected): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $resolver->resolve($typeString);
		$this->assertInstanceOf(RecursiveType::class, $type, $type->describe(VerbosityLevel::precise()));
		$this->assertTrue($type->isSuperTypeOf($resolver->resolve($accepted))->yes(), $type->describe(VerbosityLevel::precise()));
		$this->assertTrue($type->isSuperTypeOf($resolver->resolve($rejected))->no(), $type->describe(VerbosityLevel::precise()));
		$this->assertTrue($type->equals($resolver->resolve($type->describe(VerbosityLevel::precise()))));
	}

	public function testCreate(): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$tree = RecursiveType::create(static fn (Type $self): Type => new ArrayType(new StringType(), TypeCombinator::union(new StringType(), $self)));
		$this->assertSame('__recursive<array<string, __recursion|string>>', $tree->describe(VerbosityLevel::precise()));
		$this->assertTrue($tree->isSuperTypeOf($resolver->resolve('array<string, array<string, string>|string>'))->yes());
		$this->assertTrue($tree->isSuperTypeOf($resolver->resolve('__recursive<array<string, string|__recursion>>'))->yes());
		$this->assertFalse($tree->isSuperTypeOf($resolver->resolve('array<string, array<string, int>>'))->yes());

		// two types built the same way are the same type
		$this->assertTrue($tree->equals(RecursiveType::create(static fn (Type $self): Type => new ArrayType(new StringType(), TypeCombinator::union(new StringType(), $self)))));

		// one built in another one refers to itself, not to the outer one
		$nested = RecursiveType::create(static fn (Type $outer): Type => new ArrayType(new IntegerType(), RecursiveType::create(
			static fn (Type $inner): Type => new ArrayType(new StringType(), TypeCombinator::union($inner, $outer, new IntegerType())),
		)));
		$this->assertSame('__recursive<array<int, __recursive<array<string, __recursion|__recursion<2>|int>>>>', $nested->describe(VerbosityLevel::precise()));

		// a body without the type in it is just the body
		$this->assertSame('int', RecursiveType::create(static fn (Type $self): Type => new IntegerType())->describe(VerbosityLevel::precise()));
	}

	public function testEqualsWithItselfInItsBody(): void
	{
		// like mutually recursive aliases resolve: Node contains Group, whose body contains a whole Node,
		// as in array<int, Group|Node> and array<string, Group|Node>
		$build = static function (): Type {
			$group = new RecursiveType(new ArrayType(new StringType(), new UnionType([
				new RecursiveTypeReference('Group', 'Group'),
				new RecursiveType(new ArrayType(new IntegerType(), new UnionType([
					new RecursiveTypeReference('Group', 'Group'),
					new RecursiveTypeReference('Node', 'Node'),
				])), 'Node', 'Node'),
			])), 'Group', 'Group');

			return new RecursiveType(new ArrayType(new IntegerType(), new UnionType([
				$group,
				new RecursiveTypeReference('Node', 'Node'),
			])), 'Node', 'Node');
		};

		$this->assertTrue($build()->equals($build()));
	}

	public function testCreateUnguarded(): void
	{
		$this->expectException(ShouldNotHappenException::class);
		RecursiveType::create(static fn (Type $self): Type => TypeCombinator::union($self, new IntegerType()));
	}

	/**
	 * @return iterable<string, array{string, string, TrinaryLogic}>
	 */
	public static function dataIsSuperTypeOfAnotherShape(): iterable
	{
		$list = '__recursive<array{kind: string, next: __recursion|null}>';
		$nullableList = '__recursive<array{kind: string, next: __recursion}|null>';
		yield 'the same values, null at the top on one side' => [$list . '|null', $nullableList, TrinaryLogic::createYes()];
		yield 'one step of the other one' => [$list, sprintf('array{kind: string, next: %s}', $nullableList), TrinaryLogic::createYes()];
		yield 'with a value the other one does not have' => [$list, $nullableList, TrinaryLogic::createMaybe()];
		yield 'with a kind the other one does not have' => [$list . '|null', '__recursive<array{kind: int, next: __recursion}|null>', TrinaryLogic::createMaybe()];
	}

	/** Two recursive types with the same values compare like that whatever level holds their union. */
	#[DataProvider('dataIsSuperTypeOfAnotherShape')]
	public function testIsSuperTypeOfAnotherShape(string $type, string $other, TrinaryLogic $expected): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$this->assertSame(
			$expected->describe(),
			$resolver->resolve($type)->isSuperTypeOf($resolver->resolve($other))->result->describe(),
		);
	}

	/**
	 * @return iterable<string, array{string, string, TrinaryLogic, list<string>}>
	 */
	public static function dataAccepts(): iterable
	{
		$tree = '__recursive<array<string, string|__recursion>>';
		yield 'nested values' => [$tree, "array{a: array{b: 'c'}}", TrinaryLogic::createYes(), []];
		yield 'a wrong value deep down' => [$tree, 'array{a: array{b: 1}}', TrinaryLogic::createNo(), []];
		yield 'itself' => [$tree, $tree, TrinaryLogic::createYes(), []];
		yield 'a narrower recursive type' => [$tree, "__recursive<array<string, 'x'|__recursion>>", TrinaryLogic::createYes(), []];
		yield 'a recursive type sharing only the empty arrays' => [$tree, '__recursive<array<string, int|__recursion>>', TrinaryLogic::createMaybe(), []];
		yield 'a recursive type with other keys' => [$tree, '__recursive<array<int, string|__recursion>>', TrinaryLogic::createNo(), []];
		yield 'never' => [$tree, 'never', TrinaryLogic::createYes(), []];
		yield 'not an array' => [$tree, 'string', TrinaryLogic::createNo(), []];

		// the recursive type is the accepted one
		yield 'by its keys and any values' => ['array<string, mixed>', $tree, TrinaryLogic::createYes(), []];
		yield 'by an iterable' => ['iterable<string, mixed>', $tree, TrinaryLogic::createYes(), []];
		yield 'by its values one level deep' => ['array<string, string>', $tree, TrinaryLogic::createMaybe(), []];
		yield 'by its values two levels deep' => ['array<string, string|array<string, string>>', $tree, TrinaryLogic::createMaybe(), []];
		yield 'by other keys' => ['array<int, mixed>', $tree, TrinaryLogic::createNo(), []];
		yield 'by a string' => ['string', $tree, TrinaryLogic::createNo(), []];

		$list = '__recursive<array{value: int, next: __recursion|null}>';
		yield 'a wrong value in the next node' => [
			$list,
			"array{value: 1, next: array{value: 'x', next: null}}",
			TrinaryLogic::createNo(),
			["Offset 'next' (array{value: int, next: *RECURSION*|null}|null) does not accept type array{value: 'x', next: null}: Type #1 from the union: Offset 'value' (int) does not accept type string."],
		];
		yield 'two right nodes' => [$list, 'array{value: 1, next: array{value: 2, next: null}}', TrinaryLogic::createYes(), []];
		yield 'by its first node' => ['array{value: int, next: mixed}', $list, TrinaryLogic::createYes(), []];
		yield 'by a wrong first node' => ['array{value: string, next: mixed}', $list, TrinaryLogic::createNo(), ["Offset 'value' (string) does not accept type int."]];
	}

	/**
	 * A recursive type accepts like the arrays it stands for, as a parameter type and as
	 * an argument, and with strict types the same as without: array values are not coerced.
	 *
	 * @param list<string> $reasons
	 */
	#[DataProvider('dataAccepts')]
	public function testAccepts(string $acceptingType, string $acceptedType, TrinaryLogic $expected, array $reasons): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		foreach ([true, false] as $strictTypes) {
			$result = $resolver->resolve($acceptingType)->accepts($resolver->resolve($acceptedType), $strictTypes);
			$this->assertSame($expected->describe(), $result->result->describe(), $strictTypes ? 'strict' : 'not strict');
			$this->assertSame($reasons, $result->reasons);
		}
	}

	/**
	 * Comparing x with y compares their inner types assuming x holds y, which it
	 * then does not. The inner comparison is asked again later on its own, and has
	 * to be computed again rather than answer what it did under the assumption.
	 */
	public function testComparisonUnderAnAssumptionThatFails(): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$x = $resolver->resolve('__recursive<array{c: __recursive<array{x: __recursion<2>, y: __recursion|null}>, k: int}|null>');
		$y = $resolver->resolve('__recursive<array{c: __recursive<array{x: __recursion<2>, y: __recursion|null}>, k: string}|null>');
		$this->assertInstanceOf(RecursiveType::class, $x);
		$this->assertInstanceOf(RecursiveType::class, $y);
		$xInner = TypeCombinator::removeNull($x->unfold())->getOffsetValueType(new ConstantStringType('c'));
		$yInner = TypeCombinator::removeNull($y->unfold())->getOffsetValueType(new ConstantStringType('c'));
		$this->assertSame('Maybe', $xInner->isSuperTypeOf($yInner)->result->describe());

		$shape = static fn (Type $a, int $t, Type $z): Type => new ConstantArrayType(
			[new ConstantStringType('a'), new ConstantStringType('b'), new ConstantStringType('t'), new ConstantStringType('z')],
			[$a, $a === $y ? $yInner : $xInner, new ConstantIntegerType($t), TypeCombinator::union($z, new NullType())],
		);
		// the first member compares x with y, the second one only their inner types
		$holding = RecursiveType::create(static fn (Type $self): Type => TypeCombinator::union($shape($x, 1, $self), $shape(new MixedType(), 2, $self)));
		$held = RecursiveType::create(static fn (Type $self): Type => $shape($y, 2, $self));
		$this->assertSame('Maybe', $holding->isSuperTypeOf($held)->result->describe());
	}

	/**
	 * @return iterable<string, array{string, TrinaryLogic}>
	 */
	public static function dataIsSubTypeOf(): iterable
	{
		yield 'itself' => ['__recursive<array<int|__recursion>>', TrinaryLogic::createYes()];
		yield 'any array' => ['array', TrinaryLogic::createYes()];
		yield 'its values one level deep' => ['array<int, int>', TrinaryLogic::createMaybe()];
		yield 'a non-empty array' => ['non-empty-array', TrinaryLogic::createMaybe()];
		yield 'a string' => ['string', TrinaryLogic::createNo()];
	}

	/** Like the arrays it stands for, as in `array<int|array<int|array<int|array<mixed>>>>`. */
	#[DataProvider('dataIsSubTypeOf')]
	public function testIsSubTypeOf(string $otherType, TrinaryLogic $expected): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$type = $resolver->resolve('__recursive<array<int|__recursion>>');
		$this->assertInstanceOf(CompoundType::class, $type);
		$this->assertSame($expected->describe(), $type->isSubTypeOf($resolver->resolve($otherType))->result->describe());
		$this->assertSame($expected->describe(), $resolver->resolve($otherType)->isSuperTypeOf($type)->result->describe());
	}

	public function testTraverse(): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$tree = $resolver->resolve('__recursive<array<int|__recursion>>');

		// the references in the new body still refer to the new type
		$strings = TypeTraverser::map($tree, static fn (Type $type, callable $traverse): Type => $type->isInteger()->yes() ? new StringType() : $traverse($type));
		$this->assertSame('__recursive<array<__recursion|string>>', $strings->describe(VerbosityLevel::precise()));
		$this->assertTrue($strings->isSuperTypeOf($resolver->resolve("array{array{'a'}}"))->yes());

		// without its references it is only its body
		$flat = TypeTraverser::map($tree, static fn (Type $type, callable $traverse): Type => $type instanceof RecursiveTypeReference ? new NullType() : $traverse($type));
		$this->assertSame('array<int|null>', $flat->describe(VerbosityLevel::precise()));

		$this->assertSame(
			'__recursive<array<1|__recursion>>',
			SimultaneousTypeTraverser::map($tree, $resolver->resolve('__recursive<array<1|__recursion>>'), static fn (Type $left, Type $right, callable $traverse): Type => $left->isInteger()->yes() ? $right : $traverse($left, $right))->describe(VerbosityLevel::precise()),
		);
		// against a type that is not recursive, nothing lines up with the body
		$this->assertSame(
			'__recursive<array<__recursion|int>>',
			SimultaneousTypeTraverser::map($tree, $resolver->resolve('array<1>'), static fn (Type $left, Type $right, callable $traverse): Type => $left->isInteger()->yes() ? $right : $traverse($left, $right))->describe(VerbosityLevel::precise()),
		);
	}

	public function testBodyQueries(): void
	{
		$resolver = self::getContainer()->getByType(TypeStringResolver::class);
		$this->assertSame(
			'__recursive<non-empty-array<string, __recursion|string|null>>',
			$resolver->resolve("__recursive<array{kind: 'a', next: __recursion|null}>")->generalize(GeneralizePrecision::lessSpecific())->describe(VerbosityLevel::precise()),
		);
		$this->assertSame(['stdClass'], $resolver->resolve('__recursive<array<\\stdClass|__recursion>>')->getReferencedClasses());
		$this->assertSame([], $resolver->resolve('__recursive<array{0|__recursion}>')->getFiniteTypes());
	}

	/**
	 * @return list<mixed>|null
	 */
	private function createArguments(ReflectionMethod $method, Type $type): ?array
	{
		$arguments = [];
		foreach ($method->getParameters() as $parameter) {
			$parameterType = $parameter->getType();
			if (!$parameterType instanceof ReflectionNamedType) {
				return null;
			}
			switch ($parameterType->getName()) {
				case Type::class:
					$arguments[] = $type;
					break;
				case 'bool':
					$arguments[] = true;
					break;
				case 'string':
					$arguments[] = 'a';
					break;
				case 'int':
					$arguments[] = 0;
					break;
				case 'callable':
					$arguments[] = $method->getName() === 'traverseSimultaneously'
						? static fn (Type $left, Type $right): Type => $left
						: static fn (Type $type): Type => $type;
					break;
				case VerbosityLevel::class:
					$arguments[] = VerbosityLevel::precise();
					break;
				case ClassMemberAccessAnswerer::class:
					$arguments[] = new OutOfClassScope();
					break;
				case TrinaryLogic::class:
					$arguments[] = TrinaryLogic::createMaybe();
					break;
				case PhpVersion::class:
					$arguments[] = new PhpVersion(80400);
					break;
				case ReflectionProvider::class:
					$arguments[] = self::createReflectionProvider();
					break;
				case TemplateTypeVariance::class:
					$arguments[] = TemplateTypeVariance::createCovariant();
					break;
				case NativeTypePosition::class:
					$arguments[] = NativeTypePosition::parameter(new PhpVersion(80400));
					break;
				case GeneralizePrecision::class:
					$arguments[] = GeneralizePrecision::lessSpecific();
					break;
				default:
					$this->fail(sprintf('Unknown parameter type %s of %s()', $parameterType->getName(), $method->getName()));
			}
		}

		return $arguments;
	}

}
