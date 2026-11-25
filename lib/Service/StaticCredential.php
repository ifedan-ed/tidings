<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

/**
 * A password or API token for a mail server without OAuth sign-in (or where
 * the user chose an app password). Kept only in Nextcloud's encrypted
 * credentials store and used only server side: the browser reaches such an
 * account through the app's JMAP proxy and never sees the secret.
 */
final class StaticCredential {
	public function __construct(
		public readonly string $kind,
		public readonly string $username,
		#[\SensitiveParameter]
		public readonly string $secret,
	) {
	}

	/** The HTTP Authorization header value for the mail server. */
	public function authorizationHeader(): string {
		if ($this->kind === Account::AUTH_TOKEN) {
			return 'Bearer ' . $this->secret;
		}
		return 'Basic ' . base64_encode($this->username . ':' . $this->secret);
	}

	/** @return array{t:string, u:string, s:string} */
	public function toArray(): array {
		return ['t' => $this->kind, 'u' => $this->username, 's' => $this->secret];
	}

	/** @param mixed $data */
	public static function fromArray($data): ?self {
		if (!is_array($data) || !isset($data['t'], $data['s']) || !in_array($data['t'], [Account::AUTH_PASSWORD, Account::AUTH_TOKEN], true)) {
			return null;
		}
		return new self((string)$data['t'], (string)($data['u'] ?? ''), (string)$data['s']);
	}

	public function __debugInfo(): array {
		// Keep the secret out of var_dump and exception traces.
		return ['kind' => $this->kind, 'username' => $this->username];
	}
}
