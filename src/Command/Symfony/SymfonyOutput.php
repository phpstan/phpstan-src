<?php declare(strict_types = 1);

namespace PHPStan\Command\Symfony;

use PHPStan\Command\Output;
use PHPStan\Command\OutputStyle;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
final class SymfonyOutput implements Output
{

	public function __construct(
		private OutputInterface $symfonyOutput,
		private OutputStyle $style,
	)
	{
	}

	public function writeFormatted(string $message): void
	{
		$this->symfonyOutput->write($message, false, OutputInterface::OUTPUT_NORMAL);
		$this->setEndsWithBlankLine(false);
	}

	public function writeLineFormatted(string $message): void
	{
		$this->symfonyOutput->writeln($message, OutputInterface::OUTPUT_NORMAL);
		$this->setEndsWithBlankLine($message === '');
	}

	public function writeRaw(string $message): void
	{
		$this->symfonyOutput->write($message, false, OutputInterface::OUTPUT_RAW);
		$this->setEndsWithBlankLine(false);
	}

	private function setEndsWithBlankLine(bool $endsWithBlankLine): void
	{
		if (!$this->style instanceof SymfonyStyle) {
			return;
		}

		$this->style->setEndsWithBlankLine($endsWithBlankLine);
	}

	public function getStyle(): OutputStyle
	{
		return $this->style;
	}

	public function isVerbose(): bool
	{
		return $this->symfonyOutput->isVerbose();
	}

	public function isVeryVerbose(): bool
	{
		return $this->symfonyOutput->isVeryVerbose();
	}

	public function isDebug(): bool
	{
		return $this->symfonyOutput->isDebug();
	}

	public function isDecorated(): bool
	{
		return (bool) $this->symfonyOutput->isDecorated(); // @phpstan-ignore cast.useless
	}

}
