<?php declare(strict_types = 1);

namespace Bug15907;

use stdClass;
use function PHPStan\Testing\assertType;

/**
 * @param list<array{string, string, bool}> $entries
 * @return array<string, array{bundle: string, js?: string, css?: list<string>}>
 */
function read(array $entries): array
{
	$result = [];
	foreach ($entries as [$tag, $file, $isCss]) {
		$result[$tag]['bundle'] = 'b';
		if ($isCss) {
			$result[$tag]['css'][] = $file;
		} else {
			$result[$tag]['js'] = $file;
		}
	}
	assertType("array<string, array{bundle: 'b', css: non-empty-list<string>, js?: string}|array{bundle: 'b', css?: non-empty-list<string>, js: string}>", $result);
	return $result;
}

/**
 * @param list<int> $items
 * @param array{id: string, k0?: int, k1?: int, k2?: int, k3?: int, k4?: int, k5?: int, k6?: int, k7?: int, k8?: int, k9?: int, k10?: int, k11?: int, k12?: int, k13?: int, k14?: int, k15?: int, k16?: int, k17?: int, k18?: int, k19?: int, k20?: int, k21?: int, k22?: int, k23?: int, k24?: int, k25?: int, k26?: int, k27?: int, k28?: int, k29?: int, k30?: int, k31?: int, k32?: int, k33?: int, k34?: int, k35?: int, k36?: int, k37?: int, k38?: int, k39?: int, k40?: int, k41?: int, k42?: int, k43?: int, k44?: int, k45?: int, aa?: array<int, array{id: string, name: string, c?: string, d?: string, e?: int, f?: string, g?: string, h?: string, r?: string[]}>, rg: array{a?: float, b?: float, c?: float, d?: float, e?: float}|stdClass} $child
 * @return array<string, mixed>
 */
function largeChildShape(bool $hasCurrent, array $items, array $child, string $u): array
{
	$json = $hasCurrent ? ['current' => 'x' . $u, 'position' => (string) strlen($u), 'entry' => []] : [];
	foreach ($items as $row) {
		if ($row === 0) {
			continue;
		}
		$json['entry'][] = $child;
	}
	assertType('list<array{id: string, k0?: int, k1?: int, k2?: int, k3?: int, k4?: int, k5?: int, k6?: int, k7?: int, k8?: int, k9?: int, k10?: int, k11?: int, k12?: int, k13?: int, k14?: int, k15?: int, k16?: int, k17?: int, k18?: int, k19?: int, k20?: int, k21?: int, k22?: int, k23?: int, k24?: int, k25?: int, k26?: int, k27?: int, k28?: int, k29?: int, k30?: int, k31?: int, k32?: int, k33?: int, k34?: int, k35?: int, k36?: int, k37?: int, k38?: int, k39?: int, k40?: int, k41?: int, k42?: int, k43?: int, k44?: int, k45?: int, aa?: array<int, array{id: string, name: string, c?: string, d?: string, e?: int, f?: string, g?: string, h?: string, r?: array<string>}>, rg: array{a?: float, b?: float, c?: float, d?: float, e?: float}|stdClass}>', $json['entry']);
	return $json;
}

/**
 * @template T of array<string|int, mixed>
 * @param T $array
 * @return T
 */
function sort_array(&$array) { return $array; }

/** @return list<array{name: string, size: int}> */
function dir_list(): array { return []; }

/** @param list<object|false> $rows */
function errorValue(array $rows): void {
	/** @var array<string, array{id: int, item: string, files?: mixed}> $filesarray */
	$filesarray = [];
	foreach ($rows as $objd) {
		$files = dir_list();
		if (count($files) < 1) {
			$nofile = [];
			$nofile['id'] = 1;
			$nofile['item'] = $objd->item;
			$filesarray[$nofile['item'] . '_' . $nofile['id']] = $nofile;
		} else {
			foreach ($files as $file) {
				$file['id'] = 1;
				$file['item'] = $objd->item;
				if (empty($filesarray[$file['item'] . '_' . $file['id']])) {
					$filesarray[$file['item'] . '_' . $file['id']] = $file;
				}
				if (empty($filesarray[$file['item'] . '_' . $file['id']]['files'])) {
					$filesarray[$file['item'] . '_' . $file['id']]['files'] = [];
				}
				$filesarray[$file['item'] . '_' . $file['id']]['files'][] = $file['name'];
			}
		}
	}
	assertType('array<string, array{id: 1, item: mixed, files?: mixed}|array{id: int, item: string, files?: mixed}|array{name: string, size: int, id: 1, item: mixed, files: mixed}>', $filesarray);
	sort_array($filesarray);
}

/** @param array<string, mixed>|false $xml */
function falseContainer($xml, bool $b): void
{
	if ($b) {
		$xml['a']['g'] = 1;
	}
	if (is_array($xml['a']['c'] ?? null)) {
		$xml['a']['c'] = 1;
	}
	assertType('array<string, mixed>|false', $xml);
}

/** @param int|string $k */
function maybeIntegerOffsetIntoNullableString(?string $s, $k, bool $b): void
{
	if ($b) {
		$s[$k] = 'x';
	}
	$s[$k] = 'y';
	assertType("non-empty-array<int|string, 'y'>", $s);
}

/** @param list<array{id: int, name: string, new: bool}> $rows */
function nestedAppend(array $rows): void
{
	$byId = [];
	foreach ($rows as $row) {
		$id = $row['id'];
		if ($row['new']) {
			$e = ['id' => $id, 'forms' => []];
			$e['date'] = 'x';
			$byId[$id] = $e;
		} else {
			if (empty($byId[$id]['forms'][$row['name']])) {
				$byId[$id]['forms'][$row['name']] = [];
			}
			$byId[$id]['forms'][$row['name']][] = 1;
		}
	}
	assertType("array<int, array{forms: non-empty-array<string, non-empty-list<1>>}|array{id: int, forms: array<string, non-empty-list<1>>, date: 'x'}>", $byId);
}

/** @return array<mixed>|false */
function fetchRow() { return false; }

function counters(string $fromDate): void
{
	$areport = [];
	while ($lorow = fetchRow()) {
		$areport[$lorow['option_id']] = [$lorow['title'], 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
	}
	$areport['zzz'] = ['Unknown', 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
	$lastPid = '0';
	$lastContraPid = '0';
	$lastEncounter = '0';
	$method = '';
	while ($row = fetchRow()) {
		if ($row['code_type'] === 'MA') {
			if ($row['pid'] != $lastPid) {
				$lastPid = $row['pid'];
				$crow = fetchRow();
				$amethods = explode('|', empty($crow) ? 'zzz' : $crow['new_method']);
				$method = $amethods[0];
				if (empty($areport[$method])) {
					$areport[$method] = ["Unlisted method '$method'", 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
				}
				++$areport[$method][3];
				if ($row['regdate'] == $fromDate) {
					++$areport[$method][1];
				} else {
					++$areport[$method][2];
				}
			}
			if ($row['encounter'] != $lastEncounter) {
				$lastEncounter = $row['encounter'];
				if ($row['pc_catid'] == '10' && $lastPid != $lastContraPid) {
					$lastContraPid = $lastPid;
					++$areport[$method][4];
				}
			}
			$code = 0 + $row['code'];
			if ($code == 255004) { ++$areport[$method][5]; }
			if ($code == 256101) { ++$areport[$method][6]; }
			if ($code == 375008) { ++$areport[$method][7]; }
			if ($code == 375015) { ++$areport[$method][8]; }
			if ($code == 375011) { ++$areport[$method][9]; }
			if ($code == 19916) { ++$areport[$method][10]; }
			if ($code == 39916) { ++$areport[$method][11]; }
			if ($code == 19911) { ++$areport[$method][12]; }
		}
	}
	assertType('non-empty-array<array{0?: mixed, 1?: int<0, max>, 2?: int<0, max>, 3?: int<0, max>, 4?: int<0, max>, 5?: int<0, max>, 6?: int<0, max>, 7?: int<0, max>, 8?: int<0, max>, 9?: int<0, max>, 10?: int<0, max>, 11?: int<0, max>, 12?: int<0, max>}>&hasOffsetValue(\'zzz\', non-empty-array<int, mixed>)', $areport);
}

/** @param array<string, mixed>|false $vitals
 * @param list<array{q: string, a: string}> $rows */
function writeInNestedLoops($vitals, array $rows, bool $b): void
{
	while ($b) {
		foreach ($rows as $row) {
			assertType('array<string, mixed>|false', $vitals);
			if ($row['q'] === 'TOTVOL') {
				$vitals['urine_total_volume'] = $row['a'];
			}
		}
	}
}
