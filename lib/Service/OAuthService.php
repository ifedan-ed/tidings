<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IURLGenerator;

/**
 * OAuth 2.0 authorisation-code flow with PKCE against any mail server that
 * offers it (RFC 8414 metadata at <server>/.well-known/oauth-authorization-server).
 *
 * Why OAuth rather than storing mail passwords: Nextcloud never sees the
 * password, the mail server can revoke the grant on its own, and the browser
 * only holds access tokens that expire within the hour.
 *
 * How this app identifies itself to a server is decided per server from its
 * metadata and the admin settings, never by trial and error:
 * - A registered client ID: when the admin set one (oauth_client_id), it is
 *   used for the main mail server, and for any address of the same
 *   authorisation server (same issuer). For servers that only accept
 *   clients registered by their admin, such as inbuxa.
 * - Client ID metadata document: the client_id is the public URL of
 *   /oauth/client.json on this Nextcloud; the server fetches it to learn the
 *   client's name and redirect URI. Used for the admin's main mail server
 *   (Stalwart supports it) and for any server whose metadata says
 *   client_id_metadata_document_supported.
 * - Dynamic client registration (RFC 7591): for other servers that publish
 *   a registration_endpoint. The app registers once per authorisation
 *   server and keeps the client_id in app config.
 * - Neither: the server offers no OAuth for apps, and the user signs in with
 *   a password or token instead (see AccountsController).
 */
class OAuthService {
	public const SCOPE = 'urn:ietf:params:oauth:scope:mail offline_access';
	private const SERVICE = 'The mail server';
	private const REGISTERED_KEY = 'oauth_clients';

	private ICache $cache;

	public function __construct(
		private AppSettings $settings,
		private UpstreamClient $http,
		private IURLGenerator $urls,
		private ITimeFactory $time,
		private IAppConfig $appConfig,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('tidings-oauth');
	}

	/** The client ID metadata document URL (and so the client_id itself). */
	public function clientId(): string {
		return $this->urls->linkToRouteAbsolute('tidings.oauth.clientMetadata');
	}

	public function redirectUri(): string {
		return $this->urls->linkToRouteAbsolute('tidings.oauth.callback');
	}

	/**
	 * The client ID metadata document served at clientId().
	 *
	 * @return array<string,mixed>
	 */
	public function clientMetadata(string $instanceName): array {
		return [
			'client_id' => $this->clientId(),
			'client_name' => $instanceName,
			'client_uri' => $this->urls->getAbsoluteURL('/'),
			'logo_uri' => $this->urls->getAbsoluteURL($this->urls->imagePath('tidings', 'app-dark.svg')),
			'redirect_uris' => [$this->redirectUri()],
			'grant_types' => ['authorization_code', 'refresh_token'],
			'response_types' => ['code'],
			'token_endpoint_auth_method' => 'none',
			'scope' => self::SCOPE,
		];
	}

	/**
	 * The server's OAuth metadata (RFC 8414), cached for an hour because it
	 * is needed on every token refresh.
	 *
	 * @return array{authorization_endpoint:string, token_endpoint:string, revocation_endpoint?:string, registration_endpoint?:string}
	 */
	public function serverMetadata(string $server): array {
		$cacheKey = 'meta:' . sha1($server);
		$cached = $this->cache->get($cacheKey);
		if (is_array($cached)) {
			return $cached;
		}
		$result = $this->http->request(self::SERVICE, 'GET', $server . '/.well-known/oauth-authorization-server', ['timeout' => 10]);
		$meta = $result['json'];
		if ($result['status'] !== 200 || $meta === null) {
			throw new UpstreamException('This mail server does not offer OAuth sign-in.');
		}
		foreach (['authorization_endpoint', 'token_endpoint'] as $required) {
			if (!isset($meta[$required]) || !is_string($meta[$required])) {
				throw new UpstreamException('This mail server does not offer OAuth sign-in (' . $required . ' is missing).');
			}
		}
		$this->cache->set($cacheKey, $meta, 3600);
		return $meta;
	}

	/** Whether an OAuth sign-in can be offered for $server. */
	public function supportsOAuth(string $server): bool {
		try {
			$meta = $this->serverMetadata($server);
		} catch (UpstreamException) {
			return false;
		}
		return $this->usesConfiguredClient($server, $meta) || $this->usesMetadataDocument($server, $meta) || is_string($meta['registration_endpoint'] ?? null);
	}

	/**
	 * The client_id to use with $server. Registers this app first when the
	 * server works with dynamic registration and none is stored yet.
	 */
	public function clientIdFor(string $server): string {
		$meta = $this->serverMetadata($server);
		if ($this->usesConfiguredClient($server, $meta)) {
			return $this->settings->getOAuthClientId();
		}
		if ($this->usesMetadataDocument($server, $meta)) {
			return $this->clientId();
		}
		$endpoint = $meta['registration_endpoint'] ?? null;
		if (!is_string($endpoint)) {
			throw new UpstreamException('This mail server does not let apps sign in with OAuth. Use a password or an app token.');
		}
		$registered = $this->registeredClients();
		$key = self::registrationKey($server, $meta);
		if (isset($registered[$key])) {
			return $registered[$key];
		}
		$response = $this->http->json(self::SERVICE, 'POST', $endpoint, [
			'json' => [
				'client_name' => 'Nextcloud Mail (' . (parse_url($this->urls->getAbsoluteURL('/'), PHP_URL_HOST) ?: 'Nextcloud') . ')',
				'client_uri' => $this->urls->getAbsoluteURL('/'),
				'redirect_uris' => [$this->redirectUri()],
				'grant_types' => ['authorization_code', 'refresh_token'],
				'response_types' => ['code'],
				'token_endpoint_auth_method' => 'none',
				'scope' => self::SCOPE,
			],
			'headers' => ['Accept' => 'application/json'],
		]);
		$clientId = $response['client_id'] ?? null;
		if (!is_string($clientId) || $clientId === '') {
			throw new UpstreamException('The mail server did not register this app (no client_id).');
		}
		$registered[$key] = $clientId;
		$this->appConfig->setValueArray(Application::APP_ID, self::REGISTERED_KEY, $registered, true);
		return $clientId;
	}

	/** A PKCE verifier: 64 random characters from the unreserved set. */
	public static function newVerifier(): string {
		return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
	}

	public static function challengeFor(string $verifier): string {
		return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
	}

	/**
	 * Where to send the browser to sign in. $freshLogin asks the server for
	 * its sign-in form even when the browser already has a session there,
	 * so a second mailbox on the same server can be added.
	 */
	public function authorizationUrl(string $server, string $state, string $verifier, string $loginHint, bool $freshLogin): string {
		$query = [
			'response_type' => 'code',
			'client_id' => $this->clientIdFor($server),
			'redirect_uri' => $this->redirectUri(),
			'scope' => self::SCOPE,
			'state' => $state,
			'code_challenge' => self::challengeFor($verifier),
			'code_challenge_method' => 'S256',
		];
		if ($loginHint !== '') {
			$query['login_hint'] = $loginHint;
		}
		if ($freshLogin) {
			$query['prompt'] = 'login';
		}
		$endpoint = $this->serverMetadata($server)['authorization_endpoint'];
		return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
	}

	public function exchangeCode(string $server, string $code, string $verifier): Grant {
		$response = $this->http->json(self::SERVICE, 'POST', $this->serverMetadata($server)['token_endpoint'], [
			'form_params' => [
				'grant_type' => 'authorization_code',
				'code' => $code,
				'redirect_uri' => $this->redirectUri(),
				'client_id' => $this->clientIdFor($server),
				'code_verifier' => $verifier,
			],
			'headers' => ['Accept' => 'application/json'],
		]);
		return Grant::fromTokenResponse($response, $this->time->getTime());
	}

	/**
	 * Renew the access token. Returns null when the server rejects the refresh
	 * token (expired or revoked): the user has to sign in again.
	 */
	public function refresh(string $server, Grant $grant): ?Grant {
		$result = $this->http->request(self::SERVICE, 'POST', $this->serverMetadata($server)['token_endpoint'], [
			'form_params' => [
				'grant_type' => 'refresh_token',
				'refresh_token' => $grant->refreshToken,
				'client_id' => $this->clientIdFor($server),
			],
			'headers' => ['Accept' => 'application/json'],
		]);
		if ($result['status'] === 400 || $result['status'] === 401) {
			$error = $result['json']['error'] ?? '';
			if (in_array($error, ['invalid_grant', 'invalid_client', 'unauthorized_client'], true) || $result['status'] === 401) {
				return null;
			}
		}
		if ($result['status'] !== 200 || $result['json'] === null) {
			throw new UpstreamException(sprintf('The mail server could not renew the sign-in (HTTP %d).', $result['status']));
		}
		return Grant::fromTokenResponse($result['json'], $this->time->getTime(), $grant->refreshToken);
	}

	/** Best-effort revocation when an account is removed; a failure is not fatal. */
	public function revoke(string $server, Grant $grant): void {
		try {
			$endpoint = $this->serverMetadata($server)['revocation_endpoint'] ?? null;
			if (!is_string($endpoint)) {
				return;
			}
			$this->http->request(self::SERVICE, 'POST', $endpoint, [
				'form_params' => [
					'token' => $grant->refreshToken,
					'token_type_hint' => 'refresh_token',
					'client_id' => $this->clientIdFor($server),
				],
			]);
		} catch (UpstreamException) {
			// The local grant is deleted either way; an unreachable server
			// will expire the refresh token by itself.
		}
	}

	/**
	 * The admin's registered client ID applies to the main server and to any
	 * other address of the same authorisation server.
	 *
	 * @param array<string,mixed> $meta
	 */
	private function usesConfiguredClient(string $server, array $meta): bool {
		if ($this->settings->getOAuthClientId() === '' || !$this->settings->isConfigured()) {
			return false;
		}
		$main = $this->settings->getJmapUrl();
		if ($server === $main) {
			return true;
		}
		$issuer = $meta['issuer'] ?? null;
		if (!is_string($issuer) || $issuer === '') {
			return false;
		}
		try {
			return ($this->serverMetadata($main)['issuer'] ?? null) === $issuer;
		} catch (UpstreamException) {
			return false;
		}
	}

	/** @param array<string,mixed> $meta */
	private function usesMetadataDocument(string $server, array $meta): bool {
		if ($this->settings->isConfigured() && $server === $this->settings->getJmapUrl()) {
			return true;
		}
		return ($meta['client_id_metadata_document_supported'] ?? false) === true;
	}

	/**
	 * The issuer identifies the authorisation server, so two URLs of one
	 * server share one registration.
	 *
	 * @param array<string,mixed> $meta
	 */
	public static function registrationKey(string $server, array $meta): string {
		$issuer = $meta['issuer'] ?? null;
		return is_string($issuer) && $issuer !== '' ? $issuer : $server;
	}

	/** @return array<string,string> */
	private function registeredClients(): array {
		$stored = $this->appConfig->getValueArray(Application::APP_ID, self::REGISTERED_KEY, [], true);
		return array_filter($stored, static fn ($v, $k) => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH);
	}
}
