<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Db\MailJob;
use OCA\Tidings\Db\MailJobMapper;
use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\MailJobs;
use OCA\Tidings\Service\ServerJmap;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** A tiny in-memory JMAP mail account: just the methods MailJobs uses. */
class FakeJmap extends ServerJmap {
	public array $mailboxes = [['id' => 'in', 'role' => 'inbox'], ['id' => 'zz', 'role' => 'snoozed'], ['id' => 'se', 'role' => 'sent'], ['id' => 'sc', 'role' => 'scheduled']];
	public array $emails = [];
	public array $submissions = [];
	public bool $refuseImport = false;
	public bool $down = false;
	private int $next = 100;

	public function __construct() {
	}

	public function request(string $userId, string $accountId, array $calls): array {
		if ($this->down) {
			throw new NotConnectedException('Sign in again.');
		}
		$out = [];
		foreach ($calls as [$name, $args, $tag]) {
			if (isset($args['#ids'])) {
				$args['ids'] = $out[$args['#ids']['resultOf']]['ids'];
			}
			$out[$tag] = match ($name) {
				'Mailbox/get' => ['list' => $this->mailboxes],
				'Identity/get' => ['list' => [['id' => 'i1', 'email' => 'dan@x.example']]],
				'Email/get' => ['list' => array_values(array_filter(array_map(fn ($id) => isset($this->emails[$id]) ? ['id' => $id] + $this->emails[$id] : null, $args['ids'])))],
				'Email/query' => ['ids' => array_keys(array_filter($this->emails, fn ($e) => $e['threadId'] === $args['filter']['inThread']))],
				'EmailSubmission/get' => ['list' => array_values(array_filter(array_map(fn ($id) => $this->submissions[$id] ?? null, $args['ids'])))],
				'Email/import' => $this->import($args['emails']['n']),
				'Email/set' => $this->set($args),
			};
		}
		return $out;
	}

	private function import(array $e): array {
		if ($this->refuseImport) {
			return ['notCreated' => ['n' => ['type' => 'forbidden']]];
		}
		$source = array_values(array_filter($this->emails, fn ($x) => $x['blobId'] === $e['blobId']))[0];
		$id = 'm' . $this->next++;
		$this->emails[$id] = ['mailboxIds' => $e['mailboxIds'], 'keywords' => (array)$e['keywords'], 'receivedAt' => $e['receivedAt']] + $source;
		return ['created' => ['n' => ['id' => $id]]];
	}

	private function set(array $args): array {
		foreach ($args['update'] ?? [] as $id => $patch) {
			foreach ($patch as $path => $value) {
				if (in_array($path, ['mailboxIds', 'keywords'], true)) {
					$this->emails[$id][$path] = (array)$value;
					continue;
				}
				[$prop, $key] = explode('/', $path, 2);
				if ($value === null) {
					unset($this->emails[$id][$prop][$key]);
				} else {
					$this->emails[$id][$prop][$key] = $value;
				}
			}
		}
		foreach ($args['destroy'] ?? [] as $id) {
			unset($this->emails[$id]);
		}
		return [];
	}
}

class MailJobsTest extends TestCase {
	private const NOW = 1795000000;
	private FakeJmap $jmap;
	/** @var array<int,MailJob> */
	private array $rows = [];
	private MailJobs $jobs;
	private ITimeFactory $time;
	private int $now = self::NOW;

	protected function setUp(): void {
		$this->jmap = new FakeJmap();
		$mapper = $this->createMock(MailJobMapper::class);
		$mapper->method('insert')->willReturnCallback(function (MailJob $j) {
			$j->setId(count($this->rows) + 1);
			return $this->rows[$j->getId()] = $j;
		});
		$mapper->method('update')->willReturnCallback(fn (MailJob $j) => $this->rows[$j->getId()] = $j);
		$mapper->method('delete')->willReturnCallback(function (MailJob $j) {
			unset($this->rows[$j->getId()]);
			return $j;
		});
		$mapper->method('due')->willReturnCallback(fn (int $now) => array_values(array_filter($this->rows, fn ($j) => $j->getDue() <= $now)));
		$mapper->method('forUser')->willReturnCallback(fn ($u, int $id) => $this->rows[$id] ?? null);
		$accounts = $this->createMock(AccountStore::class);
		$accounts->method('get')->willReturnCallback(fn ($u, string $id) => $id === 'a1' ? new Account('a1', 'https://mail.x.example', Account::AUTH_OAUTH, 'dan@x.example', 1) : null);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')->willReturnCallback(fn () => $this->now);
		$this->jobs = new MailJobs($mapper, $this->jmap, $accounts, $this->time, $this->createMock(LoggerInterface::class));
	}

	private function mail(string $id, string $thread, array $boxes, string $at, string $from = 'ann@y.example', array $keywords = ['$seen' => true]): void {
		$this->jmap->emails[$id] = ['threadId' => $thread, 'mailboxIds' => array_fill_keys($boxes, true), 'keywords' => $keywords, 'blobId' => 'b-' . $id, 'receivedAt' => $at, 'from' => [['email' => $from]]];
	}

	public function testSnoozedConversationReturnsUnreadAndOnTop(): void {
		$this->mail('e1', 't1', ['zz'], '2026-11-20T08:00:00Z', keywords: ['$seen' => true, '$snoozed' => true]);
		$this->mail('e2', 't1', ['zz'], '2026-11-21T08:00:00Z', keywords: ['$seen' => true, '$snoozed' => true, '$flagged' => true]);
		$this->jobs->add('dan', 'a1', MailJob::SNOOZE, self::NOW + 3600, ['emailIds' => ['e1', 'e2'], 'snoozedId' => 'zz']);
		$this->assertSame(0, $this->jobs->runDue(), 'not before its time');
		$this->now += 3600;
		$this->assertSame(1, $this->jobs->runDue());
		$this->assertSame(['in' => true], $this->jmap->emails['e1']['mailboxIds']);
		$this->assertArrayNotHasKey('e2', $this->jmap->emails, 'the newest is replaced by a fresh copy');
		$fresh = $this->jmap->emails['m100'];
		$this->assertSame(['in' => true], $fresh['mailboxIds']);
		$this->assertSame(['$flagged' => true], $fresh['keywords'], 'unread, not snoozed, flag kept');
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now), $fresh['receivedAt']);
		$this->assertSame([], $this->rows);
	}

	public function testMessagesMovedOutOfSnoozedStayPut(): void {
		$this->mail('e1', 't1', ['arch'], '2026-11-20T08:00:00Z');
		$this->jobs->add('dan', 'a1', MailJob::SNOOZE, self::NOW, ['emailIds' => ['e1'], 'snoozedId' => 'zz']);
		$this->jobs->runDue();
		$this->assertSame(['arch' => true], $this->jmap->emails['e1']['mailboxIds']);
		$this->assertSame([], $this->rows);
	}

	public function testWithoutImportTheMessageStillComesBack(): void {
		$this->jmap->refuseImport = true;
		$this->mail('e1', 't1', ['zz'], '2026-11-20T08:00:00Z');
		$this->jobs->add('dan', 'a1', MailJob::SNOOZE, self::NOW, ['emailIds' => ['e1'], 'snoozedId' => 'zz']);
		$this->jobs->runDue();
		$this->assertSame(['in' => true], $this->jmap->emails['e1']['mailboxIds']);
		$this->assertSame([], $this->jmap->emails['e1']['keywords']);
	}

	public function testNoReplyBringsTheSentMessageBack(): void {
		$this->mail('s1', 't9', ['se'], '2026-11-20T08:00:00Z', 'dan@x.example');
		// Only the user wrote again in the thread: still no reply.
		$this->mail('s2', 't9', ['se'], '2026-11-20T09:00:00Z', 'DAN@x.example');
		$this->jobs->add('dan', 'a1', MailJob::REMIND, self::NOW, ['emailId' => 's1']);
		$this->jobs->runDue();
		$this->assertArrayNotHasKey('s1', $this->jmap->emails);
		$back = $this->jmap->emails['m100'];
		$this->assertSame(['se' => true, 'in' => true], $back['mailboxIds']);
		$this->assertSame(['$remind' => true], $back['keywords']);
	}

	public function testAReplyCancelsTheReminder(): void {
		$this->mail('s1', 't9', ['se'], '2026-11-20T08:00:00Z', 'dan@x.example');
		$this->mail('r1', 't9', ['in'], '2026-11-21T08:00:00Z', 'ann@y.example');
		$this->jobs->add('dan', 'a1', MailJob::REMIND, self::NOW, ['emailId' => 's1']);
		$this->jobs->runDue();
		$this->assertSame(['se' => true], $this->jmap->emails['s1']['mailboxIds']);
		$this->assertSame([], $this->rows);
	}

	public function testAReminderWaitsForAScheduledMessageToGoOut(): void {
		$this->mail('s1', 't9', ['sc'], '2026-11-20T08:00:00Z', 'dan@x.example');
		$this->jobs->add('dan', 'a1', MailJob::REMIND, self::NOW, ['emailId' => 's1']);
		$this->jobs->runDue();
		$this->assertSame(self::NOW + 900, array_values($this->rows)[0]->getDue());
	}

	public function testScheduledMessageMovesToSentOnceSent(): void {
		$this->mail('d1', 't3', ['sc'], '2026-11-20T08:00:00Z', 'dan@x.example');
		$this->jmap->submissions['sub1'] = ['id' => 'sub1', 'undoStatus' => 'pending', 'sendAt' => gmdate('Y-m-d\TH:i:s\Z', self::NOW + 600), 'emailId' => 'd1'];
		$this->jobs->add('dan', 'a1', MailJob::SCHEDULED, self::NOW, ['emailId' => 'd1', 'submissionId' => 'sub1']);
		$this->jobs->runDue();
		$this->assertSame(self::NOW + 660, array_values($this->rows)[0]->getDue(), 'still held: look after its send time');
		$this->jmap->submissions['sub1']['undoStatus'] = 'final';
		$this->now += 660;
		$this->jobs->runDue();
		$this->assertSame(['se' => true], $this->jmap->emails['d1']['mailboxIds']);
		$this->assertSame([], $this->rows);
	}

	public function testScheduledFolderWithoutTheRoleIsFoundByName(): void {
		$this->jmap->mailboxes[3] = ['id' => 'sc', 'role' => null, 'name' => 'Scheduled', 'parentId' => null];
		$this->mail('d1', 't3', ['sc'], '2026-11-20T08:00:00Z', 'dan@x.example');
		$this->jmap->submissions['sub1'] = ['id' => 'sub1', 'undoStatus' => 'final', 'sendAt' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 60), 'emailId' => 'd1'];
		$this->jobs->add('dan', 'a1', MailJob::SCHEDULED, self::NOW, ['emailId' => 'd1', 'submissionId' => 'sub1']);
		$this->jobs->runDue();
		$this->assertSame(['se' => true], $this->jmap->emails['d1']['mailboxIds']);
	}

	public function testSignedOutAccountsAreRetriedLater(): void {
		$this->jmap->down = true;
		$this->jobs->add('dan', 'a1', MailJob::SNOOZE, self::NOW, ['emailIds' => ['e1'], 'snoozedId' => 'zz']);
		$this->jobs->runDue();
		$job = array_values($this->rows)[0];
		$this->assertSame(1, $job->getAttempts());
		$this->assertSame(self::NOW + 1800, $job->getDue());
	}

	public function testJobsNeedAnOwnAccountAndAFutureTime(): void {
		foreach ([['other', self::NOW + 60], ['a1', self::NOW - 3600], ['a1', self::NOW + 400 * 86400]] as [$acct, $due]) {
			try {
				$this->jobs->add('dan', $acct, MailJob::SNOOZE, $due, []);
				$this->fail('accepted ' . $acct . ' ' . $due);
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
