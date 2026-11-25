<?php

declare(strict_types=1);

namespace OCA\Tidings\Service\Calendar;

use OCP\AppFramework\Utility\ITimeFactory;
use Sabre\VObject\Component\VCalendar;

/**
 * Invitations and events between a message and the user's Nextcloud
 * calendar: what the invitation card shows, and what Accept, Tentative,
 * Decline, a cancellation or a reply do. Nothing is written unless the user
 * presses a button; nothing is mailed from here (the browser sends the
 * REPLY from the mail account).
 */
class InvitationService {
	public function __construct(
		private CalendarStore $store,
		private ITimeFactory $time,
	) {
	}

	/**
	 * The card: the invitation, and where it stands in the user's calendar.
	 *
	 * @param list<string> $mine the receiving account's addresses
	 * @return array<string,mixed>
	 */
	public function inspect(string $userId, string $ics, array $mine): array {
		$mine = self::lower($mine);
		$incoming = Itip::read($ics);
		$summary = Itip::summarize($incoming, $mine);
		$existing = $this->store->find($userId, $summary['uid']);
		$summary['calendar'] = null;
		$summary['outdated'] = false;
		if ($existing !== null) {
			$mineThere = Itip::summarize($existing['data'], $mine);
			$summary['calendar'] = ['uri' => $existing['calendarUri'], 'myStatus' => $mineThere['myStatus'], 'cancelled' => $mineThere['status'] === 'CANCELLED'];
			$summary['outdated'] = in_array($summary['method'], ['REQUEST', 'CANCEL'], true) && Itip::isOutdated($incoming, $existing['data']);
		}
		$summary['conflicts'] = [];
		if ($summary['method'] === 'REQUEST' && $summary['start'] !== null && !$summary['allDay']) {
			$start = new \DateTimeImmutable($summary['start']);
			$end = $summary['end'] !== null ? new \DateTimeImmutable($summary['end']) : $start->modify('+1 hour');
			if ($end > $start) {
				$summary['conflicts'] = $this->store->busy($userId, $start, $end, $summary['uid']);
			}
		}
		$summary['calendars'] = $this->store->calendars($userId);
		$summary['defaultCalendar'] = $this->store->defaultUri($userId);
		return $summary;
	}

	/**
	 * Accept, Tentative or Decline: the event goes into (or is updated in)
	 * the calendar with the answer, and the REPLY to send is returned.
	 *
	 * @param list<string> $mine
	 * @return array{to:string, toName:string, as:string, reply:string, subject:string, text:string}
	 */
	public function respond(string $userId, string $ics, array $mine, string $fallback, string $name, string $answer, ?string $calendarUri): array {
		$mine = self::lower($mine);
		$answer = strtoupper($answer);
		$incoming = Itip::read($ics);
		if (Itip::method($incoming) !== 'REQUEST') {
			throw new \InvalidArgumentException('This is not an invitation.');
		}
		$existing = $this->store->find($userId, Itip::uid($incoming));
		[$copy, $outdated] = Itip::mergeRequest($incoming, $existing['data'] ?? null);
		if ($outdated) {
			throw new \InvalidArgumentException('A newer version of this event is already in your calendar.');
		}
		$as = Itip::setMyStatus($copy, $incoming, $mine, $answer, strtolower($fallback), $name);
		$this->store->put($userId, $existing, $calendarUri, $copy);
		$summary = Itip::summarize($incoming, [$as]);
		$organizer = $summary['organizer'] ?? null;
		if ($organizer === null || $organizer['email'] === '') {
			throw new \InvalidArgumentException('The invitation names no organiser to answer.');
		}
		$reply = Itip::buildReply($incoming, $as, $name, $answer, $this->now());
		$verb = ['ACCEPTED' => 'Accepted', 'TENTATIVE' => 'Tentative', 'DECLINED' => 'Declined'][$answer];
		$who = trim($name) !== '' ? $name : $as;
		return [
			'to' => $organizer['email'],
			'toName' => $organizer['name'],
			'as' => $as,
			'reply' => $reply->serialize(),
			'subject' => $verb . ': ' . $summary['title'],
			'text' => sprintf('%s %s: %s', $who, ['ACCEPTED' => 'accepted', 'TENTATIVE' => 'tentatively accepted', 'DECLINED' => 'declined'][$answer], $summary['title']),
		];
	}

	/** Apply a cancellation: the event or the one occurrence leaves the calendar. */
	public function cancel(string $userId, string $ics): string {
		$incoming = Itip::read($ics);
		if (Itip::method($incoming) !== 'CANCEL') {
			throw new \InvalidArgumentException('This is not a cancellation.');
		}
		$existing = $this->store->find($userId, Itip::uid($incoming));
		if ($existing === null) {
			return 'absent';
		}
		if (Itip::isOutdated($incoming, $existing['data'])) {
			throw new \InvalidArgumentException('A newer version of this event is already in your calendar.');
		}
		$after = Itip::applyCancel($incoming, $existing['data']);
		if ($after === null) {
			$this->store->delete($existing);
			return 'deleted';
		}
		$this->store->put($userId, $existing, null, $after);
		return 'updated';
	}

	/** An attendee's answer to an event the user organised. */
	public function applyReply(string $userId, string $ics): string {
		$incoming = Itip::read($ics);
		if (Itip::method($incoming) !== 'REPLY') {
			throw new \InvalidArgumentException('This is not a reply.');
		}
		$existing = $this->store->find($userId, Itip::uid($incoming));
		if ($existing === null) {
			return 'absent';
		}
		[$after, $changed] = Itip::applyReply($incoming, $existing['data']);
		if ($changed) {
			$this->store->put($userId, $existing, null, $after);
		}
		return $changed ? 'updated' : 'unchanged';
	}

	/**
	 * "Add to calendar": a new event from fields the user confirmed.
	 *
	 * @param array{title:string, start:string, end:string, allDay:bool, location?:string, description?:string, timezone?:string} $fields
	 */
	public function createEvent(string $userId, array $fields, ?string $calendarUri): string {
		$title = trim($fields['title']);
		if ($title === '') {
			throw new \InvalidArgumentException('The event needs a title.');
		}
		$allDay = (bool)$fields['allDay'];
		$tz = new \DateTimeZone(self::validZone($fields['timezone'] ?? 'UTC'));
		$start = new \DateTimeImmutable($fields['start'], $tz);
		$end = new \DateTimeImmutable($fields['end'], $tz);
		if ($allDay) {
			$start = $start->setTime(0, 0);
			$end = $end->setTime(0, 0);
			if ($end <= $start) {
				$end = $start->modify('+1 day');
			}
		} elseif ($end <= $start) {
			throw new \InvalidArgumentException('The event must end after it starts.');
		}
		$uid = bin2hex(random_bytes(16)) . '@tidings';
		$cal = new VCalendar(['PRODID' => '-//Tidings//Nextcloud Mail//EN']);
		$event = $cal->add('VEVENT', ['UID' => $uid, 'DTSTAMP' => $this->now(), 'SUMMARY' => $title]);
		if ($allDay) {
			$event->add('DTSTART', $start->format('Ymd'), ['VALUE' => 'DATE']);
			$event->add('DTEND', $end->format('Ymd'), ['VALUE' => 'DATE']);
		} else {
			$event->add('DTSTART', $start->setTimezone($tz));
			$event->add('DTEND', $end->setTimezone($tz));
		}
		foreach (['location' => 'LOCATION', 'description' => 'DESCRIPTION'] as $key => $prop) {
			if (trim((string)($fields[$key] ?? '')) !== '') {
				$event->add($prop, trim((string)$fields[$key]));
			}
		}
		return $this->store->put($userId, null, $calendarUri, $cal);
	}

	private function now(): \DateTimeImmutable {
		return (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new \DateTimeZone('UTC'));
	}

	/** @param list<string> $list @return list<string> */
	private static function lower(array $list): array {
		return array_values(array_unique(array_filter(array_map(static fn ($s) => strtolower(trim((string)$s)), $list))));
	}

	private static function validZone(string $zone): string {
		return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
	}
}
