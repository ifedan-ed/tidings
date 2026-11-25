<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Search\Fusion;
use OCA\Tidings\Search\MailSearch;
use OCA\Tidings\Search\MailSearchProvider;
use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\IndexerClient;
use OCA\Tidings\Service\SemanticPreferences;
use OCA\Tidings\Service\ServerJmap;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Two mailboxes as a JMAP server would answer the search's requests. */
class SearchJmap extends ServerJmap {
	/** @var array<string, list<array<string,mixed>>> mail by account */
	public array $mail = [];
	public array $down = [];

	public function __construct() {
	}

	public function request(string $userId, string $accountId, array $calls): array {
		if (in_array($accountId, $this->down, true)) {
			throw new NotConnectedException('Sign in again.');
		}
		$all = $this->mail[$accountId] ?? [];
		$out = [];
		foreach ($calls as [$name, $args, $tag]) {
			$out[$tag] = match ($name) {
				'Mailbox/get' => ['list' => [['id' => 'in', 'role' => 'inbox'], ['id' => 'tr', 'role' => 'trash']]],
				'Email/query' => ['ids' => array_values(array_map(fn ($e) => $e['id'], array_filter($all, function ($e) use ($args) {
					$f = $args['filter'];
					$hay = isset($f['subject']) ? $e['subject'] : $e['subject'] . ' ' . $e['preview'];
					return stripos($hay, $f['subject'] ?? $f['text']) !== false;
				})))],
				'Email/get' => ['list' => array_values(array_filter($all, fn ($e) => in_array($e['id'], $args['ids'] ?? $out['t']['ids'], true)))],
			};
		}
		return $out;
	}
}

class MailSearchTest extends TestCase {
	private SearchJmap $jmap;
	private IndexerClient $indexer;
	private bool $meaningOn = false;

	private function mail(string $id, string $subject, string $preview, string $at, string $box = 'in', ?string $thread = null): array {
		return ['id' => $id, 'subject' => $subject, 'preview' => $preview, 'receivedAt' => $at, 'mailboxIds' => [$box => true], 'threadId' => $thread ?? $id, 'from' => [['name' => 'Ngozi', 'email' => 'n@x.example']]];
	}

	private function service(): MailSearch {
		$this->jmap ??= new SearchJmap();
		$accounts = $this->createMock(AccountStore::class);
		$accounts->method('list')->willReturn([new Account('a1', 'https://m.example', Account::AUTH_OAUTH, 'dan@x', 1), new Account('b2', 'https://n.example', Account::AUTH_PASSWORD, 'dan@y', 1)]);
		$accounts->method('hasSecret')->willReturn(true);
		$prefs = $this->createMock(SemanticPreferences::class);
		$prefs->method('isEnabled')->willReturnCallback(fn () => $this->meaningOn);
		$settings = $this->createMock(AppSettings::class);
		$settings->method('isSemanticAvailable')->willReturn(true);
		$this->indexer ??= $this->createMock(IndexerClient::class);
		return new MailSearch($accounts, $this->jmap, $this->indexer, $prefs, $settings, $this->createMock(LoggerInterface::class));
	}

	protected function setUp(): void {
		$this->jmap = new SearchJmap();
		$this->jmap->mail = [
			'a1' => [
				$this->mail('e1', 'Budget for the trip', 'flights and hotels', '2026-11-20T10:00:00Z'),
				$this->mail('e2', 'Lunch', 'and the budget is fine', '2026-11-22T10:00:00Z'),
				$this->mail('e3', 'Old budget', 'deleted', '2026-11-23T10:00:00Z', 'tr'),
				$this->mail('e4', 'Re: Budget for the trip', 'yes', '2026-11-21T10:00:00Z', 'in', 'e1'),
			],
			'b2' => [$this->mail('x1', 'Holiday budget', 'for the family', '2026-11-19T10:00:00Z')],
		];
	}

	public function testWordsAcrossAccountsSubjectFirstNoTrashOneRowPerConversation(): void {
		$rows = $this->service()->search('dan', 'budget', 10);
		$this->assertSame(['a1:e4', 'b2:x1', 'a1:e2'], array_map(fn ($r) => $r['account'] . ':' . $r['emailId'], $rows));
	}

	public function testMeaningJoinsTheRankingAndIsMarked(): void {
		$this->meaningOn = true;
		$this->indexer = $this->createMock(IndexerClient::class);
		$this->indexer->method('search')->willReturn([['account' => 'a1', 'emailId' => 'e5', 'score' => 0.8], ['account' => 'b2', 'emailId' => 'x1', 'score' => 0.79]]);
		$this->jmap->mail['a1'][] = $this->mail('e5', 'Money for the holiday', 'costs', '2026-11-18T10:00:00Z');
		$rows = $this->service()->search('dan', 'budget', 10);
		$ids = array_column($rows, 'emailId');
		$this->assertSame('x1', $ids[0], 'found by words and meaning');
		$this->assertContains('e5', $ids);
		$this->assertTrue($rows[array_search('e5', $ids, true)]['meaning']);
	}

	public function testAnUnreachableAccountIsSkippedAndShortTermsGiveNothing(): void {
		$this->jmap->down = ['a1'];
		$this->assertSame(['x1'], array_column($this->service()->search('dan', 'budget', 10), 'emailId'));
		$this->assertSame([], $this->service()->search('dan', 'b', 10));
	}

	public function testPaging(): void {
		$this->assertSame(['x1'], array_column($this->service()->search('dan', 'budget', 1, 1), 'emailId'));
	}

	public function testFusionAndStrongHits(): void {
		$r = Fusion::fuse([['ids' => ['a', 'b'], 'source' => 'text'], ['ids' => ['b', 'c'], 'source' => 'meaning']]);
		$this->assertSame(['b', 'a', 'c'], array_column($r, 'id'));
		$this->assertTrue($r[0]['text'] && $r[0]['meaning']);
		$hits = [['score' => 0.9], ['score' => 0.88], ['score' => 0.8], ['score' => 0.7]];
		$this->assertCount(3, Fusion::strongHits($hits));
		$this->assertSame('Ngozi · 3 Dec 2026 · by meaning', MailSearchProvider::subline('Ngozi', '3 Dec 2026', true));
	}
}
