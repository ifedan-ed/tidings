<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IURLGenerator;

/**
 * Fetches an account's JMAP session object (RFC 8620 section 2).
 *
 * The page embeds each session next to its access token, so the browser's
 * first request can already be the mailbox-and-inbox query instead of a
 * session fetch first. Sessions change rarely; a short cache saves the
 * round trip on page loads without hiding changes for long.
 */
class JmapSessionService {
	private const TTL = 300;
	private const SERVICE = 'The mail server';

	private ICache $cache;

	public function __construct(
		private UpstreamClient $http,
		private AccountStore $accounts,
		private IURLGenerator $urls,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('tidings-session');
	}

	public static function sessionUrl(string $server): string {
		return $server . '/.well-known/jmap';
	}

	/**
	 * The session as the mail server gives it. Also records the session's
	 * username on the account, which names the account in the app.
	 *
	 * @return array<string,mixed>
	 */
	public function get(string $userId, Access $access): array {
		$account = $access->account;
		// Keyed by account and credential: a new sign-in (maybe as another
		// mailbox) must never see the previous session.
		$key = $userId . ':' . $account->id . ':' . substr(hash('sha256', $access->authorization), 0, 16);
		$cached = $this->cache->get($key);
		if (is_array($cached)) {
			return $cached;
		}
		$session = $this->fetch($account->server, $access->authorization);
		$this->cache->set($key, $session, self::TTL);
		$username = (string)($session['username'] ?? '');
		if ($username !== '' && $username !== $account->username) {
			$this->accounts->save($userId, $account->withUsername($username));
		}
		return $session;
	}

	/**
	 * Load a session with a given Authorization header, without any account
	 * (used to check a password or token before it is saved).
	 *
	 * @return array<string,mixed>
	 */
	public function fetch(string $server, #[\SensitiveParameter] string $authorization): array {
		$result = $this->http->request(self::SERVICE, 'GET', self::sessionUrl($server), [
			'headers' => ['Authorization' => $authorization, 'Accept' => 'application/json'],
		]);
		if ($result['status'] === 401 || $result['status'] === 403) {
			throw new NotConnectedException('The mail server refused the sign-in.');
		}
		if ($result['status'] !== 200 || $result['json'] === null || !isset($result['json']['apiUrl'])) {
			throw new UpstreamException(sprintf('No JMAP mail service was found there (HTTP %d).', $result['status']));
		}
		self::mailAccountId($result['json']);
		return $result['json'];
	}

	/**
	 * The session as the browser should see it. OAuth accounts: unchanged,
	 * the browser calls the server itself. Password and token accounts: the
	 * API, upload and download URLs point at this app's proxy, which adds the
	 * secret server side, and there is no push URL (the browser polls).
	 *
	 * @param array<string,mixed> $session
	 * @return array<string,mixed>
	 */
	public function forBrowser(Account $account, array $session): array {
		if (!$account->isProxied()) {
			return $session;
		}
		$base = $this->urls->linkToRoute('tidings.proxy.api', ['accountId' => $account->id]);
		$session['apiUrl'] = $base;
		$session['uploadUrl'] = $this->urls->linkToRoute('tidings.proxy.upload', ['accountId' => $account->id]) . '?jmapAccount={accountId}';
		$session['downloadUrl'] = $this->urls->linkToRoute('tidings.proxy.download', ['accountId' => $account->id])
			. '?jmapAccount={accountId}&blobId={blobId}&name={name}&type={type}';
		$session['eventSourceUrl'] = '';
		return $session;
	}

	/** The account that holds the user's own mail. */
	public static function mailAccountId(array $session): string {
		$id = $session['primaryAccounts']['urn:ietf:params:jmap:mail'] ?? null;
		if (!is_string($id) || $id === '') {
			throw new UpstreamException('The mail server session has no mail account.');
		}
		return $id;
	}
}
