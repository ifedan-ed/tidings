<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\Calendar\CalendarStore;
use OCA\Tidings\Service\Calendar\InvitationService;
use OCA\Tidings\Service\Calendar\Itip;
use OCA\Tidings\Service\Calendar\ReplyMail;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;

class InvitationServiceTest extends TestCase {
	private CalendarStore&MockObject $store;
	private InvitationService $service;
	/** @var array<string,array{calendarId:int, calendarUri:string, objectUri:string, data:VCalendar}> what the "calendar" holds, by UID */
	private array $calendar = [];

	protected function setUp(): void {
		$this->store = $this->createMock(CalendarStore::class);
		$this->store->method('find')->willReturnCallback(fn ($u, string $uid) => isset($this->calendar[$uid]) ? $this->calendar[$uid] + ['data' => clone $this->calendar[$uid]['data']] : null);
		$this->store->method('put')->willReturnCallback(function ($u, ?array $existing, ?string $cal, VCalendar $data) {
			$uid = (string)$data->VEVENT->UID;
			$this->calendar[$uid] = ['calendarId' => 1, 'calendarUri' => $cal ?? 'personal', 'objectUri' => CalendarStore::objectUri($uid), 'data' => $data];
			return $cal ?? 'personal';
		});
		$this->store->method('delete')->willReturnCallback(function (array $existing) {
			foreach ($this->calendar as $uid => $e) {
				if ($e['objectUri'] === $existing['objectUri']) {
					unset($this->calendar[$uid]);
				}
			}
		});
		$this->store->method('calendars')->willReturn([['id' => 1, 'uri' => 'personal', 'name' => 'Personal', 'color' => '']]);
		$this->store->method('defaultUri')->willReturn('personal');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1795000000);
		$this->service = new InvitationService($this->store, $time);
	}

	private static function ics(string $name): string {
		return (string)file_get_contents(__DIR__ . '/../fixtures/ics/' . $name);
	}

	public function testAcceptStoresTheEventAndReturnsTheReplyForTheOrganiser(): void {
		$r = $this->service->respond('dan', self::ics('google-request.ics'), ['DAN@example.org'], 'dan@example.org', 'Dan', 'accepted', null);
		$this->assertSame('ngozi.eze@gmail.example', $r['to']);
		$this->assertSame('Accepted: Q1 planning', $r['subject']);
		$this->assertStringContainsString('METHOD:REPLY', $r['reply']);
		$stored = $this->calendar['4k2m9q1v7r6s0t3u8w5x@google.com']['data'];
		$this->assertFalse(isset($stored->METHOD));
		$card = $this->service->inspect('dan', self::ics('google-request.ics'), ['dan@example.org']);
		$this->assertSame('ACCEPTED', $card['calendar']['myStatus']);
	}

	public function testUpdateThenCancelOfOneOccurrenceThenOfTheSeries(): void {
		$this->service->respond('dan', self::ics('outlook-recurring-request.ics'), ['dan@example.org'], 'dan@example.org', 'Dan', 'TENTATIVE', null);
		$uid = '040000008200E00074C5B7101A82E0080000000010B8F0B1E276DD01000000000000000010000000A9F0';
		$this->service->respond('dan', self::ics('outlook-occurrence-update.ics'), ['dan@example.org'], 'dan@example.org', 'Dan', 'ACCEPTED', null);
		$this->assertNotNull(Itip::master($this->calendar[$uid]['data']));
		$this->assertCount(1, Itip::overrides($this->calendar[$uid]['data']));
		$this->assertSame('updated', $this->service->cancel('dan', self::ics('outlook-occurrence-cancel.ics')));
		$this->assertTrue(isset(Itip::master($this->calendar[$uid]['data'])->EXDATE));
		$this->assertSame('deleted', $this->service->cancel('dan', self::ics('outlook-series-cancel.ics')));
		$this->assertArrayNotHasKey($uid, $this->calendar);
		$this->assertSame('absent', $this->service->cancel('dan', self::ics('outlook-series-cancel.ics')));
	}

	public function testCardWarnsAboutConflictsButNotWithTheEventItself(): void {
		$this->store->expects($this->once())->method('busy')
			->with('dan', $this->callback(fn ($s) => $s->format('c') === '2026-12-03T09:00:00+00:00'), $this->anything(), '4k2m9q1v7r6s0t3u8w5x@google.com')
			->willReturn([['title' => 'Dentist', 'start' => '2026-12-03T09:30:00Z', 'allDay' => false]]);
		$card = $this->service->inspect('dan', self::ics('google-request.ics'), ['dan@example.org']);
		$this->assertSame('Dentist', $card['conflicts'][0]['title']);
	}

	public function testOnlyInvitationsCanBeAnswered(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->respond('dan', self::ics('outlook-series-cancel.ics'), ['dan@example.org'], 'dan@example.org', 'Dan', 'ACCEPTED', null);
	}

	public function testAddToCalendarCreatesAnEventInTheGivenZone(): void {
		$this->service->createEvent('dan', ['title' => 'Flight SW 412', 'start' => '2026-12-14T23:15', 'end' => '2026-12-15T05:40', 'allDay' => false, 'location' => 'Lagos', 'timezone' => 'Africa/Lagos'], null);
		$event = array_values($this->calendar)[0]['data']->VEVENT;
		$this->assertSame('Flight SW 412', (string)$event->SUMMARY);
		$this->assertSame('2026-12-14T22:15:00+00:00', $event->DTSTART->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('c'));
		$this->assertSame('Africa/Lagos', (string)$event->DTSTART['TZID']);
	}

	public function testAddToCalendarRefusesAnEndBeforeTheStart(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->service->createEvent('dan', ['title' => 'x', 'start' => '2026-12-14T10:00', 'end' => '2026-12-14T09:00', 'allDay' => false], null);
	}

	public function testTheReplyIsAProperImipMessage(): void {
		$raw = ReplyMail::build('Dan Àdé', 'dan@example.org', 'Ngozi Eze', 'ngozi.eze@gmail.example', 'Accepted: Q1 planning', 'Dan accepted', "BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nEND:VCALENDAR\r\n", new \DateTimeImmutable('2026-11-23T12:00:00Z'), 'cloud.example');
		$this->assertMatchesRegularExpression('/^From: =\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?= <dan@example\.org>\r\n/', $raw);
		$this->assertStringContainsString("To: Ngozi Eze <ngozi.eze@gmail.example>\r\n", $raw);
		$this->assertStringContainsString('Content-Type: text/calendar; charset=utf-8; method=REPLY', $raw);
		$this->assertStringContainsString('Content-Type: multipart/alternative; boundary="tidings-', $raw);
		$this->assertStringNotContainsString("\n\n", str_replace("\r\n", '', $raw), 'only CRLF line ends');
	}
}
