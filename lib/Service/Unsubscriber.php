<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;

/**
 * RFC 8058 one-click unsubscribe: a POST of "List-Unsubscribe=One-Click"
 * to the https link in the message. Sent from Nextcloud because a browser
 * page cannot post a form to another site and read the answer. Nextcloud's
 * HTTP client refuses local and private addresses, so a mail cannot point
 * this at the internal network.
 */
class Unsubscriber {
	public function __construct(
		private UpstreamClient $http,
	) {
	}

	public function oneClick(string $url): void {
		$parts = parse_url($url);
		if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || strlen($url) > 4096) {
			throw new \InvalidArgumentException('Only https unsubscribe links can be used.');
		}
		$result = $this->http->request('The mailing list', 'POST', $url, [
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
			'body' => 'List-Unsubscribe=One-Click',
			'timeout' => 20,
			// A redirect would turn the POST into a GET elsewhere; the
			// answer itself counts.
			'allow_redirects' => false,
		]);
		if ($result['status'] >= 400) {
			throw new UpstreamException(sprintf('The mailing list answered HTTP %d.', $result['status']));
		}
	}
}
