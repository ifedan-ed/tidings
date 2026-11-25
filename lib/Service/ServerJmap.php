<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;

/**
 * JMAP calls made by Nextcloud itself for a user's account, for jobs that
 * run with no browser open (snooze, reminders, scheduled mail). Works for
 * OAuth accounts (stored refresh token) and password/token accounts alike.
 */
class ServerJmap {
	private const USING = ['urn:ietf:params:jmap:core', 'urn:ietf:params:jmap:mail', 'urn:ietf:params:jmap:submission'];

	public function __construct(
		private TokenProvider $tokens,
		private JmapSessionService $sessions,
		private UpstreamClient $http,
	) {
	}

	/**
	 * Run method calls; "#acc" anywhere as accountId is the mail account.
	 * Answers are keyed by call tag. A method error throws.
	 *
	 * @param list<array{0:string, 1:array<string,mixed>, 2:string}> $calls
	 * @return array<string, array<string,mixed>>
	 */
	public function request(string $userId, string $accountId, array $calls): array {
		$access = $this->tokens->access($userId, $accountId);
		$session = $this->sessions->get($userId, $access);
		$mailAccount = (string)($session['primaryAccounts']['urn:ietf:params:jmap:mail'] ?? '');
		if ($mailAccount === '' || !is_string($session['apiUrl'] ?? null)) {
			throw new UpstreamException('The mail server session has no mail account.');
		}
		foreach ($calls as &$call) {
			if (($call[1]['accountId'] ?? null) === '#acc') {
				$call[1]['accountId'] = $mailAccount;
			}
		}
		unset($call);
		$json = $this->http->json('The mail server', 'POST', (string)$session['apiUrl'], [
			'headers' => ['Authorization' => $access->authorization, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
			'body' => json_encode(['using' => self::USING, 'methodCalls' => $calls], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
			'timeout' => 60,
		]);
		$out = [];
		foreach ($json['methodResponses'] ?? [] as [$name, $args, $tag]) {
			if ($name === 'error') {
				throw new UpstreamException('The mail server refused ' . $tag . ': ' . ($args['description'] ?? $args['type'] ?? 'error'));
			}
			$out[$tag] = $args;
		}
		return $out;
	}
}
