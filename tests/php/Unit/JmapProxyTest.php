<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Http\UpstreamClient;
use OCA\Tidings\Service\Access;
use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\JmapProxy;
use OCA\Tidings\Service\JmapSessionService;
use OCA\Tidings\Service\TokenProvider;
use OCP\ICacheFactory;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class JmapProxyTest extends TestCase {
	private array $session = [
		'apiUrl' => 'https://jmap.other.org/api/',
		'uploadUrl' => 'https://jmap.other.org/upload/{accountId}/',
		'downloadUrl' => 'https://jmap.other.org/download/{accountId}/{blobId}/{name}?type={type}',
		'eventSourceUrl' => 'https://jmap.other.org/events',
		'accounts' => ['u1' => ['name' => 'ann']],
		'primaryAccounts' => ['urn:ietf:params:jmap:mail' => 'u1'],
	];

	private function proxy(UpstreamClient $http, string $auth = Account::AUTH_PASSWORD): JmapProxy {
		$account = new Account('p1', 'https://jmap.other.org', $auth, 'ann', 1);
		$tokens = $this->createMock(TokenProvider::class);
		$tokens->method('access')->willReturn(new Access($account, 'Basic c2VjcmV0', 0, null));
		$sessions = $this->createMock(JmapSessionService::class);
		$sessions->method('get')->willReturn($this->session);
		return new JmapProxy($tokens, $sessions, $http);
	}

	public function testApiCallsGoToTheSessionsApiUrlWithTheSecret(): void {
		/** @var UpstreamClient&MockObject $http */
		$http = $this->createMock(UpstreamClient::class);
		$http->expects($this->once())->method('request')
			->with('The mail server', 'POST', 'https://jmap.other.org/api/', $this->callback(fn (array $o) => $o['headers']['Authorization'] === 'Basic c2VjcmV0' && $o['body'] === '{"x":1}'))
			->willReturn(['status' => 200, 'json' => [], 'body' => '{"methodResponses":[]}']);
		$this->assertSame(['status' => 200, 'body' => '{"methodResponses":[]}'], $this->proxy($http)->api('ann', 'p1', '{"x":1}'));
	}

	public function testUploadOnlyToAnAccountOfTheSession(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->expects($this->once())->method('request')->with('The mail server', 'POST', 'https://jmap.other.org/upload/u1/')
			->willReturn(['status' => 201, 'json' => [], 'body' => '{"blobId":"b"}']);
		$this->assertSame(201, $this->proxy($http)->upload('ann', 'p1', 'u1', 'data', 'text/plain')['status']);
		$this->expectException(\InvalidArgumentException::class);
		$this->proxy($http)->upload('ann', 'p1', 'someone-else', 'data', 'text/plain');
	}

	public function testDownloadFillsTheTemplate(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->expects($this->once())->method('stream')
			->with('The mail server', 'GET', 'https://jmap.other.org/download/u1/B%2F1/a%20b.pdf?type=application%2Fpdf');
		$this->proxy($http)->download('ann', 'p1', 'u1', 'B/1', 'a b.pdf', 'application/pdf');
	}

	public function testOAuthAccountsAreNotProxied(): void {
		$this->expectException(NotConnectedException::class);
		$this->proxy($this->createMock(UpstreamClient::class), Account::AUTH_OAUTH)->api('ann', 'p1', '{}');
	}

	public function testTheBrowserSessionOfAProxiedAccountPointsAtTheProxyAndHasNoPush(): void {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturnCallback(fn (string $route, array $p) => '/apps/tidings/' . $route . '/' . $p['accountId']);
		$service = new JmapSessionService($this->createMock(UpstreamClient::class), $this->createMock(AccountStore::class), $urls, $this->createMock(ICacheFactory::class));
		$proxied = $service->forBrowser(new Account('p1', 'https://jmap.other.org', Account::AUTH_PASSWORD, 'ann', 1), $this->session);
		$this->assertSame('/apps/tidings/tidings.proxy.api/p1', $proxied['apiUrl']);
		$this->assertStringContainsString('{blobId}', $proxied['downloadUrl']);
		$this->assertStringContainsString('jmapAccount={accountId}', $proxied['uploadUrl']);
		$this->assertSame('', $proxied['eventSourceUrl']);
		$this->assertStringNotContainsString('jmap.other.org', json_encode($proxied));
		$direct = $service->forBrowser(new Account('a1', 'https://jmap.other.org', Account::AUTH_OAUTH, 'ann', 1), $this->session);
		$this->assertSame($this->session, $direct);
	}
}
