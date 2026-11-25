<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\IMemcache;

/**
 * Hands out working access for one account of a user, renewing OAuth tokens
 * when needed.
 *
 * The browser tab and the indexing service can both ask for a token at the
 * same moment. If the server rotates refresh tokens, two parallel refreshes
 * would race and the loser would hold a dead token, so a refresh runs under
 * a per-account lock in the shared cache, and whoever waits re-reads the
 * store afterwards instead of refreshing again.
 */
class TokenProvider {
	/** Renew when less than this many seconds are left. */
	public const REFRESH_MARGIN = 300;
	/** Password and token accounts: how long callers may reuse the header. */
	public const STATIC_TTL = 600;
	private const LOCK_TTL = 20;
	private const LOCK_WAIT_MS = 10000;

	private IMemcache $locks;

	public function __construct(
		private AccountStore $store,
		private OAuthService $oauth,
		private ITimeFactory $time,
		ICacheFactory $cacheFactory,
	) {
		$this->locks = $cacheFactory->createLocking('tidings-token');
	}

	/**
	 * @throws NotConnectedException when the account is unknown, has no secret, or was refused
	 * @throws UpstreamException when the mail server cannot be reached
	 */
	public function access(string $userId, string $accountId): Access {
		$account = $this->store->get($userId, $accountId);
		if ($account === null) {
			throw new NotConnectedException('This account is not connected.');
		}
		if ($account->isProxied()) {
			$credential = $this->store->credential($userId, $accountId);
			if ($credential === null) {
				throw new NotConnectedException('Sign in to ' . ($account->username ?: 'this account') . ' again.');
			}
			return new Access($account, $credential->authorizationHeader(), $this->time->getTime() + self::STATIC_TTL, null);
		}
		$grant = $this->store->grant($userId, $accountId);
		if ($grant === null) {
			throw new NotConnectedException('Sign in to ' . ($account->username ?: 'this account') . ' again.');
		}
		if ($grant->expiresWithin($this->time->getTime(), self::REFRESH_MARGIN)) {
			$grant = $this->refreshLocked($userId, $account);
		}
		return new Access($account, 'Bearer ' . $grant->accessToken, $grant->expiresAt, $grant->accessToken);
	}

	private function refreshLocked(string $userId, Account $account): Grant {
		$key = 'refresh:' . $userId . ':' . $account->id;
		$waited = 0;
		while (!$this->locks->add($key, 1, self::LOCK_TTL)) {
			if ($waited >= self::LOCK_WAIT_MS) {
				throw new UpstreamException('Timed out waiting for another sign-in renewal.');
			}
			usleep(100_000);
			$waited += 100;
		}
		try {
			// Someone else may have refreshed while we waited for the lock.
			$grant = $this->store->grant($userId, $account->id);
			if ($grant === null) {
				throw new NotConnectedException('Sign in to ' . ($account->username ?: 'this account') . ' again.');
			}
			if (!$grant->expiresWithin($this->time->getTime(), self::REFRESH_MARGIN)) {
				return $grant;
			}
			$renewed = $this->oauth->refresh($account->server, $grant);
			if ($renewed === null) {
				// Refused for good. Drop the secret but keep the account, so
				// the app shows "sign in again" for this mailbox only.
				$this->store->dropSecret($userId, $account->id);
				throw new NotConnectedException('The sign-in to ' . ($account->username ?: 'this account') . ' has expired.');
			}
			$this->store->putGrant($userId, $account->id, $renewed);
			return $renewed;
		} finally {
			$this->locks->remove($key);
		}
	}
}
