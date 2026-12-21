<?php declare(strict_types = 1);

/*
 * instructions: 7.646B
 * cycles: 9.610B
 * memory: 11.57MiB
 */

namespace BenchConditionalOffsetWritesInLoop;

interface Row
{

	public function flag0(): bool;

	public function flag1(): bool;

	public function flag2(): bool;

	public function flag3(): bool;

	public function flag4(): bool;

	public function value(): int;

}

/**
 * Conditional writes into a wide shape and conditional appends at dynamic
 * nested offsets, both in loops. Each written offset remembered the container
 * before its first write; every branch merge joined each remembered container
 * twice, and a shape written at many constant keys carried one per key.
 */
final class Mapper
{

	/**
	 * @param list<Row> $rows
	 * @return list<array<string, mixed>>
	 */
	public function format(array $rows): array
	{
		$output = [];
		foreach ($rows as $row) {
			$entry = [
				'id' => $row->value(),
				'list' => [],
				'k0' => null,
				'k1' => null,
				'k2' => null,
				'k3' => null,
				'k4' => null,
				'k5' => null,
				'k6' => null,
				'k7' => null,
				'k8' => null,
				'k9' => null,
				'k10' => null,
				'k11' => null,
				'k12' => null,
				'k13' => null,
				'k14' => null,
				'k15' => null,
				'k16' => null,
				'k17' => null,
				'k18' => null,
				'k19' => null,
				'k20' => null,
				'k21' => null,
				'k22' => null,
				'k23' => null,
				'k24' => null,
				'k25' => null,
				'k26' => null,
				'k27' => null,
				'k28' => null,
				'k29' => null,
			];
			if ($row->flag0()) {
				$entry['k0'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag1()) {
				$entry['k1'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag2()) {
				$entry['k2'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag3()) {
				$entry['k3'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag4()) {
				$entry['k4'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag0()) {
				$entry['k5'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag1()) {
				$entry['k6'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag2()) {
				$entry['k7'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag3()) {
				$entry['k8'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag4()) {
				$entry['k9'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag0()) {
				$entry['k10'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag1()) {
				$entry['k11'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag2()) {
				$entry['k12'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag3()) {
				$entry['k13'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag4()) {
				$entry['k14'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag0()) {
				$entry['k15'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag1()) {
				$entry['k16'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag2()) {
				$entry['k17'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag3()) {
				$entry['k18'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag4()) {
				$entry['k19'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag0()) {
				$entry['k20'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag1()) {
				$entry['k21'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag2()) {
				$entry['k22'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag3()) {
				$entry['k23'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag4()) {
				$entry['k24'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag0()) {
				$entry['k25'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag1()) {
				$entry['k26'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag2()) {
				$entry['k27'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag3()) {
				$entry['k28'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			if ($row->flag4()) {
				$entry['k29'] = ['a' => $row->value(), 'b' => [$row->value()]];
			}
			$output[] = $entry;
		}

		return $output;
	}

}

final class Scanner
{

	/**
	 * @param list<string> $files
	 * @return array{array<mixed>, array<mixed>}
	 */
	public function scan(array $files): array
	{
		$defined = ['id' => [], 'class' => []];
		$used = ['id' => [], 'class' => []];
		foreach ($files as $file) {
			$content = (string) file_get_contents($file);
			$line = static fn (int $offset): int => substr_count(substr($content, 0, $offset), "\n");
			if (preg_match_all('~p0="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$used['id'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p1="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$defined['class'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p2="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$used['class'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p3="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$names = preg_split('~\s+~', $match[0]);
					if ($names === false) {
						continue;
					}
					foreach ($names as $name) {
						$usage = ['file' => $file, 'line' => $line($match[1])];
						$used['id'][$name][] = $usage;
						$defined['id'][$name][] = $usage;
					}
				}
			}
			if (preg_match_all('~p4="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$used['class'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p5="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$defined['class'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p6="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$used['id'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p7="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$names = preg_split('~\s+~', $match[0]);
					if ($names === false) {
						continue;
					}
					foreach ($names as $name) {
						$usage = ['file' => $file, 'line' => $line($match[1])];
						$used['class'][$name][] = $usage;
						$defined['class'][$name][] = $usage;
					}
				}
			}
			if (preg_match_all('~p8="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$used['class'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
			if (preg_match_all('~p9="([^"]+)"~', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
				foreach ($matches[1] as $match) {
					$defined['id'][$match[0]][] = ['file' => $file, 'line' => $line($match[1])];
				}
			}
		}

		return [$defined, $used];
	}

}
