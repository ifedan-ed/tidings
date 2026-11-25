<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;

/**
 * Each account as the browser needs it: who it is, whether it works, and if
 * so the session and (for OAuth accounts) a current access token.
 *
 * One account failing (expired sign-in, server down) never hides the
 * others; it comes back with its own error and the rest work.
 */
class AccountViews {
	public function __construct(
		private AccountStore $store,
		private TokenProvider $tokens,
		private JmapSessionService $sessions,
	) {
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function all(string $userId): array {
		return array_map(fn (Account $a) => $this->one($userId, $a)['view'], $this->store->list($userId));
	}

	/**
	 * @return array{view:array<string,mixed>, access:?Access, session:?array<string,mixed>}
	 *                                                                        the browser view, plus the access and raw session for server-side use
	 */
	public function one(string $userId, Account $account): array {
		$view = [
			'id' => $account->id,
			'server' => $account->server,
			'auth' => $account->auth,
			'username' => $account->username,
			'connected' => false,
			'error' => '',
		];
		try {
			$access = $this->tokens->access($userId, $account->id);
			$session = $this->sessions->get($userId, $access);
			$view['username'] = (string)($session['username'] ?? $account->username);
			$view['connected'] = true;
			$view['session'] = $this->sessions->forBrowser($account, $session);
			$view['token'] = $access->accessToken !== null
				? ['accessToken' => $access->accessToken, 'expiresAt' => $access->expiresAt]
				: null;
			return ['view' => $view, 'access' => $access, 'session' => $session];
		} catch (NotConnectedException $e) {
			$view['error'] = $e->getMessage();
			$view['needsSignIn'] = true;
		} catch (UpstreamException $e) {
			// Signed in, but the server cannot be reached right now: the app
			// shows the error with a retry, not a sign-in button.
			$view['error'] = $e->getMessage();
			$view['needsSignIn'] = false;
		}
		return ['view' => $view, 'access' => null, 'session' => null];
	}
}
