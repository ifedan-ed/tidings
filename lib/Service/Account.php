<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

/**
 * One mailbox a Nextcloud user has connected. Several per user are allowed,
 * on the same mail server or on different ones.
 *
 * This object holds only what is safe to show and to keep in plain user
 * preferences. The secret (an OAuth grant, or a password or token) lives
 * apart in Nextcloud's encrypted credentials store, see AccountStore.
 */
final class Account {
	/** Signed in through the mail server's OAuth; the browser talks to it directly. */
	public const AUTH_OAUTH = 'oauth';
	/** A password or app password; JMAP calls go through Nextcloud. */
	public const AUTH_PASSWORD = 'password';
	/** A long-lived API token (e.g. Fastmail); JMAP calls go through Nextcloud. */
	public const AUTH_TOKEN = 'token';

	public function __construct(
		/** Short random id, stable for the life of the account. */
		public readonly string $id,
		/** Mail server base URL; the JMAP session is <server>/.well-known/jmap. */
		public readonly string $server,
		public readonly string $auth,
		/** The JMAP session's username, filled in once the session is known. */
		public readonly string $username,
		public readonly int $addedAt,
	) {
	}

	public static function newId(): string {
		return bin2hex(random_bytes(5));
	}

	/** Password and token accounts never hand their secret to the browser. */
	public function isProxied(): bool {
		return $this->auth !== self::AUTH_OAUTH;
	}

	public function withUsername(string $username): self {
		return new self($this->id, $this->server, $this->auth, $username, $this->addedAt);
	}

	/** @return array{id:string, server:string, auth:string, username:string, addedAt:int} */
	public function toArray(): array {
		return ['id' => $this->id, 'server' => $this->server, 'auth' => $this->auth, 'username' => $this->username, 'addedAt' => $this->addedAt];
	}

	/** @param mixed $data */
	public static function fromArray($data): ?self {
		if (!is_array($data) || !is_string($data['id'] ?? null) || !is_string($data['server'] ?? null)) {
			return null;
		}
		$auth = (string)($data['auth'] ?? self::AUTH_OAUTH);
		if (!in_array($auth, [self::AUTH_OAUTH, self::AUTH_PASSWORD, self::AUTH_TOKEN], true)) {
			return null;
		}
		return new self($data['id'], $data['server'], $auth, (string)($data['username'] ?? ''), (int)($data['addedAt'] ?? 0));
	}
}
