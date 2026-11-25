<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\NotConfiguredException;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;

/**
 * Calls the indexing service (the Go container that embeds mail and keeps
 * the vectors). Every call carries the shared secret. The indexer normally
 * lives on a private Docker network, so local addresses are allowed for
 * these calls only.
 *
 * The indexer keeps each account of each user apart: vectors carry both
 * the Nextcloud user and the account id, and every search names both.
 */
class IndexerClient {
	private const SERVICE = 'The search indexer';

	public function __construct(
		private AppSettings $settings,
		private UpstreamClient $http,
	) {
	}

	/**
	 * Progress per account.
	 *
	 * @return array<string,mixed>
	 */
	public function status(string $userId): array {
		return $this->call('GET', '/v1/users/' . rawurlencode($userId));
	}

	/**
	 * @param list<string> $accounts the accounts to search (all must be the user's)
	 * @return list<array{account:string, emailId:string, score:float}>
	 */
	public function search(string $userId, array $accounts, string $query, int $limit): array {
		return self::hits($this->call('POST', '/v1/search', ['user' => $userId, 'accounts' => array_values($accounts), 'query' => $query, 'limit' => $limit]));
	}

	/**
	 * Mail like one message (by its own vectors), in the given accounts.
	 *
	 * @param list<string> $accounts
	 * @return list<array{account:string, emailId:string, score:float}>
	 */
	public function similar(string $userId, array $accounts, string $account, string $emailId, int $limit): array {
		$json = $this->call('POST', '/v1/similar', ['user' => $userId, 'accounts' => array_values($accounts), 'account' => $account, 'emailId' => $emailId, 'limit' => $limit]);
		return self::hits($json);
	}

	/**
	 * @param array<string,mixed> $json
	 * @return list<array{account:string, emailId:string, score:float}>
	 */
	private static function hits(array $json): array {
		$results = [];
		foreach ($json['results'] ?? [] as $row) {
			if (isset($row['emailId'], $row['account'])) {
				$results[] = ['account' => (string)$row['account'], 'emailId' => (string)$row['emailId'], 'score' => (float)($row['score'] ?? 0)];
			}
		}
		return $results;
	}

	/** Ask the indexer to pick the user's accounts up now instead of on its next poll. */
	public function sync(string $userId): void {
		$this->call('POST', '/v1/users/' . rawurlencode($userId) . '/sync');
	}

	/** Remove every vector of the user, all accounts. */
	public function forget(string $userId): void {
		$this->call('DELETE', '/v1/users/' . rawurlencode($userId));
	}

	/** Remove the vectors of one account. */
	public function forgetAccount(string $userId, string $accountId): void {
		$this->call('DELETE', '/v1/users/' . rawurlencode($userId) . '/accounts/' . rawurlencode($accountId));
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array<string,mixed>
	 */
	private function call(string $method, string $path, ?array $body = null): array {
		if (!$this->settings->isSemanticAvailable()) {
			throw new NotConfiguredException('Search by meaning is not set up on this server.');
		}
		$options = [
			'headers' => ['Authorization' => 'Bearer ' . $this->settings->getIndexerSecret(), 'Accept' => 'application/json'],
			'nextcloud' => ['allow_local_address' => true],
			'timeout' => 20,
		];
		if ($body !== null) {
			$options['json'] = $body;
		}
		$result = $this->http->request(self::SERVICE, $method, $this->settings->getIndexerUrl() . $path, $options);
		if ($result['status'] >= 200 && $result['status'] < 300) {
			return $result['json'] ?? [];
		}
		// The indexer phrases its errors for people ("the embedding model is
		// not reachable"), so pass them on instead of a bare status code.
		$message = $result['json']['error'] ?? sprintf('%s answered HTTP %d.', self::SERVICE, $result['status']);
		throw new UpstreamException((string)$message);
	}
}
