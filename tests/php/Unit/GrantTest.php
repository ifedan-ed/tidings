<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\Grant;
use PHPUnit\Framework\TestCase;

class GrantTest extends TestCase {
	public function testFromTokenResponse(): void {
		$g = Grant::fromTokenResponse(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600], 1000);
		$this->assertSame('a', $g->accessToken);
		$this->assertSame('r', $g->refreshToken);
		$this->assertSame(4600, $g->expiresAt);
	}

	public function testRefreshResponseMayKeepTheOldRefreshToken(): void {
		$g = Grant::fromTokenResponse(['access_token' => 'a2', 'expires_in' => 60], 0, 'r1');
		$this->assertSame('r1', $g->refreshToken);
	}

	public function testRejectsIncompleteResponses(): void {
		$this->expectException(\UnexpectedValueException::class);
		Grant::fromTokenResponse(['refresh_token' => 'r', 'expires_in' => 60], 0);
	}

	public function testRoundTripsThroughStorageArray(): void {
		$g = new Grant('a', 'r', 99);
		$this->assertEquals($g, Grant::fromArray($g->toArray()));
		$this->assertNull(Grant::fromArray(null));
		$this->assertNull(Grant::fromArray(['a' => 'x']));
	}

	public function testExpiryMargin(): void {
		$g = new Grant('a', 'r', 1000);
		$this->assertTrue($g->expiresWithin(800, 300));
		$this->assertFalse($g->expiresWithin(600, 300));
	}
}
