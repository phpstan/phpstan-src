<?php declare(strict_types = 1);

namespace PHPStan\Benchmark;

use LogicException;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\ScratchDirectory;

final class IntersectionTypeAcceptsBench
{

	private ?IntersectionType $acceptingType = null;

	private ?Type $acceptedType = null;

	public function __construct(private ScratchDirectory $scratch)
	{
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function shapeCounts(): iterable
	{
		foreach ([16, 64] as $shapes) {
			yield 'shapes-' . $shapes => [$shapes];
		}
	}

	#[Before]
	public function boot(int $shapes): void
	{
		BenchContainer::create($this->scratch);
		(new IntersectionType([new ArrayType(new IntegerType(), self::shapes('warmup', 2)), new NonEmptyArrayType()]))->accepts(self::nonEmptyArrayOfStrings(), true);

		$this->acceptingType = new IntersectionType([new ArrayType(new IntegerType(), self::shapes('k', $shapes)), new NonEmptyArrayType()]);
		$this->acceptedType = self::nonEmptyArrayOfStrings();
	}

	/**
	 * A non-empty array of a union of array shapes does not accept a non-empty array of strings.
	 * Neither is a list and both are non-empty, so the answer gains no reason that describes them.
	 */
	#[DataProvider(method: 'shapeCounts')]
	#[ExpectedFor(dataSet: 'shapes-16', instructions: '4.431M', cycles: '6.827M', memory: '77.97KiB')]
	#[ExpectedFor(dataSet: 'shapes-64', instructions: '18.67M', cycles: '27.82M', memory: '224.4KiB')]
	public function benchRejectWithoutReason(int $shapes): AcceptsResult
	{
		if ($this->acceptingType === null || $this->acceptedType === null) {
			throw new LogicException('boot() did not run.');
		}

		return $this->acceptingType->accepts($this->acceptedType, true);
	}

	private static function nonEmptyArrayOfStrings(): Type
	{
		return new IntersectionType([new ArrayType(new IntegerType(), new StringType()), new NonEmptyArrayType()]);
	}

	/**
	 * array{k0_0: 'v', ..., k0_15: 'v'}|array{k1_0: 'v', ...}|...
	 */
	private static function shapes(string $prefix, int $shapes): Type
	{
		$types = [];
		for ($i = 0; $i < $shapes; $i++) {
			$keys = [];
			$values = [];
			for ($j = 0; $j < 16; $j++) {
				$keys[] = new ConstantStringType($prefix . $i . '_' . $j);
				$values[] = new ConstantStringType('v');
			}
			$types[] = new ConstantArrayType($keys, $values);
		}

		return TypeCombinator::union(...$types);
	}

}
