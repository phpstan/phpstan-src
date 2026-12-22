<?php declare(strict_types = 1);

namespace PHPStan\Command;

/**
 * @api
 * @api-do-not-implement
 */
interface OutputStyle
{

	/** @internal */
	public function message(Message $message): void;

	public function title(string $message): void;

	public function section(string $message): void;

	/**
	 * @param string[] $elements
	 */
	public function listing(array $elements): void;

	public function success(string $message): void;

	public function error(string $message): void;

	public function warning(string $message): void;

	public function note(string $message): void;

	public function caution(string $message): void;

	/**
	 * @param mixed[] $headers
	 * @param mixed[] $rows
	 */
	public function table(array $headers, array $rows): void;

	public function newLine(int $count = 1): void;

	public function progressStart(int $max = 0): void;

	public function progressAdvance(int $step = 1): void;

	/**
	 * How many seconds the progress is going to take from now on. Verbose progress
	 * bars show no estimated time until this is called.
	 */
	public function progressRemainingTime(float $seconds): void;

	public function progressFinish(): void;

}
