<?php

declare(strict_types=1);

namespace OCA\Tidings\Tests\Unit;

use OCA\Tidings\Service\Calendar\Itip;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;

/**
 * Invitations in the shapes Google, Outlook (Exchange), Apple and Zoom send
 * them (tests/php/fixtures/ics), through the merge rules of RFC 5546.
 */
class ItipTest extends TestCase {
	private const ME = ['dan@example.org'];

	private static function load(string $name): VCalendar {
		return Itip::read((string)file_get_contents(__DIR__ . '/../fixtures/ics/' . $name));
	}

	public function testGoogleInvitationIsSummarisedInUtcWithTheMeetLink(): void {
		$s = Itip::summarize(self::load('google-request.ics'), self::ME);
		$this->assertSame('REQUEST', $s['method']);
		$this->assertSame('Q1 planning', $s['title']);
		// 10:00 in Lagos (UTC+1) is 09:00 UTC.
		$this->assertSame('2026-12-03T09:00:00Z', $s['start']);
		$this->assertSame('2026-12-03T10:00:00Z', $s['end']);
		$this->assertSame('https://meet.google.com/abc-defg-hij', $s['url']);
		$this->assertSame(['name' => 'Ngozi Eze', 'email' => 'ngozi.eze@gmail.example'], $s['organizer']);
		$this->assertSame('NEEDS-ACTION', $s['myStatus']);
		$this->assertFalse($s['iAmOrganizer']);
		$this->assertCount(2, $s['attendees']);
	}

	public function testOutlookWindowsTimeZoneNamesAreUnderstood(): void {
		$s = Itip::summarize(self::load('outlook-recurring-request.ics'), self::ME);
		// 10:00 W. Europe Standard Time in December is 09:00 UTC.
		$this->assertSame('2026-12-01T09:00:00Z', $s['start']);
		$this->assertStringContainsString('FREQ=WEEKLY', (string)$s['rrule']);
		$this->assertStringStartsWith('https://teams.microsoft.com/', (string)$s['url']);
		$this->assertSame('OPT-PARTICIPANT', $s['attendees'][1]['role']);
	}

	public function testZoomLinkIsFoundInTheDescription(): void {
		$s = Itip::summarize(self::load('zoom-request.ics'), self::ME);
		$this->assertSame('https://us06web.zoom.us/j/87654321098?pwd=abcDEF123', $s['url']);
		// 09:00 New York in December (EST, UTC-5) is 14:00 UTC.
		$this->assertSame('2026-12-04T14:00:00Z', $s['start']);
		// Zoom leaves PARTSTAT out: it means "needs action".
		$this->assertSame('NEEDS-ACTION', $s['myStatus']);
	}

	public function testAppleSeriesWithAnExceptionIsKeptWholeAndAnswered(): void {
		$invite = self::load('apple-recurring-with-exception.ics');
		[$copy, $outdated] = Itip::mergeRequest($invite, null);
		$this->assertFalse($outdated);
		$this->assertFalse(isset($copy->METHOD), 'a stored event carries no METHOD');
		$this->assertCount(2, $copy->select('VEVENT'));
		$as = Itip::setMyStatus($copy, $invite, self::ME, 'ACCEPTED', 'dan@example.org', 'Dan');
		$this->assertSame('dan@example.org', $as);
		foreach ($copy->VEVENT as $event) {
			foreach ($event->ATTENDEE as $a) {
				if (Itip::address($a) === 'dan@example.org') {
					$this->assertSame('ACCEPTED', (string)$a['PARTSTAT']);
					$this->assertFalse(isset($a['RSVP']));
				}
			}
		}
		$reply = Itip::buildReply($invite, $as, 'Dan', 'ACCEPTED', new \DateTimeImmutable('2026-11-23T12:00:00Z'));
		$this->assertSame('REPLY', (string)$reply->METHOD);
		$this->assertCount(2, $reply->select('VEVENT'));
		foreach ($reply->VEVENT as $event) {
			$this->assertCount(1, $event->select('ATTENDEE'), 'a reply names only the one answering');
			$this->assertSame('ACCEPTED', (string)$event->ATTENDEE['PARTSTAT']);
			$this->assertSame('mailto:ada@icloud.example', (string)$event->ORGANIZER);
		}
	}

	public function testUpdatingOneOccurrenceKeepsTheSeries(): void {
		[$copy] = Itip::mergeRequest(self::load('outlook-recurring-request.ics'), null);
		[$copy, $outdated] = Itip::mergeRequest(self::load('outlook-occurrence-update.ics'), $copy);
		$this->assertFalse($outdated);
		$this->assertNotNull(Itip::master($copy), 'the series must survive');
		$overrides = Itip::overrides($copy);
		$this->assertCount(1, $overrides);
		$this->assertSame('Rollout sync (moved)', (string)$overrides[0]->SUMMARY);
		$this->assertSame('20261208T090000Z', Itip::instanceKey($overrides[0]));
		// Sent again with the same RECURRENCE-ID: replaced, not doubled.
		[$copy] = Itip::mergeRequest(self::load('outlook-occurrence-update.ics'), $copy);
		$this->assertCount(1, Itip::overrides($copy));
	}

	public function testCancellingOneOccurrenceExcludesOnlyThatDate(): void {
		[$copy] = Itip::mergeRequest(self::load('outlook-recurring-request.ics'), null);
		$after = Itip::applyCancel(self::load('outlook-occurrence-cancel.ics'), $copy);
		$this->assertNotNull($after);
		$master = Itip::master($after);
		$this->assertNotNull($master);
		$excluded = array_map(fn ($d) => $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'), $master->EXDATE->getDateTimes());
		$this->assertSame(['2026-12-15 09:00'], $excluded);
		// The expanded series really skips that Tuesday and keeps the others.
		$expanded = clone $after;
		$expanded = $expanded->expand(new \DateTime('2026-12-01T00:00:00Z'), new \DateTime('2026-12-23T00:00:00Z'));
		$starts = array_map(fn ($e) => $e->DTSTART->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('m-d'), iterator_to_array($expanded->VEVENT));
		$this->assertSame(['12-01', '12-08', '12-22'], $starts);
	}

	public function testCancellingTheSeriesDeletesTheEvent(): void {
		[$copy] = Itip::mergeRequest(self::load('outlook-recurring-request.ics'), null);
		$this->assertNull(Itip::applyCancel(self::load('outlook-series-cancel.ics'), $copy));
	}

	public function testAnOlderInvitationIsNotApplied(): void {
		[$copy] = Itip::mergeRequest(self::load('outlook-recurring-request.ics'), null);
		Itip::master($copy)->SEQUENCE = 5;
		[$same, $outdated] = Itip::mergeRequest(self::load('outlook-recurring-request.ics'), $copy);
		$this->assertTrue($outdated);
		$this->assertSame('5', (string)Itip::master($same)->SEQUENCE);
	}

	public function testAReplyUpdatesTheAttendeeOnTheOrganisersCopy(): void {
		$mine = Itip::read(implode("\r\n", [
			'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//x//EN', 'BEGIN:VEVENT', 'UID:team-lunch-2026-12@example.org',
			'DTSTART:20261210T090000Z', 'DTEND:20261210T100000Z', 'SUMMARY:Team lunch', 'ORGANIZER:mailto:dan@example.org',
			'ATTENDEE;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:kemi@gmail.example', 'END:VEVENT', 'END:VCALENDAR', '',
		]));
		$reply = self::load('google-reply.ics');
		$this->assertTrue(Itip::summarize($reply, self::ME)['iAmOrganizer']);
		[$updated, $changed] = Itip::applyReply($reply, $mine);
		$this->assertTrue($changed);
		$this->assertSame('TENTATIVE', (string)$updated->VEVENT->ATTENDEE['PARTSTAT']);
	}

	public function testSomeoneInvitedThroughAListAnswersAsThemselves(): void {
		$invite = self::load('google-request.ics');
		[$copy] = Itip::mergeRequest($invite, null);
		$as = Itip::setMyStatus($copy, $invite, ['other@example.org'], 'TENTATIVE', 'other@example.org', 'Other');
		$this->assertSame('other@example.org', $as);
		$found = array_filter(iterator_to_array($copy->VEVENT->ATTENDEE), fn ($a) => Itip::address($a) === 'other@example.org');
		$this->assertCount(1, $found);
	}

	public function testNotAnInvitationIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		Itip::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n");
	}
}
