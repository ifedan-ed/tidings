<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\AppInfo\Application;
use OCP\IConfig;
use OCP\Security\ICredentialsManager;

/**
 * The mailboxes of each Nextcloud user, and their secrets.
 *
 * Two places, on purpose:
 * - The account list (server, sign-in kind, username) is plain JSON in the
 *   user's app preferences: nothing secret, and the page needs it on every
 *   load.
 * - Each account's secret (an OAuth grant, or a password or token) is a
 *   separate entry in Nextcloud's credentials store, which encrypts it with
 *   the instance secret. No secret is ever stored in plain text, and one
 *   account's secret can be replaced or deleted without touching another.
 *
 * Users of the first version had one grant under "tidings::grant"; it is
 * moved into an account on the main mail server the first time the list is
 * read.
 */
class AccountStore {
	private const PREF = 'accounts';
	private const LEGACY_GRANT = 'tidings::grant';
	private const SECRET_PREFIX = 'tidings::account::';
	/** More than anyone needs; keeps a runaway client from filling preferences. */
	public const MAX_ACCOUNTS = 20;

	public function __construct(
		private IConfig $config,
		private ICredentialsManager $credentials,
		private AppSettings $settings,
	) {
	}

	/** @return list<Account> in the order they were added */
	public function list(string $userId): array {
		$raw = $this->config->getUserValue($userId, Application::APP_ID, self::PREF, '');
		if ($raw === '') {
			return $this->migrateLegacy($userId);
		}
		$decoded = json_decode($raw, true);
		$accounts = [];
		foreach (is_array($decoded) ? $decoded : [] as $item) {
			$account = Account::fromArray($item);
			if ($account !== null) {
				$accounts[] = $account;
			}
		}
		return $accounts;
	}

	public function get(string $userId, string $accountId): ?Account {
		foreach ($this->list($userId) as $account) {
			if ($account->id === $accountId) {
				return $account;
			}
		}
		return null;
	}

	/** The account on $server signed in as $username, if already connected. */
	public function find(string $userId, string $server, string $username): ?Account {
		if ($username === '') {
			return null;
		}
		foreach ($this->list($userId) as $account) {
			if ($account->server === $server && strcasecmp($account->username, $username) === 0) {
				return $account;
			}
		}
		return null;
	}

	/** Insert, or replace the account with the same id (keeping its place). */
	public function save(string $userId, Account $account): void {
		$accounts = $this->list($userId);
		$replaced = false;
		foreach ($accounts as $i => $existing) {
			if ($existing->id === $account->id) {
				$accounts[$i] = $account;
				$replaced = true;
			}
		}
		if (!$replaced) {
			if (count($accounts) >= self::MAX_ACCOUNTS) {
				throw new \InvalidArgumentException('No more accounts can be added.');
			}
			$accounts[] = $account;
		}
		$this->write($userId, $accounts);
	}

	/** Forget the account and its secret. */
	public function remove(string $userId, string $accountId): void {
		$this->credentials->delete($userId, self::SECRET_PREFIX . $accountId);
		$this->write($userId, array_values(array_filter($this->list($userId), static fn (Account $a) => $a->id !== $accountId)));
	}

	public function grant(string $userId, string $accountId): ?Grant {
		return Grant::fromArray($this->credentials->retrieve($userId, self::SECRET_PREFIX . $accountId));
	}

	public function putGrant(string $userId, string $accountId, Grant $grant): void {
		$this->credentials->store($userId, self::SECRET_PREFIX . $accountId, $grant->toArray());
	}

	public function credential(string $userId, string $accountId): ?StaticCredential {
		return StaticCredential::fromArray($this->credentials->retrieve($userId, self::SECRET_PREFIX . $accountId));
	}

	public function putCredential(string $userId, string $accountId, StaticCredential $credential): void {
		$this->credentials->store($userId, self::SECRET_PREFIX . $accountId, $credential->toArray());
	}

	/** Drop the secret but keep the account listed, so it shows "sign in again". */
	public function dropSecret(string $userId, string $accountId): void {
		$this->credentials->delete($userId, self::SECRET_PREFIX . $accountId);
	}

	public function hasSecret(string $userId, Account $account): bool {
		return $account->isProxied()
			? $this->credential($userId, $account->id) !== null
			: $this->grant($userId, $account->id) !== null;
	}

	/** @param list<Account> $accounts */
	private function write(string $userId, array $accounts): void {
		if ($accounts === []) {
			$this->config->deleteUserValue($userId, Application::APP_ID, self::PREF);
			return;
		}
		$this->config->setUserValue($userId, Application::APP_ID, self::PREF, json_encode(array_map(static fn (Account $a) => $a->toArray(), $accounts), JSON_THROW_ON_ERROR));
	}

	/**
	 * The single grant of the first version becomes the first account. Its
	 * username is unknown until the session is next loaded.
	 *
	 * @return list<Account>
	 */
	private function migrateLegacy(string $userId): array {
		$legacy = Grant::fromArray($this->credentials->retrieve($userId, self::LEGACY_GRANT));
		if ($legacy === null || !$this->settings->isConfigured()) {
			return [];
		}
		$account = new Account(Account::newId(), $this->settings->getJmapUrl(), Account::AUTH_OAUTH, '', time());
		$this->putGrant($userId, $account->id, $legacy);
		$this->write($userId, [$account]);
		$this->credentials->delete($userId, self::LEGACY_GRANT);
		return [$account];
	}
}
