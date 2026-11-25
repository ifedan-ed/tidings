<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\Grant;
use OCA\Tidings\Service\OAuthService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OAuthServiceTest extends TestCase {
	private const MAIN = 'https://mail.example.com';
	private const OTHER = 'https://jmap.other.org';

	private UpstreamClient&MockObject $http;
	private IAppConfig&MockObject $appConfig;
	/** @var array<string,array<string,mixed>> server metadata by sha1 of the server */
	private array $metadata;
	private OAuthService $oauth;
	private string $configuredClient = '';

	protected function setUp(): void {
		$settings = $this->createMock(AppSettings::class);
		$settings->method('isConfigured')->willReturn(true);
		$settings->method('getJmapUrl')->willReturn(self::MAIN);
		$settings->method('getOAuthClientId')->willReturnCallback(fn () => $this->configuredClient);
		$this->http = $this->createMock(UpstreamClient::class);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(fn (string $route) => match ($route) {
			'tidings.oauth.clientMetadata' => 'https://cloud.example.com/apps/tidings/oauth/client.json',
			'tidings.oauth.callback' => 'https://cloud.example.com/apps/tidings/oauth/callback',
		});
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example.com/');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$this->metadata = [
			sha1(self::MAIN) => [
				'issuer' => self::MAIN,
				'authorization_endpoint' => self::MAIN . '/login',
				'token_endpoint' => self::MAIN . '/auth/token',
				'revocation_endpoint' => self::MAIN . '/auth/revoke',
				'registration_endpoint' => self::MAIN . '/auth/register',
			],
			sha1(self::OTHER) => [
				'issuer' => 'https://auth.other.org',
				'authorization_endpoint' => 'https://auth.other.org/authorize',
				'token_endpoint' => 'https://auth.other.org/token',
				'registration_endpoint' => 'https://auth.other.org/register',
			],
		];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key) => $this->metadata[substr($key, 5)] ?? null);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->oauth = new OAuthService($settings, $this->http, $urls, $time, $this->appConfig, $factory);
	}

	public function testPkceChallengeMatchesRfc7636Example(): void {
		// RFC 7636 appendix B.
		$this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', OAuthService::challengeFor('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{64}$/', OAuthService::newVerifier());
	}

	public function testMainServerUsesTheMetadataDocumentAsClientId(): void {
		$url = $this->oauth->authorizationUrl(self::MAIN, 'st4te', 'verifier', 'ann@example.com', false);
		parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
		$this->assertStringStartsWith(self::MAIN . '/login?', $url);
		$this->assertSame('https://cloud.example.com/apps/tidings/oauth/client.json', $q['client_id']);
		$this->assertSame('https://cloud.example.com/apps/tidings/oauth/callback', $q['redirect_uri']);
		$this->assertSame('S256', $q['code_challenge_method']);
		$this->assertSame(OAuthService::challengeFor('verifier'), $q['code_challenge']);
		$this->assertSame('ann@example.com', $q['login_hint']);
		$this->assertStringContainsString('offline_access', $q['scope']);
		$this->assertArrayNotHasKey('prompt', $q);
	}

	public function testAddingAnotherMailboxAsksForTheSignInForm(): void {
		$url = $this->oauth->authorizationUrl(self::MAIN, 's', 'v', '', true);
		parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
		$this->assertSame('login', $q['prompt']);
		$this->assertArrayNotHasKey('login_hint', $q);
	}

	public function testOtherServerRegistersOnceAndReusesTheClientId(): void {
		// The main server's registered client does not cover another issuer.
		$this->configuredClient = 'tidings-cloud';
		$stored = [];
		$this->appConfig->method('getValueArray')->willReturnCallback(function () use (&$stored) {
			return $stored;
		});
		$this->appConfig->expects($this->once())->method('setValueArray')->willReturnCallback(function ($app, $key, array $value) use (&$stored) {
			$stored = $value;
			return true;
		});
		$this->http->expects($this->once())->method('json')
			->with('The mail server', 'POST', 'https://auth.other.org/register', $this->callback(fn (array $o) => $o['json']['token_endpoint_auth_method'] === 'none'
				&& $o['json']['redirect_uris'] === ['https://cloud.example.com/apps/tidings/oauth/callback']))
			->willReturn(['client_id' => 'dyn-123']);
		$this->assertSame('dyn-123', $this->oauth->clientIdFor(self::OTHER));
		$this->assertSame('dyn-123', $this->oauth->clientIdFor(self::OTHER));
		$this->assertSame(['https://auth.other.org' => 'dyn-123'], $stored);
	}

	public function testARegisteredClientIdIsUsedForTheMainServerAndItsOtherAddresses(): void {
		$this->configuredClient = 'tidings-cloud';
		$this->metadata[sha1('https://jmap.example.com')] = $this->metadata[sha1(self::MAIN)];
		$this->http->expects($this->never())->method('json');
		$this->assertSame('tidings-cloud', $this->oauth->clientIdFor(self::MAIN));
		$this->assertSame('tidings-cloud', $this->oauth->clientIdFor('https://jmap.example.com'));
		parse_str((string)parse_url($this->oauth->authorizationUrl(self::MAIN, 's', 'v', '', false), PHP_URL_QUERY), $q);
		$this->assertSame('tidings-cloud', $q['client_id']);
		$this->assertTrue($this->oauth->supportsOAuth('https://jmap.example.com'));
	}

	public function testServerThatAdvertisesMetadataDocumentsNeedsNoRegistration(): void {
		$this->metadata[sha1(self::OTHER)]['client_id_metadata_document_supported'] = true;
		$this->http->expects($this->never())->method('json');
		$this->assertSame('https://cloud.example.com/apps/tidings/oauth/client.json', $this->oauth->clientIdFor(self::OTHER));
	}

	public function testServerWithoutAnyAppOAuthIsReportedSo(): void {
		unset($this->metadata[sha1(self::OTHER)]['registration_endpoint']);
		$this->assertFalse($this->oauth->supportsOAuth(self::OTHER));
		$this->expectException(UpstreamException::class);
		$this->oauth->clientIdFor(self::OTHER);
	}

	public function testServerWithoutOAuthMetadataIsNotOffered(): void {
		$this->http->method('request')->willReturn(['status' => 404, 'json' => null, 'body' => '']);
		$this->assertFalse($this->oauth->supportsOAuth('https://nooauth.example.net'));
	}

	public function testClientMetadataListsOnlyTheCallback(): void {
		$meta = $this->oauth->clientMetadata('Cloud Mail');
		$this->assertSame(['https://cloud.example.com/apps/tidings/oauth/callback'], $meta['redirect_uris']);
		$this->assertSame('none', $meta['token_endpoint_auth_method']);
		$this->assertSame($meta['client_id'], $this->oauth->clientId());
	}

	public function testRefreshKeepsOldRefreshTokenWhenNoneReturned(): void {
		$this->http->method('request')->willReturn(['status' => 200, 'json' => ['access_token' => 'new', 'expires_in' => 3600], 'body' => '']);
		$g = $this->oauth->refresh(self::MAIN, new Grant('old', 'r1', 0));
		$this->assertNotNull($g);
		$this->assertSame('new', $g->accessToken);
		$this->assertSame('r1', $g->refreshToken);
		$this->assertSame(4600, $g->expiresAt);
	}

	public function testRefusedRefreshMeansSignInAgain(): void {
		$this->http->method('request')->willReturn(['status' => 400, 'json' => ['error' => 'invalid_grant'], 'body' => '']);
		$this->assertNull($this->oauth->refresh(self::MAIN, new Grant('old', 'r1', 0)));
	}

	public function testServerFailureIsNotMistakenForRevocation(): void {
		$this->http->method('request')->willReturn(['status' => 503, 'json' => null, 'body' => '']);
		$this->expectException(UpstreamException::class);
		$this->oauth->refresh(self::MAIN, new Grant('old', 'r1', 0));
	}
}
