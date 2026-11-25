<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\Grant;
use OCA\Tidings\Service\StaticCredential;
use OCP\IConfig;
use OCP\Security\ICredentialsManager;
use PHPUnit\Framework\TestCase;

/**
 * The store against in-memory fakes of the preferences and the credentials
 * store, so what is written where can be checked exactly.
 */
class AccountStoreTest extends TestCase {
	/** @var array<string,string> user preferences by "user/key" */
	private array $prefs = [];
	/** @var array<string,mixed> credentials by "user/identifier" */
	private array $secrets = [];
	private AccountStore $store;

	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($u, $app, $key, $default = '') => $this->prefs["$u/$key"] ?? $default);
		$config->method('setUserValue')->willReturnCallback(function ($u, $app, $key, $value) {
			$this->prefs["$u/$key"] = $value;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($u, $app, $key) {
			unset($this->prefs["$u/$key"]);
		});
		$credentials = $this->createMock(ICredentialsManager::class);
		$credentials->method('retrieve')->willReturnCallback(fn ($u, $id) => $this->secrets["$u/$id"] ?? null);
		$credentials->method('store')->willReturnCallback(function ($u, $id, $value) {
			$this->secrets["$u/$id"] = $value;
		});
		$credentials->method('delete')->willReturnCallback(function ($u, $id) {
			$had = isset($this->secrets["$u/$id"]);
			unset($this->secrets["$u/$id"]);
			return $had ? 1 : 0;
		});
		$settings = $this->createMock(AppSettings::class);
		$settings->method('isConfigured')->willReturn(true);
		$settings->method('getJmapUrl')->willReturn('https://mail.example.com');
		$this->store = new AccountStore($config, $credentials, $settings);
	}

	public function testAccountsKeepTheirOrderAndSecretsStayOutOfPreferences(): void {
		$a = new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, 'ann@example.com', 1);
		$b = new Account('b2', 'https://jmap.other.org', Account::AUTH_PASSWORD, 'ann', 2);
		$this->store->save('ann', $a);
		$this->store->save('ann', $b);
		$this->store->putGrant('ann', 'a1', new Grant('acc', 'ref', 99));
		$this->store->putCredential('ann', 'b2', new StaticCredential(Account::AUTH_PASSWORD, 'ann', 'hunter2'));

		$this->assertSame(['a1', 'b2'], array_map(fn (Account $x) => $x->id, $this->store->list('ann')));
		$this->assertStringNotContainsString('hunter2', $this->prefs['ann/accounts']);
		$this->assertStringNotContainsString('ref', $this->prefs['ann/accounts']);
		$this->assertSame('ref', $this->store->grant('ann', 'a1')?->refreshToken);
		$this->assertSame('hunter2', $this->store->credential('ann', 'b2')?->secret);
		$this->assertNull($this->store->credential('ann', 'a1'), 'a grant is not a password');
	}

	public function testUsersAreKeptApart(): void {
		$this->store->save('ann', new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, 'ann@example.com', 1));
		$this->store->putGrant('ann', 'a1', new Grant('acc', 'ref', 99));
		$this->assertSame([], $this->store->list('bob'));
		$this->assertNull($this->store->grant('bob', 'a1'));
	}

	public function testSaveReplacesInPlaceAndFindMatchesServerAndUsername(): void {
		$this->store->save('ann', new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, '', 1));
		$this->store->save('ann', new Account('b2', 'https://mail.example.com', Account::AUTH_OAUTH, 'bob@example.com', 2));
		$this->store->save('ann', new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, 'Ann@Example.com', 1));
		$this->assertSame(['a1', 'b2'], array_map(fn (Account $x) => $x->id, $this->store->list('ann')));
		$this->assertSame('a1', $this->store->find('ann', 'https://mail.example.com', 'ann@example.com')?->id);
		$this->assertNull($this->store->find('ann', 'https://other.example.com', 'ann@example.com'));
	}

	public function testRemoveDeletesTheSecretToo(): void {
		$this->store->save('ann', new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, 'ann@example.com', 1));
		$this->store->putGrant('ann', 'a1', new Grant('acc', 'ref', 99));
		$this->store->remove('ann', 'a1');
		$this->assertSame([], $this->store->list('ann'));
		$this->assertSame([], $this->secrets);
		$this->assertArrayNotHasKey('ann/accounts', $this->prefs);
	}

	public function testTheFirstVersionsSingleGrantBecomesAnAccountOnTheMainServer(): void {
		$this->secrets['ann/tidings::grant'] = (new Grant('acc', 'ref', 99))->toArray();
		$list = $this->store->list('ann');
		$this->assertCount(1, $list);
		$this->assertSame('https://mail.example.com', $list[0]->server);
		$this->assertSame(Account::AUTH_OAUTH, $list[0]->auth);
		$this->assertSame('ref', $this->store->grant('ann', $list[0]->id)?->refreshToken);
		$this->assertArrayNotHasKey('ann/tidings::grant', $this->secrets);
		// Read again: the same account, not a second migration.
		$this->assertSame($list[0]->id, $this->store->list('ann')[0]->id);
	}

	public function testHasSecretFollowsTheSignInKind(): void {
		$oauth = new Account('a1', 'https://mail.example.com', Account::AUTH_OAUTH, 'x', 1);
		$pass = new Account('b2', 'https://jmap.other.org', Account::AUTH_PASSWORD, 'y', 1);
		$this->assertFalse($this->store->hasSecret('ann', $oauth));
		$this->store->putGrant('ann', 'a1', new Grant('acc', 'ref', 99));
		$this->store->putGrant('ann', 'b2', new Grant('acc', 'ref', 99));
		$this->assertTrue($this->store->hasSecret('ann', $oauth));
		$this->assertFalse($this->store->hasSecret('ann', $pass), 'a password account needs a password, not a grant');
	}

	public function testStaticCredentialHidesItsSecretFromDumps(): void {
		$c = new StaticCredential(Account::AUTH_PASSWORD, 'ann', 'hunter2');
		$this->assertStringNotContainsString('hunter2', print_r($c, true));
	}
}
