<?php declare(strict_types = 1);

namespace PHPStan\Parallel;

use Nette\Utils\FileSystem;
use Override;
use PHPStan\File\FileHelper;
use PHPUnit\Framework\TestCase;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

class AnalysisTimesStorageTest extends TestCase
{

	private string $directory;

	private FileHelper $fileHelper;

	#[Override]
	protected function setUp(): void
	{
		$this->directory = sys_get_temp_dir() . '/phpstan-analysis-times-' . uniqid();
		mkdir($this->directory . '/project/src', 0777, true);
		mkdir($this->directory . '/project/vendor/phpstan/phpstan', 0777, true);
		mkdir($this->directory . '/project/tmp');
		$this->fileHelper = new FileHelper($this->directory);
	}

	#[Override]
	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
	}

	public function testTimesAreMergedAndSurviveAMovedProject(): void
	{
		$a = $this->createFile('project/src/A.php', 'aaaa');
		$b = $this->createFile('project/src/B.php', 'bbbbbbbb');
		$c = $this->createFile('project/src/C.php', 'c');
		$storage = $this->createStorage('project');

		$storage->save([], [$a => [100, 0], $b => [200, 16]], [$a, $b, $c]);
		$recorded = $storage->load();
		$this->assertSame([$a => [100, 4, 0], $b => [200, 8, 16]], $recorded);

		// B is analysed again and C for the first time, A is not analysed any more
		$storage->save($recorded, [$b => [250, 32], $c => [30, 0]], [$b, $c]);
		$this->assertSame([$b => [250, 8, 32], $c => [30, 1, 0]], $storage->load());

		// only C is analysed, B keeps its time
		$storage->save($storage->load(), [$c => [40, 0]], [$b, $c]);
		$this->assertSame([$b => [250, 8, 32], $c => [40, 1, 0]], $storage->load());

		FileSystem::rename($this->directory . '/project', $this->directory . '/moved');
		$this->assertSame([
			$this->fileHelper->normalizePath($this->directory . '/moved/src/B.php') => [250, 8, 32],
			$this->fileHelper->normalizePath($this->directory . '/moved/src/C.php') => [40, 1, 0],
		], $this->createStorage('moved')->load());
	}

	public function testAnUnreadableFileIsNoTimes(): void
	{
		$this->createFile('project/tmp/resultCache-analysisTimes.dat', 'not serialized');

		$this->assertSame([], $this->createStorage('project')->load());
	}

	private function createStorage(string $project): AnalysisTimesStorage
	{
		return new AnalysisTimesStorage(
			$this->directory . '/' . $project . '/tmp/resultCache.php',
			$this->directory . '/' . $project . '/vendor/phpstan/phpstan',
		);
	}

	private function createFile(string $path, string $contents): string
	{
		$file = $this->directory . '/' . $path;
		file_put_contents($file, $contents);

		// analysed files always come with normalized paths
		return $this->fileHelper->normalizePath($file);
	}

}
