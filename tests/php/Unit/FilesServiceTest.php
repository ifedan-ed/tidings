<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\FilesService;
use PHPUnit\Framework\TestCase;

class FilesServiceTest extends TestCase {
	public function testCleanNameKeepsOneSafeSegment(): void {
		$this->assertSame('_etc_passwd', FilesService::cleanName('/etc/passwd'));
		$this->assertSame('hidden', FilesService::cleanName('..hidden'));
		$this->assertSame('a_b.txt', FilesService::cleanName('a\\b.txt'));
		$this->assertSame('attachment', FilesService::cleanName('   '));
		$this->assertSame(200, mb_strlen(FilesService::cleanName(str_repeat('é', 300))));
	}
}
