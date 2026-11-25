<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Http\UpstreamClient;
use Psr\Log\LoggerInterface;

/**
 * Loads an account's inbox while Nextcloud renders the page, so the browser
 * can draw it the moment the app's script runs.
 *
 * Why: measured on this server, the browser's own JMAP request is answered
 * within about 0.9 s of navigation, but Nextcloud evaluates over a hundred
 * scripts of other apps on every page and the answer waits behind them;
 * rows appeared only at about 1.8 s. Fetching the same data here costs two
 * short server-side JMAP requests (mail server on the same host) and the
 * rows then paint at script start.
 *
 * The method calls mirror listCalls() in src/mail/store.ts; both must ask
 * for the same properties so the browser can use either result.
 */
class FirstScreenService {
	public const PAGE = 50;
	private const LIST_PROPERTIES = ['id', 'threadId', 'mailboxIds', 'keywords', 'from', 'to', 'subject', 'receivedAt', 'preview', 'hasAttachment', 'size'];
	private const SERVICE = 'The mail server';

	public function __construct(
		private UpstreamClient $http,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string,mixed> $session
	 * @return array<string,mixed>|null the JMAP responses keyed by call id, or null on any failure
	 */
	public function load(Access $access, array $session): ?array {
		try {
			$accountId = JmapSessionService::mailAccountId($session);
			$apiUrl = (string)$session['apiUrl'];
			$mailboxes = $this->call($access, $apiUrl, [['Mailbox/get', ['accountId' => $accountId], 'm']]);
			$inbox = null;
			foreach ($mailboxes['m']['list'] ?? [] as $mailbox) {
				if (($mailbox['role'] ?? null) === 'inbox') {
					$inbox = $mailbox['id'];
					break;
				}
			}
			if (!is_string($inbox)) {
				return null;
			}
			$list = $this->call($access, $apiUrl, [
				['Email/query', ['accountId' => $accountId, 'filter' => ['inMailbox' => $inbox], 'sort' => [['property' => 'receivedAt', 'isAscending' => false]], 'collapseThreads' => true, 'position' => 0, 'limit' => self::PAGE, 'calculateTotal' => true], 'q'],
				['Email/get', ['accountId' => $accountId, '#ids' => ['resultOf' => 'q', 'name' => 'Email/query', 'path' => '/ids'], 'properties' => ['threadId']], 't0'],
				['Thread/get', ['accountId' => $accountId, '#ids' => ['resultOf' => 't0', 'name' => 'Email/get', 'path' => '/list/*/threadId']], 't'],
				['Email/get', ['accountId' => $accountId, '#ids' => ['resultOf' => 't', 'name' => 'Thread/get', 'path' => '/list/*/emailIds'], 'properties' => self::LIST_PROPERTIES], 'e'],
			]);
			return ['inboxId' => $inbox, 'm' => $mailboxes['m'], 'q' => $list['q'], 't' => $list['t'], 'e' => $list['e']];
		} catch (\Throwable $e) {
			// The browser then loads the same data itself; nothing is lost
			// but the head start.
			$this->logger->info('First screen not preloaded: ' . $e->getMessage(), ['app' => 'tidings']);
			return null;
		}
	}

	/**
	 * @param list<array{0:string,1:array<string,mixed>,2:string}> $calls
	 * @return array<string,array<string,mixed>> arguments of each response by call id
	 */
	private function call(Access $access, string $apiUrl, array $calls): array {
		$json = $this->http->json(self::SERVICE, 'POST', $apiUrl, [
			'headers' => ['Authorization' => $access->authorization, 'Accept' => 'application/json'],
			'json' => ['using' => ['urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:mail'], 'methodCalls' => $calls],
			'timeout' => 5,
		]);
		$out = [];
		foreach ($json['methodResponses'] ?? [] as [$name, $args, $id]) {
			if ($name === 'error') {
				throw new \RuntimeException('JMAP ' . ($args['type'] ?? 'error') . ' for ' . $id);
			}
			$out[$id] = $args;
		}
		return $out;
	}
}
