<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\Grant;
use OCA\Tidings\Service\OAuthService;
use OCA\Tidings\Service\StaticCredential;
use OCA\Tidings\Service\TokenProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\IMemcache;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TokenProviderTest extends TestCase {
	private AccountStore&MockObject $store;
	private OAuthService&MockObject $oauth;
	private IMemcache&MockObject $locks;
	private TokenProvider $provider;
	private Account $oauthAccount;

	protected function setUp(): void {
		$this->store = $this->createMock(AccountStore::class);
		$this->oauth = $this->createMock(OAuthService::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(10_000);
		$this->locks = $this->createMock(IMemcache::class);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createLocking')->willReturn($this->locks);
		$this->provider = new TokenProvider($this->store, $this->oauth, $time, $factory);
		$this->oauthAccount = new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, 'ann@example.com', 1);
	}

	public function testFreshTokenIsReturnedWithoutRefresh(): void {
		$this->store->method('get')->willReturn($this->oauthAccount);
		$this->store->method('grant')->willReturn(new Grant('a', 'r', 20_000));
		$this->oauth->expects($this->never())->method('refresh');
		$access = $this->provider->access('u', 'a1');
		$this->assertSame('a', $access->accessToken);
		$this->assertSame('Bearer a', $access->authorization);
	}

	public function testExpiringTokenIsRefreshedUnderAPerAccountLockAndStored(): void {
		$this->store->method('get')->willReturn($this->oauthAccount);
		$this->store->method('grant')->willReturn(new Grant('a', 'r', 10_100));
		$this->locks->expects($this->once())->method('add')->with('refresh:u:a1')->willReturn(true);
		$this->locks->expects($this->once())->method('remove')->with('refresh:u:a1');
		$this->oauth->expects($this->once())->method('refresh')->with('https://mail.example.com')->willReturn(new Grant('b', 'r2', 13_600));
		$this->store->expects($this->once())->method('putGrant')->with('u', 'a1', $this->callback(fn (Grant $g) => $g->accessToken === 'b'));
		$this->assertSame('b', $this->provider->access('u', 'a1')->accessToken);
	}

	public function testWaiterUsesTheTokenAnotherProcessRefreshed(): void {
		$this->store->method('get')->willReturn($this->oauthAccount);
		// First read: expiring. After waiting for the lock: someone renewed it.
		$this->store->method('grant')->willReturnOnConsecutiveCalls(new Grant('a', 'r', 10_100), new Grant('fresh', 'r2', 20_000));
		$this->locks->method('add')->willReturnOnConsecutiveCalls(false, true);
		$this->oauth->expects($this->never())->method('refresh');
		$this->assertSame('fresh', $this->provider->access('u', 'a1')->accessToken);
	}

	public function testRefusedRefreshDropsOnlyThatAccountsSecret(): void {
		$this->store->method('get')->willReturn($this->oauthAccount);
		$this->store->method('grant')->willReturn(new Grant('a', 'r', 10_100));
		$this->locks->method('add')->willReturn(true);
		$this->oauth->method('refresh')->willReturn(null);
		$this->store->expects($this->once())->method('dropSecret')->with('u', 'a1');
		$this->store->expects($this->never())->method('remove');
		$this->expectException(NotConnectedException::class);
		$this->provider->access('u', 'a1');
	}

	public function testUnknownAccountMeansNotConnected(): void {
		$this->store->method('get')->willReturn(null);
		$this->expectException(NotConnectedException::class);
		$this->provider->access('u', 'nope');
	}

	public function testPasswordAccountGivesABasicHeaderAndNoToken(): void {
		$this->store->method('get')->willReturn(new Account('p1', 'https://jmap.example.org', Account::AUTH_PASSWORD, 'bob', 1));
		$this->store->method('credential')->willReturn(new StaticCredential(Account::AUTH_PASSWORD, 'bob', 's3cret'));
		$access = $this->provider->access('u', 'p1');
		$this->assertSame('Basic ' . base64_encode('bob:s3cret'), $access->authorization);
		$this->assertNull($access->accessToken);
		$this->assertSame(10_000 + TokenProvider::STATIC_TTL, $access->expiresAt);
	}

	public function testTokenAccountGivesABearerHeader(): void {
		$this->store->method('get')->willReturn(new Account('t1', 'https://api.fastmail.com', Account::AUTH_TOKEN, 'bob@fm', 1));
		$this->store->method('credential')->willReturn(new StaticCredential(Account::AUTH_TOKEN, '', 'fmu1-xyz'));
		$this->assertSame('Bearer fmu1-xyz', $this->provider->access('u', 't1')->authorization);
	}
}
