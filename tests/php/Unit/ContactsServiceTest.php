<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\ContactsService;
use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\IAddressBook;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ContactsServiceTest extends TestCase {
	private IManager&MockObject $manager;
	private ContactsService $service;

	protected function setUp(): void {
		$this->manager = $this->createMock(IManager::class);
		$this->manager->method('isEnabled')->willReturn(true);
		$this->service = new ContactsService($this->manager);
	}

	public function testSearchFlattensRanksAndSkipsSystemBook(): void {
		$this->manager->method('search')->willReturn([
			['FN' => 'Joanna Lee', 'EMAIL' => ['jo@x.org']],
			['FN' => 'Ann Smith', 'EMAIL' => [['type' => 'HOME', 'value' => 'ann@x.org'], ['type' => 'WORK', 'value' => 'ann@work.org']]],
			['FN' => 'Colleague', 'EMAIL' => ['col@x.org'], 'isLocalSystemBook' => true],
			['FN' => 'No mail'],
			['FN' => 'Dup', 'EMAIL' => ['ANN@x.org']],
		]);
		$result = $this->service->search('ann');
		$this->assertSame([
			// Same rank and name: the contact's own order is kept.
			['name' => 'Ann Smith', 'email' => 'ann@x.org'],
			['name' => 'Ann Smith', 'email' => 'ann@work.org'],
			['name' => 'Joanna Lee', 'email' => 'jo@x.org'],
		], $result);
	}

	public function testEmptyTermSearchesNothing(): void {
		$this->manager->expects($this->never())->method('search');
		$this->assertSame([], $this->service->search('  '));
	}

	public function testLookupMarksKnownAddresses(): void {
		$this->manager->method('search')->willReturnCallback(fn (string $term) => $term === 'ann@x.org'
			? [['FN' => 'Ann', 'EMAIL' => ['Ann@X.org']]]
			: []);
		$this->assertSame(['ann@x.org' => true, 'bob@x.org' => false], $this->service->lookup(['Ann@x.org', 'bob@x.org', 'ann@x.org']));
	}

	public function testCreateUsesTheOwnDefaultBook(): void {
		$shared = $this->book('shared', true, false, Constants::PERMISSION_ALL);
		$system = $this->book('system', false, true, Constants::PERMISSION_READ);
		$other = $this->book('family', false, false, Constants::PERMISSION_ALL);
		$default = $this->book('contacts', false, false, Constants::PERMISSION_ALL);
		$this->manager->method('getUserAddressBooks')->willReturn([$shared, $system, $other, $default]);
		$this->manager->expects($this->once())->method('createOrUpdate')
			->with(['FN' => 'Kemi', 'EMAIL' => [['type' => 'HOME', 'value' => 'kemi@x.org']]], 'key-contacts');
		$this->service->create('Kemi', 'kemi@x.org');
	}

	public function testCreateNeedsAValidAddress(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->create('X', 'not-an-address');
	}

	public function testUpsertCreatesACardWithTheSignatureDetails(): void {
		$default = $this->book('contacts', false, false, Constants::PERMISSION_ALL);
		$default->method('search')->willReturn([]);
		$this->manager->method('getUserAddressBooks')->willReturn([$default]);
		$this->manager->expects($this->once())->method('createOrUpdate')->with([
			'EMAIL' => [['type' => 'WORK', 'value' => 'lars@contoso.example']],
			'FN' => 'Lars Becker',
			'TEL' => [['type' => 'WORK', 'value' => '+49 30 1234 5678']],
			'ORG' => 'Contoso GmbH',
			'TITLE' => 'Head of Rollout',
			'ADR' => [['type' => 'WORK', 'value' => ';;Unter den Linden 5, 10117 Berlin;;;;']],
			'URL' => 'https://contoso.example',
		], 'key-contacts');
		$r = $this->service->upsert('Lars Becker', 'lars@contoso.example', ['phone' => '+49 30 1234  5678', 'org' => 'Contoso GmbH', 'title' => 'Head of Rollout', 'address' => 'Unter den Linden 5, 10117 Berlin', 'url' => 'contoso.example']);
		$this->assertSame('created', $r['result']);
	}

	public function testUpsertUpdatesTheExistingCardAndKeepsItsPhones(): void {
		$default = $this->book('contacts', false, false, Constants::PERMISSION_ALL);
		$default->method('search')->willReturn([['URI' => 'abc.vcf', 'FN' => 'Lars', 'EMAIL' => ['lars@contoso.example'], 'TEL' => [['value' => '+49 30 1234 5678']]]]);
		$this->manager->method('getUserAddressBooks')->willReturn([$default]);
		$this->manager->expects($this->once())->method('createOrUpdate')->with($this->callback(function (array $p) {
			// Same number in another format is not added twice; the new one is.
			return $p['URI'] === 'abc.vcf' && !isset($p['EMAIL'])
				&& array_column($p['TEL'], 'value') === ['+49 30 1234 5678', '+49 151 000 111'];
		}), 'key-contacts');
		$this->assertSame('updated', $this->service->upsert('', 'lars@contoso.example', ['phone' => '+49 151 000 111'])['result']);
	}

	private function book(string $uri, bool $shared, bool $system, int $permissions): IAddressBook {
		$book = $this->createMock(IAddressBook::class);
		$book->method('getUri')->willReturn($uri);
		$book->method('getKey')->willReturn('key-' . $uri);
		$book->method('isShared')->willReturn($shared);
		$book->method('isSystemAddressBook')->willReturn($system);
		$book->method('getPermissions')->willReturn($permissions);
		return $book;
	}
}
