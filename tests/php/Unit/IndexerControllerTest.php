<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Controller\IndexerController;
use OCA\Tidings\Service\Access;
use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\SemanticPreferences;
use OCA\Tidings\Service\TokenProvider;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class IndexerControllerTest extends TestCase {
	private function controller(string $header, bool $enabled = true): IndexerController {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('Authorization')->willReturn($header);
		$settings = $this->createMock(AppSettings::class);
		$settings->method('getIndexerSecret')->willReturn('correct-secret');
		$prefs = $this->createMock(SemanticPreferences::class);
		$prefs->method('indexedMailboxes')->willReturn([['user' => 'ann', 'account' => 'a1'], ['user' => 'ann', 'account' => 'a2']]);
		$prefs->method('isEnabled')->willReturn($enabled);
		$tokens = $this->createMock(TokenProvider::class);
		$tokens->method('access')->willReturnCallback(fn (string $user, string $account) => new Access(
			new Account($account, 'https://mail.example.com', Account::AUTH_OAUTH, 'ann@example.com', 0), 'Bearer tok-' . $account, 123, 'tok-' . $account));
		return new IndexerController($request, $settings, $prefs, $tokens, $this->createMock(LoggerInterface::class));
	}

	public function testWrongSecretIsRefusedAndThrottled(): void {
		$response = $this->controller('Bearer wrong')->mailboxes();
		$this->assertSame(401, $response->getStatus());
		$this->assertTrue($response->isThrottled());
	}

	public function testMissingHeaderIsRefused(): void {
		$this->assertSame(401, $this->controller('')->token('ann', 'a1')->getStatus());
	}

	public function testListsEveryAccountOfEveryIndexedUser(): void {
		$this->assertSame(['mailboxes' => [['user' => 'ann', 'account' => 'a1'], ['user' => 'ann', 'account' => 'a2']]], $this->controller('Bearer correct-secret')->mailboxes()->getData());
	}

	public function testAccessOnlyForUsersWhoSwitchedIndexingOn(): void {
		$this->assertSame(403, $this->controller('Bearer correct-secret', false)->token('bob', 'a1')->getStatus());
		$data = $this->controller('Bearer correct-secret')->token('ann', 'a2')->getData();
		$this->assertSame('Bearer tok-a2', $data['authorization']);
		$this->assertSame('https://mail.example.com/.well-known/jmap', $data['sessionUrl']);
		$this->assertArrayNotHasKey('refreshToken', $data);
	}
}
