<?php declare(strict_types = 1);

namespace PHPStan\IssueBot\Console;

use DateTimeImmutable;
use Exception;
use Github\Client;
use Nette\Utils\Json;
use PHPStan\IssueBot\Comment\BotComment;
use PHPStan\IssueBot\Comment\Comment;
use PHPStan\IssueBot\Comment\IssueCommentDownloader;
use PHPStan\IssueBot\Issue\Issue;
use PHPStan\IssueBot\Issue\IssueCache;
use PHPStan\IssueBot\Playground\PlaygroundCache;
use PHPStan\IssueBot\Playground\PlaygroundClient;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use function array_chunk;
use function array_column;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function ceil;
use function count;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function is_file;
use function serialize;
use function unserialize;

class DownloadCommand extends Command
{

	private const LABELS = ['feature-request', 'bug'];

	public function __construct(
		private Client $githubClient,
		private PlaygroundClient $playgroundClient,
		private IssueCommentDownloader $issueCommentDownloader,
		private string $issueCachePath,
		private string $playgroundCachePath,
	)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->setName('download');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$issues = $this->getIssues();

		$playgroundCache = $this->loadPlaygroundCache();
		if ($playgroundCache === null) {
			$cachedResults = [];
		} else {
			$cachedResults = $playgroundCache->getResults();
		}

		$unusedCachedResults = $cachedResults;

		$deduplicatedExamples = [];
		foreach ($issues as $issue) {
			foreach ($issue->getComments() as $comment) {
				if ($comment instanceof BotComment) {
					continue;
				}
				foreach ($comment->getPlaygroundExamples() as $example) {
					$deduplicatedExamples[$example->getHash()] = $example;
				}
			}
		}

		$hashes = array_keys($deduplicatedExamples);
		foreach ($hashes as $hash) {
			if (array_key_exists($hash, $cachedResults)) {
				unset($unusedCachedResults[$hash]);
				continue;
			}

			$cachedResults[$hash] = $this->playgroundClient->getResult($hash);
		}

		foreach (array_keys($unusedCachedResults) as $hash) {
			unset($cachedResults[$hash]);
		}

		$this->savePlaygroundCache(new PlaygroundCache($cachedResults));

		$matrix = [];
		foreach ([70200, 70300, 70400, 80000, 80100, 80200, 80300, 80400, 80500, 80600] as $phpVersion) {
			$phpVersionHashes = [];
			foreach ($cachedResults as $hash => $result) {
				$resultPhpVersions = array_keys($result->getVersionedErrors());
				if ($resultPhpVersions === [70400]) {
					$resultPhpVersions = [70200, 70300, 70400, 80000];
				}

				if (!in_array(80100, $resultPhpVersions, true)) {
					$resultPhpVersions[] = 80100;
				}
				if (!in_array(80200, $resultPhpVersions, true)) {
					$resultPhpVersions[] = 80200;
				}
				if (!in_array(80300, $resultPhpVersions, true)) {
					$resultPhpVersions[] = 80300;
				}
				if (!in_array(80400, $resultPhpVersions, true)) {
					$resultPhpVersions[] = 80400;
				}
				if (!in_array(80500, $resultPhpVersions, true)) {
					$resultPhpVersions[] = 80500;
				}
				if (!in_array(80600, $resultPhpVersions, true)) {
					$resultPhpVersions[] = 80600;
				}

				if (!in_array($phpVersion, $resultPhpVersions, true)) {
					continue;
				}
				$phpVersionHashes[] = $hash;
			}
			if (count($phpVersionHashes) === 0) {
				continue;
			}
			$chunkSize = (int) ceil(count($phpVersionHashes) / 25);
			if ($chunkSize < 1) {
				throw new Exception('Chunk size less than 1');
			}
			$chunks = array_chunk($phpVersionHashes, $chunkSize);
			$i = 1;
			foreach ($chunks as $chunk) {
				$matrix[] = [
					'phpVersion' => $phpVersion,
					'chunkNumber' => $i,
					'playgroundExamples' => implode(',', $chunk),
				];
				$i++;
			}
		}

		$output->writeln(Json::encode($matrix));

		return 0;
	}

	/**
	 * @return Issue[]
	 */
	private function getIssues(): array
	{
		/** @var \Github\Api\Issue $api */
		$api = $this->githubClient->api('issue');

		$cache = $this->loadIssueCache();
		$newDate = new DateTimeImmutable();

		$issues = [];
		$page = 1;
		while (true) {
			$parameters = [
				'page' => $page,
				'per_page' => 100,
				'sort' => 'created',
				'direction' => 'desc',
			];
			if ($cache !== null) {
				$parameters['state'] = 'all';
				$parameters['since'] = $cache->getDate()->format(DateTimeImmutable::ATOM);
			} else {
				$parameters['state'] = 'open';
			}
			$newIssues = $api->all('phpstan', 'phpstan', $parameters);
			$issues = array_merge($issues, $newIssues);
			if (count($newIssues) < 100) {
				break;
			}

			$page++;
		}

		$issueObjects = [];
		if ($cache !== null) {
			$issueObjects = $cache->getIssues();
		}
		foreach ($issues as $issue) {
			if (!$this->isRelevant($issue)) {
				unset($issueObjects[$issue['number']]);
				continue;
			}
			$comments = [];
			$issueBody = $issue['body'] ?? '';
			$issueExamples = $this->issueCommentDownloader->searchBody($issueBody);
			if (count($issueExamples) > 0) {
				$comments[] = new Comment($issue['user']['login'], $issueBody, $issueExamples);
			}

			foreach ($this->issueCommentDownloader->getComments($issue['number']) as $issueComment) {
				$comments[] = $issueComment;
			}

			$issueObjects[(int) $issue['number']] = new Issue(
				$issue['number'],
				$comments,
			);
		}

		$this->saveIssueCache(new IssueCache($newDate, $issueObjects));

		return $issueObjects;
	}

	/**
	 * An issue without any label has not been triaged yet. GitHub lists pull requests as issues too.
	 *
	 * @param array{state: string, labels: list<array{name: string}>, pull_request?: mixed[]} $issue
	 */
	private function isRelevant(array $issue): bool
	{
		if ($issue['state'] === 'closed' || array_key_exists('pull_request', $issue)) {
			return false;
		}

		$labels = array_column($issue['labels'], 'name');

		return $labels === [] || array_intersect($labels, self::LABELS) !== [];
	}

	private function loadIssueCache(): ?IssueCache
	{
		if (!is_file($this->issueCachePath)) {
			return null;
		}

		$contents = file_get_contents($this->issueCachePath);
		if ($contents === false) {
			throw new Exception('Read unsuccessful');
		}

		return unserialize($contents);
	}

	private function saveIssueCache(IssueCache $cache): void
	{
		$result = file_put_contents($this->issueCachePath, serialize($cache));
		if ($result === false) {
			throw new Exception('Write unsuccessful');
		}
	}

	private function loadPlaygroundCache(): ?PlaygroundCache
	{
		if (!is_file($this->playgroundCachePath)) {
			return null;
		}

		$contents = file_get_contents($this->playgroundCachePath);
		if ($contents === false) {
			throw new Exception('Read unsuccessful');
		}

		return unserialize($contents);
	}

	private function savePlaygroundCache(PlaygroundCache $cache): void
	{
		$result = file_put_contents($this->playgroundCachePath, serialize($cache));
		if ($result === false) {
			throw new Exception('Write unsuccessful');
		}
	}

}
