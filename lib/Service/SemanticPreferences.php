<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\AppInfo\Application;
use OCP\IConfig;

/**
 * The per-user switch for search by meaning. Off unless the user turns it
 * on: only then does the indexer read and embed that user's mail. When on,
 * every connected account of the user is indexed, each one on its own.
 */
class SemanticPreferences {
	private const KEY = 'semantic_enabled';

	public function __construct(
		private IConfig $config,
		private AccountStore $accounts,
	) {
	}

	public function isEnabled(string $userId): bool {
		return $this->config->getUserValue($userId, Application::APP_ID, self::KEY, '0') === '1';
	}

	public function setEnabled(string $userId, bool $enabled): void {
		if ($enabled) {
			$this->config->setUserValue($userId, Application::APP_ID, self::KEY, '1');
		} else {
			$this->config->deleteUserValue($userId, Application::APP_ID, self::KEY);
		}
	}

	/**
	 * The mailboxes the indexer should work on: every account with a secret,
	 * of every user who switched search by meaning on.
	 *
	 * @return list<array{user:string, account:string}>
	 */
	public function indexedMailboxes(): array {
		$out = [];
		$users = array_map('strval', $this->config->getUsersForUserValue(Application::APP_ID, self::KEY, '1'));
		sort($users);
		foreach ($users as $userId) {
			foreach ($this->accounts->list($userId) as $account) {
				if ($this->accounts->hasSecret($userId, $account)) {
					$out[] = ['user' => $userId, 'account' => $account->id];
				}
			}
		}
		return $out;
	}
}
