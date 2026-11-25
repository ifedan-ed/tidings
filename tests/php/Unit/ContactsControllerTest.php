<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Controller\ContactsController;
use OCA\Tidings\Service\ContactsService;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ContactsControllerTest extends TestCase {
	public function testEveryDetailReachesTheService(): void {
		$service = $this->createMock(ContactsService::class);
		$service->expects($this->once())->method('upsert')
			->with('Lars', 'lars@contoso.example', ['phone' => '+49 1', 'org' => 'Contoso', 'title' => 'Head', 'address' => 'Street 1', 'url' => 'contoso.example'])
			->willReturn(['result' => 'created', 'name' => 'Lars', 'email' => 'lars@contoso.example']);
		$controller = new ContactsController($this->createMock(IRequest::class), $service, $this->createMock(LoggerInterface::class));
		$this->assertSame(200, $controller->upsert('Lars', 'lars@contoso.example', '+49 1', 'Contoso', 'Head', 'Street 1', 'contoso.example')->getStatus());
	}
}
