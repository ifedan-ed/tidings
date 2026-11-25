<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

/**
 * An OAuth grant from the mail server: a short-lived access token and the
 * refresh token that renews it. Immutable; a refresh produces a new Grant.
 */
final class Grant {
	public function __construct(
		public readonly string $accessToken,
		public readonly string $refreshToken,
		/** Unix time at which the access token stops working. */
		public readonly int $expiresAt,
	) {
	}

	/**
	 * Build from a token endpoint response. A refresh response may omit the
	 * refresh token (the old one stays valid), so $previousRefresh fills in.
	 *
	 * @param array<string,mixed> $response
	 */
	public static function fromTokenResponse(array $response, int $now, string $previousRefresh = ''): self {
		$access = $response['access_token'] ?? null;
		if (!is_string($access) || $access === '') {
			throw new \UnexpectedValueException('The token response has no access token.');
		}
		$refresh = $response['refresh_token'] ?? $previousRefresh;
		if (!is_string($refresh) || $refresh === '') {
			throw new \UnexpectedValueException('The token response has no refresh token.');
		}
		$expiresIn = (int)($response['expires_in'] ?? 0);
		if ($expiresIn <= 0) {
			throw new \UnexpectedValueException('The token response has no expiry.');
		}
		return new self($access, $refresh, $now + $expiresIn);
	}

	/** @return array{a:string,r:string,e:int} */
	public function toArray(): array {
		return ['a' => $this->accessToken, 'r' => $this->refreshToken, 'e' => $this->expiresAt];
	}

	/** @param mixed $data */
	public static function fromArray($data): ?self {
		if (!is_array($data) || !isset($data['a'], $data['r'], $data['e'])) {
			return null;
		}
		return new self((string)$data['a'], (string)$data['r'], (int)$data['e']);
	}

	/** True when the token has less than $margin seconds left. */
	public function expiresWithin(int $now, int $margin): bool {
		return $this->expiresAt - $now < $margin;
	}
}
