<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

/**
 * Turns what a user typed when adding an account (a server address or an
 * email address) into a mail server base URL.
 *
 * - A URL or host name is used as given, over HTTPS.
 * - An email address is looked up the way RFC 8620 section 2.2 describes:
 *   the SRV record _jmap._tcp.<domain> names the server. Without one, the
 *   domain itself is tried. Nothing else is guessed.
 */
class ServerDiscovery {
	/** @var callable(string):array<int,array<string,mixed>> */
	private $srvLookup;

	/** @param null|callable(string):array<int,array<string,mixed>> $srvLookup DNS SRV lookup, swapped in tests */
	public function __construct(?callable $srvLookup = null) {
		$this->srvLookup = $srvLookup ?? static function (string $name): array {
			$records = @dns_get_record($name, DNS_SRV);
			return is_array($records) ? $records : [];
		};
	}

	/**
	 * @return array{server:string, loginHint:string} the base URL and, for an
	 *                                                 email address, the address to sign in as
	 */
	public function resolve(string $input): array {
		$input = trim($input);
		if ($input === '') {
			throw new \InvalidArgumentException('Enter an email address or a server address.');
		}
		if (preg_match('/^[^\s@\/]+@([A-Za-z0-9.-]+\.[A-Za-z]{2,})$/', $input, $m)) {
			return ['server' => $this->fromDomain(strtolower($m[1])), 'loginHint' => $input];
		}
		if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $input)) {
			$input = 'https://' . $input;
		}
		$parts = parse_url($input);
		if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
			throw new \InvalidArgumentException('Enter an https address.');
		}
		$path = rtrim($parts['path'] ?? '', '/');
		// People paste the session URL; the base is what is wanted.
		$path = preg_replace('#/\.well-known/jmap$#', '', $path) ?? $path;
		return ['server' => 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path, 'loginHint' => ''];
	}

	private function fromDomain(string $domain): string {
		$records = ($this->srvLookup)('_jmap._tcp.' . $domain);
		usort($records, static fn ($a, $b) => ((int)($a['pri'] ?? 0) <=> (int)($b['pri'] ?? 0)) ?: ((int)($b['weight'] ?? 0) <=> (int)($a['weight'] ?? 0)));
		foreach ($records as $record) {
			$target = rtrim((string)($record['target'] ?? ''), '.');
			if ($target === '') {
				continue;
			}
			$port = (int)($record['port'] ?? 443);
			return 'https://' . strtolower($target) . ($port !== 443 ? ':' . $port : '');
		}
		return 'https://' . $domain;
	}
}
