<?php // lint >= 8.2

declare(strict_types = 1);

namespace UnusedPrivateConstantInTraitSeparateFile;

// The line of the constant is higher than the number of lines of the file with the class.







trait SeparateFileTrait
{

	private const SEPARATE = 1;

}
