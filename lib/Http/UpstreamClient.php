<?php

declare(strict_types=1);

namespace OCA\Tidings\Http;

use OCA\Tidings\Exception\UpstreamException;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

/**
 * Thin JSON-over-HTTP helper shared by the mail server and indexer clients.
 *
 * It never throws Guzzle's exceptions at callers: every failure becomes an
 * UpstreamException whose message says which service failed and how, so a
 * controller can show it as is. The response body is decoded as JSON once.
 */
class UpstreamClient {
	private const TIMEOUT = 15;

	public function __construct(
		private IClientService $clientService,
	) {
	}

	/**
	 * @param array<string,mixed> $options IClient options; 'http_errors' is forced off
	 * @return array{status:int, json:array<string,mixed>|null, body:string}
	 */
	public function request(string $service, string $method, string $url, array $options = []): array {
		$options += ['timeout' => self::TIMEOUT];
		$options['http_errors'] = false;
		$client = $this->clientService->newClient();
		try {
			/** @var IResponse $response */
			$response = match ($method) {
				'GET' => $client->get($url, $options),
				'POST' => $client->post($url, $options),
				'PUT' => $client->put($url, $options),
				'DELETE' => $client->delete($url, $options),
				default => throw new \InvalidArgumentException('Unsupported method ' . $method),
			};
		} catch (\InvalidArgumentException $e) {
			throw $e;
		} catch (\Throwable $e) {
			// Connection refused, DNS failure, timeout: the service is down.
			throw new UpstreamException($service . ' is not reachable: ' . $e->getMessage(), 0, $e);
		}
		$body = (string)$response->getBody();
		$json = json_decode($body, true);
		return [
			'status' => $response->getStatusCode(),
			'json' => is_array($json) ? $json : null,
			'body' => $body,
		];
	}

	/**
	 * A request whose answer is passed on as it comes (proxied downloads):
	 * the body is a stream, never read into memory here.
	 *
	 * @param array<string,mixed> $options
	 */
	public function stream(string $service, string $method, string $url, array $options = []): IResponse {
		$options += ['timeout' => 300];
		$options['http_errors'] = false;
		$options['stream'] = true;
		$client = $this->clientService->newClient();
		try {
			return $method === 'POST' ? $client->post($url, $options) : $client->get($url, $options);
		} catch (\Throwable $e) {
			throw new UpstreamException($service . ' is not reachable: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * Like request(), but insists on a 2xx JSON answer.
	 *
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	public function json(string $service, string $method, string $url, array $options = []): array {
		$result = $this->request($service, $method, $url, $options);
		if ($result['status'] < 200 || $result['status'] >= 300) {
			$detail = $result['json']['error_description'] ?? $result['json']['error'] ?? $result['json']['detail'] ?? '';
			throw new UpstreamException(sprintf('%s answered HTTP %d%s', $service, $result['status'], is_string($detail) && $detail !== '' ? ': ' . $detail : ''));
		}
		if ($result['json'] === null) {
			throw new UpstreamException($service . ' did not answer with JSON.');
		}
		return $result['json'];
	}
}
