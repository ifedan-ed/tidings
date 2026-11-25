<?php

declare(strict_types=1);

namespace OCA\Tidings\Service\Calendar;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

/**
 * Meeting invitations (iTIP, RFC 5546) without side effects: reading an
 * invitation, merging it into the user's copy of the event, and building
 * the REPLY. Storage and sending are elsewhere (InvitationService, and the
 * browser sends the reply from the right mail account).
 *
 * Why not Sabre's ITip\Broker: for an update to one occurrence of a series
 * it replaces the whole series with that one occurrence, and a cancelled
 * occurrence cancels every occurrence. Both lose events. The rules here:
 * - REQUEST with the series (a component without RECURRENCE-ID): the
 *   invitation replaces the user's copy.
 * - REQUEST with only occurrences: each replaces the override with the same
 *   RECURRENCE-ID, or is added; the series stays.
 * - CANCEL of the series: the event is deleted. CANCEL of one occurrence:
 *   that date is excluded (EXDATE) and its override removed.
 * - REPLY (the user organised it): the attendee's status is updated on the
 *   series or on that occurrence.
 * - An invitation older (lower SEQUENCE) than the copy the user has is
 *   reported as outdated and never applied.
 *
 * Time zones come from the invitation's VTIMEZONEs or the IANA/Windows
 * names vobject knows (Outlook sends "W. Europe Standard Time" and the like).
 */
class Itip {
	public const PARTSTATS = ['ACCEPTED', 'TENTATIVE', 'DECLINED'];

	/** Parse iCalendar text; throws \InvalidArgumentException when it is not a usable event. */
	public static function read(string $ics): VCalendar {
		try {
			$cal = Reader::read($ics, Reader::OPTION_FORGIVING);
		} catch (\Throwable $e) {
			throw new \InvalidArgumentException('The invitation could not be read.', 0, $e);
		}
		if (!$cal instanceof VCalendar || !isset($cal->VEVENT)) {
			throw new \InvalidArgumentException('The invitation has no event.');
		}
		foreach ($cal->VEVENT as $event) {
			if (!isset($event->UID)) {
				throw new \InvalidArgumentException('The invitation has no UID.');
			}
		}
		return $cal;
	}

	public static function method(VCalendar $cal): string {
		return strtoupper((string)($cal->METHOD ?? 'PUBLISH'));
	}

	public static function uid(VCalendar $cal): string {
		return (string)$cal->VEVENT->UID;
	}

	/** The series component (no RECURRENCE-ID), if the calendar has one. */
	public static function master(VCalendar $cal): ?VEvent {
		foreach ($cal->VEVENT as $event) {
			if (!isset($event->{'RECURRENCE-ID'})) {
				return $event;
			}
		}
		return null;
	}

	/** @return list<VEvent> the components that are single occurrences */
	public static function overrides(VCalendar $cal): array {
		$out = [];
		foreach ($cal->VEVENT as $event) {
			if (isset($event->{'RECURRENCE-ID'})) {
				$out[] = $event;
			}
		}
		return $out;
	}

	/** "mailto:Ann@X.org" -> "ann@x.org". */
	public static function address(?Property $p): string {
		$value = strtolower(trim((string)($p ?? '')));
		return str_starts_with($value, 'mailto:') ? substr($value, 7) : $value;
	}

	/** The occurrence key of a component: '' for the series, else the RECURRENCE-ID instant in UTC. */
	public static function instanceKey(VEvent $event): string {
		if (!isset($event->{'RECURRENCE-ID'})) {
			return '';
		}
		$rid = $event->{'RECURRENCE-ID'};
		return $rid->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
	}

	/**
	 * Everything the invitation card shows, for the component that the
	 * message is about (the series, or the first occurrence it changes).
	 *
	 * @param list<string> $mine the receiving account's addresses, lower-case
	 * @return array<string,mixed>
	 */
	public static function summarize(VCalendar $cal, array $mine): array {
		$event = self::master($cal) ?? $cal->VEVENT;
		$start = $event->DTSTART;
		$allDay = $start !== null && !$start->hasTime();
		$end = self::end($event);
		$attendees = [];
		$myStatus = null;
		foreach ($event->ATTENDEE ?? [] as $a) {
			$email = self::address($a);
			$isMe = in_array($email, $mine, true);
			$status = strtoupper((string)($a['PARTSTAT'] ?? 'NEEDS-ACTION'));
			if ($isMe) {
				$myStatus = $status;
			}
			$attendees[] = [
				'name' => (string)($a['CN'] ?? ''),
				'email' => $email,
				'status' => $status,
				'role' => strtoupper((string)($a['ROLE'] ?? 'REQ-PARTICIPANT')),
				'isMe' => $isMe,
			];
		}
		$organizer = isset($event->ORGANIZER) ? ['name' => (string)($event->ORGANIZER['CN'] ?? ''), 'email' => self::address($event->ORGANIZER)] : null;
		return [
			'method' => self::method($cal),
			'uid' => (string)$event->UID,
			'sequence' => (int)(string)($event->SEQUENCE ?? '0'),
			'title' => trim((string)($event->SUMMARY ?? '')),
			'location' => trim((string)($event->LOCATION ?? '')),
			'description' => mb_substr(trim((string)($event->DESCRIPTION ?? '')), 0, 4000),
			'url' => self::meetingLink($event),
			'start' => $start ? self::iso($start->getDateTime(), $allDay) : null,
			'end' => $end ? self::iso($end, $allDay) : null,
			'allDay' => $allDay,
			'timezone' => $start && $start->hasTime() && isset($start['TZID']) ? (string)$start['TZID'] : null,
			'rrule' => isset($event->RRULE) ? (string)$event->RRULE : null,
			'recurrenceId' => isset($event->{'RECURRENCE-ID'}) ? self::iso($event->{'RECURRENCE-ID'}->getDateTime(), !$event->{'RECURRENCE-ID'}->hasTime()) : null,
			'occurrences' => count(self::overrides($cal)),
			'status' => strtoupper((string)($event->STATUS ?? 'CONFIRMED')),
			'organizer' => $organizer,
			'attendees' => $attendees,
			'myStatus' => $myStatus,
			'iAmOrganizer' => $organizer !== null && in_array($organizer['email'], $mine, true),
		];
	}

	/** DTEND, or DTSTART + DURATION, or the default length (a day for all-day events). */
	public static function end(VEvent $event): ?\DateTimeImmutable {
		if (isset($event->DTEND)) {
			return $event->DTEND->getDateTime();
		}
		if (!isset($event->DTSTART)) {
			return null;
		}
		$start = $event->DTSTART->getDateTime();
		if (isset($event->DURATION)) {
			return $start->add($event->DURATION->getDateInterval());
		}
		return $event->DTSTART->hasTime() ? $start : $start->modify('+1 day');
	}

	private static function iso(\DateTimeInterface $at, bool $allDay): string {
		if ($allDay) {
			return $at->format('Y-m-d');
		}
		return \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}

	/** A video meeting link: Google's and Microsoft's own properties, URL, or the first meeting link in the text. */
	private static function meetingLink(VEvent $event): ?string {
		foreach (['X-GOOGLE-CONFERENCE', 'X-MICROSOFT-SKYPETEAMSMEETINGURL', 'URL'] as $name) {
			if (isset($event->{$name}) && preg_match('#^https://#i', (string)$event->{$name})) {
				return (string)$event->{$name};
			}
		}
		$text = (string)($event->DESCRIPTION ?? '') . ' ' . (string)($event->LOCATION ?? '');
		if (preg_match('#https://[\w.-]*(zoom\.us|meet\.google\.com|teams\.microsoft\.com|teams\.live\.com|webex\.com|whereby\.com|meet\.jit\.si)/[^\s<>"]+#i', $text, $m)) {
			return rtrim($m[0], '.,;)>');
		}
		return null;
	}

	/**
	 * Merge an invitation (REQUEST) into the user's copy.
	 *
	 * @return array{0:VCalendar, 1:bool} the new copy, and whether the invitation was outdated (then the copy is unchanged)
	 */
	public static function mergeRequest(VCalendar $incoming, ?VCalendar $existing): array {
		if ($existing === null) {
			return [self::stripMethod(clone $incoming), false];
		}
		if (self::isOutdated($incoming, $existing)) {
			return [$existing, true];
		}
		if (self::master($incoming) !== null) {
			// The whole series (or a single event): the invitation is the truth.
			return [self::stripMethod(clone $incoming), false];
		}
		$result = clone $existing;
		self::copyTimezones($incoming, $result);
		foreach (self::overrides($incoming) as $occurrence) {
			$key = self::instanceKey($occurrence);
			foreach (self::overrides($result) as $old) {
				if (self::instanceKey($old) === $key) {
					$result->remove($old);
				}
			}
			$result->add(clone $occurrence);
			self::unExclude($result, $occurrence);
		}
		return [$result, false];
	}

	/**
	 * Apply a cancellation. Returns null when the event should be deleted.
	 */
	public static function applyCancel(VCalendar $incoming, VCalendar $existing): ?VCalendar {
		if (self::master($incoming) !== null) {
			return null;
		}
		$result = clone $existing;
		$master = self::master($result);
		foreach (self::overrides($incoming) as $occurrence) {
			$key = self::instanceKey($occurrence);
			foreach (self::overrides($result) as $old) {
				if (self::instanceKey($old) === $key) {
					$result->remove($old);
				}
			}
			if ($master !== null) {
				$rid = $occurrence->{'RECURRENCE-ID'};
				$at = $rid->getDateTime();
				// EXDATE in the same form (and zone) as the series' DTSTART.
				if ($master->DTSTART->hasTime()) {
					$tz = $master->DTSTART->isFloating() ? null : $master->DTSTART->getDateTime()->getTimezone();
					$value = $tz ? $at->setTimezone($tz) : $at;
					$ex = $master->add('EXDATE', $value);
				} else {
					$ex = $master->add('EXDATE', $at->format('Ymd'), ['VALUE' => 'DATE']);
				}
				unset($ex);
			}
		}
		return isset($result->VEVENT) && count($result->select('VEVENT')) > 0 ? $result : null;
	}

	/**
	 * Apply an attendee's REPLY to the organiser's copy.
	 *
	 * @return array{0:VCalendar, 1:bool} the new copy, and whether anything changed
	 */
	public static function applyReply(VCalendar $incoming, VCalendar $existing): array {
		$result = clone $existing;
		$changed = false;
		foreach ($incoming->VEVENT as $reply) {
			$key = self::instanceKey($reply);
			$target = null;
			foreach ($result->VEVENT as $event) {
				if (self::instanceKey($event) === $key) {
					$target = $event;
				}
			}
			if ($target === null) {
				continue;
			}
			foreach ($reply->ATTENDEE ?? [] as $answer) {
				$email = self::address($answer);
				foreach ($target->ATTENDEE ?? [] as $attendee) {
					if (self::address($attendee) === $email) {
						$attendee['PARTSTAT'] = strtoupper((string)($answer['PARTSTAT'] ?? 'NEEDS-ACTION'));
						unset($attendee['RSVP']);
						$changed = true;
					}
				}
			}
		}
		return [$result, $changed];
	}

	/**
	 * Set the user's answer on every component the invitation covered.
	 * The user is added as an attendee when the invitation reached them
	 * through a list or a forward.
	 *
	 * @param list<string> $mine
	 * @return string the address the user answers as
	 */
	public static function setMyStatus(VCalendar $copy, VCalendar $incoming, array $mine, string $partstat, string $fallback, string $name): string {
		if (!in_array($partstat, self::PARTSTATS, true)) {
			throw new \InvalidArgumentException('Unknown answer.');
		}
		$keys = array_map(fn (VEvent $e) => self::instanceKey($e), iterator_to_array($incoming->VEVENT));
		$as = '';
		foreach ($copy->VEVENT as $event) {
			if (!in_array(self::instanceKey($event), $keys, true) && self::master($incoming) === null) {
				continue;
			}
			$found = false;
			foreach ($event->ATTENDEE ?? [] as $attendee) {
				if (in_array(self::address($attendee), $mine, true)) {
					$attendee['PARTSTAT'] = $partstat;
					unset($attendee['RSVP']);
					$as = $as ?: self::address($attendee);
					$found = true;
				}
			}
			if (!$found) {
				$event->add('ATTENDEE', 'mailto:' . $fallback, array_filter(['CN' => $name, 'PARTSTAT' => $partstat]));
				$as = $as ?: $fallback;
			}
		}
		return $as !== '' ? $as : $fallback;
	}

	/** The REPLY to send the organiser, for the components the invitation covered. */
	public static function buildReply(VCalendar $incoming, string $as, string $name, string $partstat, \DateTimeImmutable $now): VCalendar {
		$reply = new VCalendar([
			'PRODID' => '-//Tidings//Nextcloud Mail//EN',
			'METHOD' => 'REPLY',
		]);
		self::copyTimezones($incoming, $reply);
		foreach ($incoming->VEVENT as $event) {
			$out = $reply->add('VEVENT', [
				'UID' => (string)$event->UID,
				'DTSTAMP' => $now->setTimezone(new \DateTimeZone('UTC')),
				'SEQUENCE' => (string)($event->SEQUENCE ?? '0'),
			]);
			foreach (['RECURRENCE-ID', 'DTSTART', 'DTEND', 'DURATION', 'SUMMARY', 'ORGANIZER'] as $prop) {
				if (isset($event->{$prop})) {
					$out->add(clone $event->{$prop});
				}
			}
			$out->add('ATTENDEE', 'mailto:' . $as, array_filter(['CN' => $name, 'PARTSTAT' => $partstat]));
		}
		return $reply;
	}

	/** True when the user already holds a newer version than the invitation. */
	public static function isOutdated(VCalendar $incoming, VCalendar $existing): bool {
		foreach ($incoming->VEVENT as $event) {
			$key = self::instanceKey($event);
			foreach ($existing->VEVENT as $old) {
				if (self::instanceKey($old) === $key && (int)(string)($old->SEQUENCE ?? '0') > (int)(string)($event->SEQUENCE ?? '0')) {
					return true;
				}
			}
		}
		return false;
	}

	/** A copy for storage: no METHOD (a calendar object is not a message). */
	private static function stripMethod(VCalendar $cal): VCalendar {
		unset($cal->METHOD);
		return $cal;
	}

	private static function copyTimezones(VCalendar $from, VCalendar $to): void {
		$have = [];
		foreach ($to->select('VTIMEZONE') as $tz) {
			$have[(string)$tz->TZID] = true;
		}
		foreach ($from->select('VTIMEZONE') as $tz) {
			if (!isset($have[(string)$tz->TZID])) {
				$to->add(clone $tz);
			}
		}
	}

	/** A re-sent occurrence must not stay excluded. */
	private static function unExclude(VCalendar $cal, VEvent $occurrence): void {
		$master = self::master($cal);
		if ($master === null || !isset($master->EXDATE)) {
			return;
		}
		$key = self::instanceKey($occurrence);
		foreach ($master->select('EXDATE') as $exdate) {
			$keep = [];
			foreach ($exdate->getDateTimes() as $dt) {
				if ($dt->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z') !== $key) {
					$keep[] = $dt;
				}
			}
			if (count($keep) !== count($exdate->getDateTimes())) {
				$master->remove($exdate);
				if ($keep !== []) {
					$master->add('EXDATE', $keep);
				}
			}
		}
	}
}
