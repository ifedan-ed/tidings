<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Exception\NotConfiguredException;
use OCP\IAppConfig;

/**
 * The app's admin settings, each read from exactly one app-config key.
 *
 * There are no guessed defaults for the mail server or the indexer: when a
 * value is missing the caller gets NotConfiguredException and the UI says so,
 * instead of quietly talking to some assumed host.
 */
class AppSettings {
	public const KEY_JMAP_URL = 'jmap_url';
	public const KEY_INDEXER_URL = 'indexer_url';
	public const KEY_INDEXER_SECRET = 'indexer_secret';
	public const KEY_LINK_THRESHOLD_MB = 'link_threshold_mb';
	public const KEY_OAUTH_CLIENT_ID = 'oauth_client_id';

	/** Files larger than this go out as share links unless the admin changes it. */
	public const DEFAULT_LINK_THRESHOLD_MB = 10;

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * Base URL of the JMAP server, e.g. https://mail.example.com, without a
	 * trailing slash. The session lives at <base>/.well-known/jmap.
	 */
	public function getJmapUrl(): string {
		$url = $this->appConfig->getValueString(Application::APP_ID, self::KEY_JMAP_URL);
		if ($url === '') {
			throw new NotConfiguredException('The mail server URL is not set.');
		}
		return $url;
	}

	/**
	 * The OAuth client ID registered for this Nextcloud on the main mail
	 * server, for servers that only accept registered clients (inbuxa).
	 * Empty: the app identifies itself with its client ID metadata document
	 * (Stalwart).
	 */
	public function getOAuthClientId(): string {
		return trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_OAUTH_CLIENT_ID));
	}

	public function isConfigured(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_JMAP_URL) !== '';
	}

	/** Empty means search by meaning is not offered on this instance. */
	public function getIndexerUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_INDEXER_URL);
	}

	public function getIndexerSecret(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_INDEXER_SECRET, '', true);
	}

	public function isSemanticAvailable(): bool {
		return $this->getIndexerUrl() !== '' && $this->getIndexerSecret() !== '';
	}

	public function getLinkThresholdBytes(): int {
		$mb = $this->appConfig->getValueInt(Application::APP_ID, self::KEY_LINK_THRESHOLD_MB, self::DEFAULT_LINK_THRESHOLD_MB);
		return max(1, $mb) * 1024 * 1024;
	}

	public function getLinkThresholdMb(): int {
		return max(1, $this->appConfig->getValueInt(Application::APP_ID, self::KEY_LINK_THRESHOLD_MB, self::DEFAULT_LINK_THRESHOLD_MB));
	}

	/**
	 * Validate and store the admin form. URLs must be absolute http(s); the
	 * secret is stored as a sensitive, lazily loaded value so it is masked in
	 * `occ config:list` and not loaded on every request.
	 *
	 * @param array{jmapUrl?:string, oauthClientId?:string, indexerUrl?:string, indexerSecret?:string, linkThresholdMb?:int} $values
	 */
	public function save(array $values): void {
		if (array_key_exists('jmapUrl', $values)) {
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_JMAP_URL, self::normaliseUrl((string)$values['jmapUrl'], false));
		}
		if (array_key_exists('oauthClientId', $values)) {
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_OAUTH_CLIENT_ID, trim((string)$values['oauthClientId']));
		}
		if (array_key_exists('indexerUrl', $values)) {
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_INDEXER_URL, self::normaliseUrl((string)$values['indexerUrl'], true));
		}
		// An empty secret in the form means "keep the stored one": the form
		// never receives the secret back, so it cannot resend it.
		if (isset($values['indexerSecret']) && $values['indexerSecret'] !== '') {
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_INDEXER_SECRET, (string)$values['indexerSecret'], true, true);
		}
		if (array_key_exists('linkThresholdMb', $values)) {
			$mb = (int)$values['linkThresholdMb'];
			if ($mb < 1 || $mb > 10240) {
				throw new \InvalidArgumentException('The link size must be between 1 and 10240 MB.');
			}
			$this->appConfig->setValueInt(Application::APP_ID, self::KEY_LINK_THRESHOLD_MB, $mb);
		}
	}

	/**
	 * Trim, drop a trailing slash and insist on http(s). $allowEmpty lets the
	 * indexer URL be cleared to switch search by meaning off.
	 */
	public static function normaliseUrl(string $url, bool $allowEmpty): string {
		$url = rtrim(trim($url), '/');
		if ($url === '') {
			if ($allowEmpty) {
				return '';
			}
			throw new \InvalidArgumentException('A URL is required.');
		}
		$scheme = parse_url($url, PHP_URL_SCHEME);
		$host = parse_url($url, PHP_URL_HOST);
		if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
			throw new \InvalidArgumentException('Enter a full http(s) URL.');
		}
		return $url;
	}
}
