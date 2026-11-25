<?php

declare(strict_types=1);

namespace OCA\Tidings\Search;

use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\IndexerClient;
use OCA\Tidings\Service\SemanticPreferences;
use OCA\Tidings\Service\ServerJmap;
use Psr\Log\LoggerInterface;

/**
 * Mail search for Nextcloud's own search bar: every mailbox of the user,
 * by words (the mail servers' full-text search, with matches in the
 * subject counted again) and, when the user switched it on, by meaning,
 * fused into one ranking as in the app. Trash and Junk are left out, and
 * a conversation appears once.
 *
 * A mailbox that cannot be reached (signed out, server down) is skipped;
 * the others still answer.
 */
class MailSearch {
	/** How many hits each source contributes before fusion. */
	private const PER_SOURCE = 40;

	public function __construct(
		private AccountStore $accounts,
		private ServerJmap $jmap,
		private IndexerClient $indexer,
		private SemanticPreferences $prefs,
		private AppSettings $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<array{account:string, emailId:string, subject:string, fromName:string, fromEmail:string, receivedAt:string, preview:string, meaning:bool}>
	 */
	public function search(string $userId, string $term, int $limit, int $offset = 0): array {
		$term = trim($term);
		if (mb_strlen($term) < 2) {
			return [];
		}
		/** @var array<string, array<string,mixed>> $mails by "account:id" */
		$mails = [];
		$skip = [];
		$text = [];
		$subject = [];
		$ids = [];
		foreach ($this->accounts->list($userId) as $account) {
			if (!$this->accounts->hasSecret($userId, $account)) {
				continue;
			}
			$ids[] = $account->id;
			try {
				$r = $this->jmap->request($userId, $account->id, [
					['Mailbox/get', ['accountId' => '#acc', 'properties' => ['role']], 'm'],
					['Email/query', ['accountId' => '#acc', 'filter' => ['text' => $term], 'sort' => [['property' => 'receivedAt', 'isAscending' => false]], 'limit' => self::PER_SOURCE], 't'],
					['Email/query', ['accountId' => '#acc', 'filter' => ['subject' => $term], 'sort' => [['property' => 'receivedAt', 'isAscending' => false]], 'limit' => self::PER_SOURCE], 's'],
					['Email/get', ['accountId' => '#acc', '#ids' => ['resultOf' => 't', 'name' => 'Email/query', 'path' => '/ids'], 'properties' => self::PROPERTIES], 'g'],
				]);
			} catch (\Throwable $e) {
				$this->logger->debug('Mail search skipped an account', ['exception' => $e]);
				continue;
			}
			$skip[$account->id] = self::hidden($r['m']);
			foreach ($r['g']['list'] ?? [] as $e) {
				$mails[$account->id . ':' . $e['id']] = $e + ['account' => $account->id];
			}
			foreach ($r['t']['ids'] ?? [] as $id) {
				$text[] = $account->id . ':' . $id;
			}
			foreach ($r['s']['ids'] ?? [] as $id) {
				$subject[] = $account->id . ':' . $id;
			}
		}
		// Across accounts the servers' lists are each newest first; keep that.
		$byDate = fn (string $a, string $b) => strcmp((string)($mails[$b]['receivedAt'] ?? ''), (string)($mails[$a]['receivedAt'] ?? ''));
		usort($text, $byDate);
		usort($subject, $byDate);
		$meaning = $this->meaning($userId, $ids, $term, $mails, $skip, count($text));
		$rows = [];
		$threads = [];
		foreach (Fusion::fuse([
			['ids' => $text, 'source' => 'text'],
			['ids' => $subject, 'source' => 'text'],
			['ids' => $meaning, 'source' => 'meaning'],
		]) as $hit) {
			$e = $mails[$hit['id']] ?? null;
			if ($e === null || array_intersect_key($e['mailboxIds'] ?? [], array_flip($skip[$e['account']] ?? [])) !== []) {
				continue;
			}
			$thread = $e['account'] . ':' . ($e['threadId'] ?? $e['id']);
			if (isset($threads[$thread])) {
				continue;
			}
			$threads[$thread] = true;
			$rows[] = [
				'account' => (string)$e['account'],
				'emailId' => (string)$e['id'],
				'subject' => (string)($e['subject'] ?? ''),
				'fromName' => (string)($e['from'][0]['name'] ?? ''),
				'fromEmail' => (string)($e['from'][0]['email'] ?? ''),
				'receivedAt' => (string)($e['receivedAt'] ?? ''),
				'preview' => (string)($e['preview'] ?? ''),
				'meaning' => $hit['meaning'] && !$hit['text'],
			];
		}
		return array_slice($rows, $offset, $limit);
	}

	private const PROPERTIES = ['subject', 'from', 'receivedAt', 'preview', 'mailboxIds', 'threadId'];

	/**
	 * Meaning hits, best first, fetched into $mails. Empty when search by
	 * meaning is off, not set up, or failing (words still answer).
	 *
	 * @param list<string> $accountIds
	 * @param array<string, array<string,mixed>> $mails
	 * @param array<string, list<string>> $skip
	 * @param int $wordHits how many mails the words found
	 * @return list<string>
	 */
	private function meaning(string $userId, array $accountIds, string $term, array &$mails, array $skip, int $wordHits): array {
		if ($accountIds === [] || !$this->settings->isSemanticAvailable() || !$this->prefs->isEnabled($userId)) {
			return [];
		}
		try {
			// Beside word matches only close meaning matches; alone, the best few.
			$hits = Fusion::strongHits($this->indexer->search($userId, $accountIds, mb_substr($term, 0, 500), 20), 0.07, $wordHits > 0 ? 1 : 3);
		} catch (\Throwable $e) {
			$this->logger->debug('Search by meaning failed in unified search', ['exception' => $e]);
			return [];
		}
		$missing = [];
		foreach ($hits as $h) {
			if (!isset($mails[$h['account'] . ':' . $h['emailId']]) && isset($skip[$h['account']])) {
				$missing[$h['account']][] = $h['emailId'];
			}
		}
		foreach ($missing as $account => $emailIds) {
			try {
				$r = $this->jmap->request($userId, $account, [['Email/get', ['accountId' => '#acc', 'ids' => $emailIds, 'properties' => self::PROPERTIES], 'g']]);
				foreach ($r['g']['list'] ?? [] as $e) {
					$mails[$account . ':' . $e['id']] = $e + ['account' => $account];
				}
			} catch (\Throwable $e) {
				$this->logger->debug('Mail search could not load meaning hits', ['exception' => $e]);
			}
		}
		return array_map(static fn ($h) => $h['account'] . ':' . $h['emailId'], $hits);
	}

	/**
	 * Trash and Junk of an account.
	 *
	 * @param array<string,mixed> $mailboxGet
	 * @return list<string>
	 */
	private static function hidden(array $mailboxGet): array {
		$out = [];
		foreach ($mailboxGet['list'] ?? [] as $m) {
			if (in_array($m['role'] ?? null, ['trash', 'junk'], true)) {
				$out[] = (string)$m['id'];
			}
		}
		return $out;
	}
}
