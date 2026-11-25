<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;
use OCA\Tidings\Service\FirstScreenService;
use OCA\Tidings\Service\Access;
use OCA\Tidings\Service\Account;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FirstScreenServiceTest extends TestCase {
	private array $session = ['apiUrl' => 'https://mail/jmap/', 'primaryAccounts' => ['urn:ietf:params:jmap:mail' => 'A']];

	private function access(): Access {
		return new Access(new Account('a1', 'https://mail', Account::AUTH_OAUTH, 'ann@mail', 0), 'Bearer tok', 0, 'tok');
	}

	public function testLoadsMailboxesThenTheInboxQuery(): void {
		$http = $this->createMock(UpstreamClient::class);
		$sent = [];
		$http->method('json')->willReturnCallback(function (string $service, string $method, string $url, array $options) use (&$sent) {
			$sent[] = $options['json']['methodCalls'];
			$this->assertSame('Bearer tok', $options['headers']['Authorization']);
			return count($sent) === 1
				? ['methodResponses' => [['Mailbox/get', ['list' => [['id' => 'x', 'role' => null], ['id' => 'in', 'role' => 'inbox']]], 'm']]]
				: ['methodResponses' => [
					['Email/query', ['ids' => ['e1'], 'total' => 1], 'q'],
					['Email/get', ['list' => [['id' => 'e1', 'threadId' => 't1']]], 't0'],
					['Thread/get', ['list' => [['id' => 't1', 'emailIds' => ['e1']]]], 't'],
					['Email/get', ['list' => [['id' => 'e1']], 'state' => 's1'], 'e'],
				]];
		});
		$result = (new FirstScreenService($http, $this->createMock(LoggerInterface::class)))->load($this->access(), $this->session);
		$this->assertSame('in', $result['inboxId']);
		$this->assertSame(['e1'], $result['q']['ids']);
		$this->assertSame('s1', $result['e']['state']);
		$this->assertSame(['inMailbox' => 'in'], $sent[1][0][1]['filter']);
	}

	public function testAnyFailureMeansNoPreload(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->method('json')->willThrowException(new UpstreamException('down'));
		$this->assertNull((new FirstScreenService($http, $this->createMock(LoggerInterface::class)))->load($this->access(), $this->session));
	}

	public function testMethodErrorMeansNoPreload(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->method('json')->willReturn(['methodResponses' => [['error', ['type' => 'forbidden'], 'm']]]);
		$this->assertNull((new FirstScreenService($http, $this->createMock(LoggerInterface::class)))->load($this->access(), $this->session));
	}
}
