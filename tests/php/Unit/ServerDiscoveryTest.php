<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\ServerDiscovery;
use PHPUnit\Framework\TestCase;

class ServerDiscoveryTest extends TestCase {
	public function testHostAndUrlBecomeAnHttpsBase(): void {
		$d = new ServerDiscovery(fn () => []);
		$this->assertSame('https://jmap.example.org', $d->resolve('jmap.example.org')['server']);
		$this->assertSame('https://jmap.example.org', $d->resolve('https://JMAP.example.org/')['server']);
		$this->assertSame('https://jmap.example.org:8443/mail', $d->resolve('https://jmap.example.org:8443/mail/.well-known/jmap')['server']);
	}

	public function testPlainHttpIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		(new ServerDiscovery(fn () => []))->resolve('http://jmap.example.org');
	}

	public function testEmailUsesTheJmapSrvRecord(): void {
		$asked = '';
		$d = new ServerDiscovery(function (string $name) use (&$asked) {
			$asked = $name;
			return [
				['pri' => 20, 'weight' => 0, 'port' => 443, 'target' => 'backup.example.org'],
				['pri' => 10, 'weight' => 0, 'port' => 8443, 'target' => 'api.example.org.'],
			];
		});
		$r = $d->resolve('ann@Example.org');
		$this->assertSame('_jmap._tcp.example.org', $asked);
		$this->assertSame('https://api.example.org:8443', $r['server']);
		$this->assertSame('ann@Example.org', $r['loginHint']);
	}

	public function testEmailWithoutSrvUsesTheDomain(): void {
		$this->assertSame('https://example.org', (new ServerDiscovery(fn () => []))->resolve('ann@example.org')['server']);
	}

	public function testEmptyInputIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		(new ServerDiscovery(fn () => []))->resolve('  ');
	}
}
