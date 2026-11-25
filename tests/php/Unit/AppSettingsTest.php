<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Exception\NotConfiguredException;
use OCA\Tidings\Service\AppSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AppSettingsTest extends TestCase {
	public static function urls(): array {
		return [
			'trailing slash' => ['https://mail.example.com/', 'https://mail.example.com'],
			'spaces' => ['  https://mail.example.com  ', 'https://mail.example.com'],
			'port and path' => ['http://indexer:8080/', 'http://indexer:8080'],
		];
	}

	#[DataProvider('urls')]
	public function testNormalisesUrls(string $in, string $out): void {
		$this->assertSame($out, AppSettings::normaliseUrl($in, false));
	}

	public function testRejectsNonHttpUrls(): void {
		$this->expectException(\InvalidArgumentException::class);
		AppSettings::normaliseUrl('ftp://mail.example.com', false);
	}

	public function testEmptyIsOnlyAllowedWhereOptional(): void {
		$this->assertSame('', AppSettings::normaliseUrl('', true));
		$this->expectException(\InvalidArgumentException::class);
		AppSettings::normaliseUrl('', false);
	}

	public function testMissingMailServerIsAnError(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('');
		$this->expectException(NotConfiguredException::class);
		(new AppSettings($config))->getJmapUrl();
	}

	public function testSecretIsStoredSensitiveAndBlankKeepsIt(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueString')
			->with('tidings', 'indexer_secret', 's3cret', true, true);
		$settings = new AppSettings($config);
		$settings->save(['indexerSecret' => 's3cret']);
		$settings->save(['indexerSecret' => '']);
	}

	public function testThresholdBounds(): void {
		$config = $this->createMock(IAppConfig::class);
		$this->expectException(\InvalidArgumentException::class);
		(new AppSettings($config))->save(['linkThresholdMb' => 0]);
	}

	public function testThresholdInBytes(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturn(25);
		$this->assertSame(25 * 1024 * 1024, (new AppSettings($config))->getLinkThresholdBytes());
	}

	public function testOAuthClientIdIsTrimmedAndOptional(): void {
		$stored = [];
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueString')->willReturnCallback(function ($app, $key, $value) use (&$stored) {
			$stored[$key] = $value;
			return true;
		});
		$config->method('getValueString')->willReturnCallback(function ($app, $key) use (&$stored) {
			return $stored[$key] ?? '';
		});
		$settings = new AppSettings($config);
		$this->assertSame('', $settings->getOAuthClientId());
		$settings->save(['oauthClientId' => '  tidings-cloud  ']);
		$this->assertSame('tidings-cloud', $settings->getOAuthClientId());
	}
}
