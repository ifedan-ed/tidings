<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

/**
 * What it takes to call one account's mail server right now: the
 * Authorization header value and how long it stays good.
 *
 * For OAuth accounts this is a bearer access token (also given to the
 * browser). For password and token accounts it is built from the stored
 * secret and only ever used server side.
 */
final class Access {
	public function __construct(
		public readonly Account $account,
		#[\SensitiveParameter]
		public readonly string $authorization,
		/** Unix time after which the header should be asked for again. */
		public readonly int $expiresAt,
		/** The bare access token, for OAuth accounts only. */
		#[\SensitiveParameter]
		public readonly ?string $accessToken,
	) {
	}

	public function __debugInfo(): array {
		return ['account' => $this->account->id, 'expiresAt' => $this->expiresAt];
	}
}
