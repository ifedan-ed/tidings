<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;
use OCP\Http\Client\IResponse;

/**
 * JMAP for password and token accounts, passed through Nextcloud.
 *
 * Such a secret must not reach the browser (a password there could be read
 * by any script on the page, and it does not expire), so the browser sends
 * its JMAP requests here and this class adds the Authorization header. The
 * cost is Nextcloud's start-up time on each request; OAuth accounts do not
 * pay it because their short-lived tokens can go to the browser.
 *
 * Requests only ever go to the URLs in the account's own JMAP session, so
 * the proxy cannot be pointed anywhere else.
 */
class JmapProxy {
	private const SERVICE = 'The mail server';
	/** JMAP request bodies are small; uploads go through upload(). */
	public const MAX_API_BODY = 10 * 1024 * 1024;

	public function __construct(
		private TokenProvider $tokens,
		private JmapSessionService $sessions,
		private UpstreamClient $http,
	) {
	}

	/**
	 * @return array{status:int, body:string}
	 */
	public function api(string $userId, string $accountId, string $body): array {
		if (strlen($body) > self::MAX_API_BODY) {
			throw new \InvalidArgumentException('The request is too large.');
		}
		[$access, $session] = $this->open($userId, $accountId);
		$result = $this->http->request(self::SERVICE, 'POST', (string)$session['apiUrl'], [
			'headers' => ['Authorization' => $access->authorization, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
			'body' => $body,
			'timeout' => 60,
		]);
		return ['status' => $result['status'], 'body' => $result['body']];
	}

	/**
	 * @param resource|string $content
	 * @return array{status:int, body:string}
	 */
	public function upload(string $userId, string $accountId, string $jmapAccount, $content, string $type): array {
		[$access, $session] = $this->open($userId, $accountId);
		$url = str_replace('{accountId}', rawurlencode($this->checkedAccount($session, $jmapAccount)), (string)($session['uploadUrl'] ?? ''));
		$result = $this->http->request(self::SERVICE, 'POST', $url, [
			'headers' => ['Authorization' => $access->authorization, 'Content-Type' => $type !== '' ? $type : 'application/octet-stream'],
			'body' => $content,
			'timeout' => 300,
		]);
		return ['status' => $result['status'], 'body' => $result['body']];
	}

	public function download(string $userId, string $accountId, string $jmapAccount, string $blobId, string $name, string $type): IResponse {
		[$access, $session] = $this->open($userId, $accountId);
		$url = strtr((string)($session['downloadUrl'] ?? ''), [
			'{accountId}' => rawurlencode($this->checkedAccount($session, $jmapAccount)),
			'{blobId}' => rawurlencode($blobId),
			'{name}' => rawurlencode($name !== '' ? $name : 'download'),
			'{type}' => rawurlencode($type !== '' ? $type : 'application/octet-stream'),
		]);
		return $this->http->stream(self::SERVICE, 'GET', $url, ['headers' => ['Authorization' => $access->authorization]]);
	}

	/** @return array{0:Access, 1:array<string,mixed>} */
	private function open(string $userId, string $accountId): array {
		$access = $this->tokens->access($userId, $accountId);
		if (!$access->account->isProxied()) {
			// OAuth accounts talk to their server directly; refusing here
			// keeps the proxy's reach as small as its purpose.
			throw new NotConnectedException('This account does not use the proxy.');
		}
		$session = $this->sessions->get($userId, $access);
		if (!is_string($session['apiUrl'] ?? null)) {
			throw new UpstreamException('The mail server session has no API URL.');
		}
		return [$access, $session];
	}

	/** @param array<string,mixed> $session */
	private function checkedAccount(array $session, string $jmapAccount): string {
		if ($jmapAccount === '' || !isset($session['accounts'][$jmapAccount])) {
			throw new \InvalidArgumentException('Unknown mail account.');
		}
		return $jmapAccount;
	}
}
