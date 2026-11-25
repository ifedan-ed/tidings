<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Db\MailJob;
use OCA\Tidings\Db\MailJobMapper;
use OCA\Tidings\Exception\NotConnectedException;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Mail jobs that run on the server, so they happen with every browser
 * closed:
 *
 * - snooze: the conversation sits in the Snoozed folder until the chosen
 *   time, then returns to the Inbox, unread and at the top;
 * - remind: if nobody but the user wrote in the conversation by the chosen
 *   time, the sent message comes back to the Inbox, unread and at the top;
 * - scheduled: the mail server holds the message (FUTURERELEASE); once it
 *   went out, the copy moves from Scheduled to Sent.
 *
 * "At the top": JMAP emails are immutable and the Inbox is ordered by
 * receivedAt, so the newest message is imported again from its own blob
 * (no download) with receivedAt = now, and the old copy removed. Message-ID
 * and threading stay the same.
 */
class MailJobs {
	/** Longest snooze or reminder accepted. */
	public const MAX_AHEAD = 366 * 86400;
	/** A job that keeps failing is dropped after this many tries. */
	private const MAX_ATTEMPTS = 96;
	/** Per run of the background job. */
	private const BATCH = 200;
	public const REMIND_KEYWORD = '$remind';
	public const SNOOZED_KEYWORD = '$snoozed';

	public function __construct(
		private MailJobMapper $jobs,
		private ServerJmap $jmap,
		private AccountStore $accounts,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function add(string $userId, string $accountId, string $kind, int $due, array $data): MailJob {
		if ($this->accounts->get($userId, $accountId) === null) {
			throw new \InvalidArgumentException('Unknown mail account.');
		}
		if (!in_array($kind, [MailJob::SNOOZE, MailJob::REMIND, MailJob::SCHEDULED], true)) {
			throw new \InvalidArgumentException('Unknown job.');
		}
		$now = $this->time->getTime();
		if ($due <= $now - 60 || $due > $now + self::MAX_AHEAD) {
			throw new \InvalidArgumentException('Choose a time in the future, within a year.');
		}
		$job = new MailJob();
		$job->setUserId($userId);
		$job->setAccountId($accountId);
		$job->setKind($kind);
		$job->setDue($due);
		$job->setPayload($data);
		$job->setAttempts(0);
		$job->setCreated($now);
		return $this->jobs->insert($job);
	}

	/** @return list<array<string,mixed>> */
	public function list(string $userId, string $accountId): array {
		return array_map(static fn (MailJob $j) => $j->toArray(), $this->jobs->forAccount($userId, $accountId));
	}

	public function cancel(string $userId, int $id): bool {
		$job = $this->jobs->forUser($userId, $id);
		if ($job === null) {
			return false;
		}
		$this->jobs->delete($job);
		return true;
	}

	/** Run one job now ("Unsnooze"). */
	public function runNow(string $userId, int $id): bool {
		$job = $this->jobs->forUser($userId, $id);
		if ($job === null) {
			return false;
		}
		$this->runOne($job);
		return true;
	}

	/** Run every due job; returns how many finished. */
	public function runDue(): int {
		$done = 0;
		foreach ($this->jobs->due($this->time->getTime(), self::BATCH) as $job) {
			$done += $this->runOne($job) ? 1 : 0;
		}
		return $done;
	}

	private function runOne(MailJob $job): bool {
		try {
			$next = match ($job->getKind()) {
				MailJob::SNOOZE => $this->wake($job),
				MailJob::REMIND => $this->remind($job),
				MailJob::SCHEDULED => $this->scheduled($job),
				default => null,
			};
		} catch (\Throwable $e) {
			// Signed out or the server is down: try again later, not forever.
			$attempts = $job->getAttempts() + 1;
			if ($attempts >= self::MAX_ATTEMPTS) {
				$this->logger->warning('Dropping a mail job after repeated failures', ['kind' => $job->getKind(), 'exception' => $e]);
				$this->jobs->delete($job);
				return false;
			}
			$job->setAttempts($attempts);
			$job->setDue($this->time->getTime() + ($e instanceof NotConnectedException ? 1800 : 300));
			$this->jobs->update($job);
			return false;
		}
		if ($next === null) {
			$this->jobs->delete($job);
			return true;
		}
		$job->setDue($next);
		$this->jobs->update($job);
		return false;
	}

	/**
	 * Bring a snoozed conversation back. Messages the user moved out of
	 * Snoozed meanwhile are left where they are.
	 */
	private function wake(MailJob $job): ?int {
		$d = $job->payload();
		$ids = array_values(array_filter((array)($d['emailIds'] ?? []), 'is_string'));
		$snoozed = (string)($d['snoozedId'] ?? '');
		$r = $this->jmap->request($job->getUserId(), $job->getAccountId(), [
			['Mailbox/get', ['accountId' => '#acc', 'properties' => ['role', 'name', 'parentId']], 'm'],
			['Email/get', ['accountId' => '#acc', 'ids' => $ids, 'properties' => ['mailboxIds', 'keywords', 'blobId', 'receivedAt']], 'e'],
		]);
		$inbox = self::roleId($r['m'], 'inbox');
		$here = array_values(array_filter($r['e']['list'] ?? [], static fn ($e) => isset($e['mailboxIds'][$snoozed])));
		if ($inbox === null || $here === []) {
			return null;
		}
		usort($here, static fn ($a, $b) => strcmp((string)$b['receivedAt'], (string)$a['receivedAt']));
		$newest = array_shift($here);
		$update = [];
		foreach ($here as $e) {
			$update[$e['id']] = ["mailboxIds/$snoozed" => null, "mailboxIds/$inbox" => true, 'keywords/' . self::SNOOZED_KEYWORD => null];
		}
		$mailboxes = $newest['mailboxIds'];
		unset($mailboxes[$snoozed]);
		$mailboxes[$inbox] = true;
		$keywords = $newest['keywords'] ?? [];
		unset($keywords['$seen'], $keywords[self::SNOOZED_KEYWORD]);
		$this->bringToTop($job, $newest, $mailboxes, $keywords, $update);
		return null;
	}

	/**
	 * After the chosen time: was there an answer? If not, the sent message
	 * comes back to the Inbox. Any message in the conversation from someone
	 * other than the user, newer than the sent one, counts as an answer.
	 */
	private function remind(MailJob $job): ?int {
		$d = $job->payload();
		$id = (string)($d['emailId'] ?? '');
		$r = $this->jmap->request($job->getUserId(), $job->getAccountId(), [
			['Mailbox/get', ['accountId' => '#acc', 'properties' => ['role', 'name', 'parentId']], 'm'],
			['Identity/get', ['accountId' => '#acc', 'properties' => ['email']], 'i'],
			['Email/get', ['accountId' => '#acc', 'ids' => [$id], 'properties' => ['threadId', 'mailboxIds', 'keywords', 'blobId', 'receivedAt', 'sentAt']], 'e'],
		]);
		$sent = $r['e']['list'][0] ?? null;
		$inbox = self::roleId($r['m'], 'inbox');
		if ($sent === null || $inbox === null) {
			return null;
		}
		// Still waiting to be sent: look again a little later.
		$scheduled = self::roleId($r['m'], 'scheduled');
		if ($scheduled !== null && isset($sent['mailboxIds'][$scheduled])) {
			return $this->time->getTime() + 900;
		}
		$own = array_map('strtolower', array_column($r['i']['list'] ?? [], 'email'));
		$account = $this->accounts->get($job->getUserId(), $job->getAccountId());
		if ($account !== null && $account->username !== '') {
			$own[] = strtolower($account->username);
		}
		$t = $this->jmap->request($job->getUserId(), $job->getAccountId(), [
			['Email/query', ['accountId' => '#acc', 'filter' => ['inThread' => $sent['threadId']], 'limit' => 200], 'q'],
			['Email/get', ['accountId' => '#acc', '#ids' => ['resultOf' => 'q', 'name' => 'Email/query', 'path' => '/ids'], 'properties' => ['from', 'receivedAt']], 'g'],
		]);
		foreach ($t['g']['list'] ?? [] as $e) {
			$from = strtolower((string)($e['from'][0]['email'] ?? ''));
			if ($e['id'] !== $id && $from !== '' && !in_array($from, $own, true) && strcmp((string)$e['receivedAt'], (string)$sent['receivedAt']) > 0) {
				return null;
			}
		}
		$mailboxes = $sent['mailboxIds'];
		$mailboxes[$inbox] = true;
		$keywords = $sent['keywords'] ?? [];
		unset($keywords['$seen'], $keywords['$draft']);
		$keywords[self::REMIND_KEYWORD] = true;
		$this->bringToTop($job, $sent, $mailboxes, $keywords, []);
		return null;
	}

	/** Once the server sent a scheduled message, file it under Sent. */
	private function scheduled(MailJob $job): ?int {
		$d = $job->payload();
		$r = $this->jmap->request($job->getUserId(), $job->getAccountId(), [
			['Mailbox/get', ['accountId' => '#acc', 'properties' => ['role', 'name', 'parentId']], 'm'],
			['EmailSubmission/get', ['accountId' => '#acc', 'ids' => [(string)($d['submissionId'] ?? '')], 'properties' => ['undoStatus', 'sendAt', 'emailId']], 's'],
		]);
		$sub = $r['s']['list'][0] ?? null;
		if ($sub === null || $sub['undoStatus'] === 'canceled') {
			return null;
		}
		if ($sub['undoStatus'] === 'pending') {
			$at = strtotime((string)($sub['sendAt'] ?? '')) ?: 0;
			return max($this->time->getTime() + 120, $at + 60);
		}
		$sent = self::roleId($r['m'], 'sent');
		$scheduled = self::roleId($r['m'], 'scheduled');
		if ($sent !== null && $scheduled !== null) {
			$this->jmap->request($job->getUserId(), $job->getAccountId(), [
				['Email/set', ['accountId' => '#acc', 'update' => [(string)$sub['emailId'] => ["mailboxIds/$scheduled" => null, "mailboxIds/$sent" => true]]], 'u'],
			]);
		}
		return null;
	}

	/**
	 * Replace $email with a copy received now, with the given folders and
	 * keywords; $update moves other messages in the same request.
	 *
	 * @param array<string,mixed> $email
	 * @param array<string,bool> $mailboxes
	 * @param array<string,bool> $keywords
	 * @param array<string,array<string,mixed>> $update
	 */
	private function bringToTop(MailJob $job, array $email, array $mailboxes, array $keywords, array $update): void {
		$now = gmdate('Y-m-d\TH:i:s\Z', $this->time->getTime());
		$r = $this->jmap->request($job->getUserId(), $job->getAccountId(), [
			['Email/import', ['accountId' => '#acc', 'emails' => ['n' => ['blobId' => $email['blobId'], 'mailboxIds' => $mailboxes, 'keywords' => (object)$keywords, 'receivedAt' => $now]]], 'i'],
		]);
		if (isset($r['i']['created']['n'])) {
			$this->jmap->request($job->getUserId(), $job->getAccountId(), [
				['Email/set', ['accountId' => '#acc', 'destroy' => [$email['id']]] + ($update !== [] ? ['update' => $update] : []), 's'],
			]);
			return;
		}
		// The server would not import: move it in place instead (it comes
		// back, though not at the top).
		$patch = ['mailboxIds' => $mailboxes, 'keywords' => (object)$keywords];
		$this->jmap->request($job->getUserId(), $job->getAccountId(), [
			['Email/set', ['accountId' => '#acc', 'update' => [$email['id'] => $patch] + $update], 's'],
		]);
	}

	/**
	 * The folder with a role. Snoozed and Scheduled may be plain folders of
	 * that name on servers that do not know those roles (the app creates
	 * them so; see src/mail/mailboxes.ts).
	 *
	 * @param array<string,mixed> $mailboxGet
	 */
	private static function roleId(array $mailboxGet, string $role): ?string {
		$named = ['snoozed' => 'snoozed', 'scheduled' => 'scheduled'][$role] ?? null;
		$byName = null;
		foreach ($mailboxGet['list'] ?? [] as $m) {
			if (($m['role'] ?? null) === $role) {
				return (string)$m['id'];
			}
			if ($named !== null && empty($m['role']) && empty($m['parentId']) && strtolower((string)($m['name'] ?? '')) === $named) {
				$byName ??= (string)$m['id'];
			}
		}
		return $byName;
	}
}
