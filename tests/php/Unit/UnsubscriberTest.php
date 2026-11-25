<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Http\UpstreamClient;
use OCA\Tidings\Service\Unsubscriber;
use PHPUnit\Framework\TestCase;

class UnsubscriberTest extends TestCase {
	public function testPostsTheOneClickBodyWithoutFollowingRedirects(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->expects($this->once())->method('request')
			->with('The mailing list', 'POST', 'https://list.example/u/abc', $this->callback(fn (array $o) => $o['body'] === 'List-Unsubscribe=One-Click'
				&& $o['headers']['Content-Type'] === 'application/x-www-form-urlencoded' && $o['allow_redirects'] === false))
			->willReturn(['status' => 202, 'json' => null, 'body' => '']);
		(new Unsubscriber($http))->oneClick('https://list.example/u/abc');
	}

	public function testOnlyHttpsLinks(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->expects($this->never())->method('request');
		foreach (['http://list.example/u', 'file:///etc/passwd', 'https://', 'mailto:x@y'] as $bad) {
			try {
				(new Unsubscriber($http))->oneClick($bad);
				$this->fail($bad);
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAnErrorAnswerIsReported(): void {
		$http = $this->createMock(UpstreamClient::class);
		$http->method('request')->willReturn(['status' => 404, 'json' => null, 'body' => '']);
		$this->expectException(UpstreamException::class);
		(new Unsubscriber($http))->oneClick('https://list.example/gone');
	}
}
