<?php declare(strict_types = 1);

namespace PHPStan\Command\ErrorFormatter;

use Exception;
use PHPStan\Command\AnalysisResult;
use PHPStan\Command\Output;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Internal\AgentDetector;
use function sprintf;

#[AutowiredService(name: 'errorFormatter.raw')]
final class RawErrorFormatter implements ErrorFormatter
{

	public function formatErrors(
		AnalysisResult $analysisResult,
		Output $output,
	): int
	{
		foreach ($analysisResult->getNotFileSpecificErrors() as $notFileSpecificError) {
			$output->writeRaw(sprintf('?:?:%s', $notFileSpecificError));
			$output->writeLineFormatted('');
		}

		$outputIdentifiers = $output->isVerbose() || AgentDetector::isRunningInAgent();
		foreach ($analysisResult->getFileSpecificErrors() as $fileSpecificError) {
			$identifier = '';
			if ($outputIdentifiers && $fileSpecificError->getIdentifier() !== null) {
				$identifier = sprintf(' [identifier=%s]', $fileSpecificError->getIdentifier());
			}

			$output->writeRaw(
				sprintf(
					'%s:%s:%s%s',
					$fileSpecificError->getFile(),
					$fileSpecificError->getLine() ?? '?',
					$fileSpecificError->getMessage(),
					$identifier,
				),
			);
			$output->writeLineFormatted('');
		}

		foreach ($analysisResult->getWarnings() as $warning) {
			$output->writeRaw(sprintf('?:?:%s', $warning));
			$output->writeLineFormatted('');
		}

		return $analysisResult->hasErrors() ? 1 : 0;
	}

	public function demoErrorAnnotations(): void
	{
		$this->demoObjectShape(new Exception());
		$rocket = '🚀 launch 😃';
		if ($rocket === '🐢 slow') {
			return;
		}
	}

	/**
	 * @param object{foo: int, bar: string} $o
	 */
	private function demoObjectShape(object $o): void
	{
	}

}
