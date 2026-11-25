<?php

declare(strict_types=1);

namespace OCA\Tidings\Service\Calendar;

use OCP\Calendar\IManager;
use OCP\IConfig;
use Psr\Container\ContainerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * The user's Nextcloud calendars, read and written through Nextcloud's own
 * CalDAV backend.
 *
 * Why the backend and not the public calendar API: the public API writes
 * through an embedded CalDAV server whose scheduling plugin mails every
 * attendee from Nextcloud's system address. A reply to an invitation must
 * go once, from the mail account the invitation reached, which the app
 * does itself. Writing to the backend stores the event and nothing else.
 * The backend is fetched lazily, so the class loads without the dav app.
 */
class CalendarStore {
	public function __construct(
		private ContainerInterface $container,
		private IConfig $config,
		private IManager $calendarManager,
	) {
	}

	private function backend(): object {
		return $this->container->get('OCA\DAV\CalDAV\CalDavBackend');
	}

	private static function principal(string $userId): string {
		return 'principals/users/' . $userId;
	}

	/**
	 * Calendars the user owns that hold events and can be written.
	 *
	 * @return list<array{id:int, uri:string, name:string, color:string}>
	 */
	public function calendars(string $userId): array {
		$out = [];
		foreach ($this->backend()->getCalendarsForUser(self::principal($userId)) as $cal) {
			$components = $cal['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set'] ?? null;
			$events = $components === null || in_array('VEVENT', method_exists($components, 'getValue') ? $components->getValue() : ['VEVENT'], true);
			$readOnly = (bool)($cal['{http://owncloud.org/ns}read-only'] ?? false);
			$own = ($cal['principaluri'] ?? '') === self::principal($userId);
			if (!$events || $readOnly || !$own || str_starts_with((string)$cal['uri'], 'contact_birthdays')) {
				continue;
			}
			$out[] = [
				'id' => (int)$cal['id'],
				'uri' => (string)$cal['uri'],
				'name' => (string)($cal['{DAV:}displayname'] ?? $cal['uri']),
				'color' => (string)($cal['{http://apple.com/ns/ical/}calendar-color'] ?? ''),
			];
		}
		return $out;
	}

	/**
	 * The user's default calendar for new events (Calendar app setting), else
	 * the first one. A user who never opened a calendar has none yet; the
	 * usual "Personal" calendar is created then, as Nextcloud itself does on
	 * first use.
	 */
	public function defaultUri(string $userId): ?string {
		$calendars = $this->calendars($userId);
		if ($calendars === []) {
			$this->backend()->createCalendar(self::principal($userId), 'personal', ['{DAV:}displayname' => 'Personal']);
			$calendars = $this->calendars($userId);
		}
		$wanted = $this->config->getUserValue($userId, 'dav', 'defaultCalendar', 'personal');
		foreach ($calendars as $c) {
			if ($c['uri'] === $wanted) {
				return $c['uri'];
			}
		}
		return $calendars[0]['uri'] ?? null;
	}

	/**
	 * The user's copy of an event, by UID, in any of their calendars.
	 *
	 * @return array{calendarId:int, calendarUri:string, objectUri:string, data:VCalendar}|null
	 */
	public function find(string $userId, string $uid): ?array {
		$path = $this->backend()->getCalendarObjectByUID(self::principal($userId), $uid);
		if (!is_string($path) || !str_contains($path, '/')) {
			return null;
		}
		[$calendarUri, $objectUri] = explode('/', $path, 2);
		$calendarId = $this->calendarId($userId, $calendarUri);
		if ($calendarId === null) {
			return null;
		}
		$object = $this->backend()->getCalendarObject($calendarId, $objectUri);
		if (!is_array($object) || !isset($object['calendardata'])) {
			return null;
		}
		$data = Reader::read((string)$object['calendardata'], Reader::OPTION_FORGIVING);
		return $data instanceof VCalendar ? ['calendarId' => $calendarId, 'calendarUri' => $calendarUri, 'objectUri' => $objectUri, 'data' => $data] : null;
	}

	/**
	 * Write an event: over the existing copy, or new into $calendarUri.
	 *
	 * @param array{calendarId:int, objectUri:string}|null $existing
	 */
	public function put(string $userId, ?array $existing, ?string $calendarUri, VCalendar $data): string {
		$text = $data->serialize();
		if ($existing !== null) {
			$this->backend()->updateCalendarObject($existing['calendarId'], $existing['objectUri'], $text);
			return (string)($existing['calendarUri'] ?? '');
		}
		$uri = $calendarUri ?? $this->defaultUri($userId);
		$calendarId = $uri !== null ? $this->calendarId($userId, $uri) : null;
		if ($calendarId === null) {
			throw new \InvalidArgumentException('No calendar to add the event to.');
		}
		$this->backend()->createCalendarObject($calendarId, self::objectUri((string)$data->VEVENT->UID), $text);
		return $uri;
	}

	/** @param array{calendarId:int, objectUri:string} $existing */
	public function delete(array $existing): void {
		$this->backend()->deleteCalendarObject($existing['calendarId'], $existing['objectUri']);
	}

	/**
	 * Busy events overlapping a time span, for conflict warnings. Free
	 * (transparent) and cancelled events and the event itself are left out.
	 *
	 * @return list<array{title:string, start:string|null, allDay:bool}>
	 */
	public function busy(string $userId, \DateTimeImmutable $start, \DateTimeImmutable $end, string $exceptUid): array {
		$query = $this->calendarManager->newQuery(self::principal($userId));
		$query->setTimerangeStart($start);
		$query->setTimerangeEnd($end);
		$query->setLimit(20);
		$out = [];
		foreach ($this->calendarManager->searchForPrincipal($query) as $hit) {
			if (($hit['uid'] ?? '') === $exceptUid || ($hit['type'] ?? 'VEVENT') !== 'VEVENT') {
				continue;
			}
			$event = $hit['objects'][0] ?? [];
			// Single-value properties come as [value, parameters] (CalDavBackend::transformSearchData).
			$prop = fn (string $name) => $event[$name][0] ?? null;
			if (strtoupper((string)$prop('TRANSP')) === 'TRANSPARENT' || strtoupper((string)$prop('STATUS')) === 'CANCELLED') {
				continue;
			}
			$dt = $prop('DTSTART');
			$params = $event['DTSTART'][1] ?? [];
			$allDay = isset($params['VALUE']) && strtoupper((string)$params['VALUE']) === 'DATE';
			$out[] = [
				'title' => (string)($prop('SUMMARY') ?? ''),
				'start' => $dt instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($dt)->setTimezone(new \DateTimeZone('UTC'))->format($allDay ? 'Y-m-d' : 'Y-m-d\TH:i:s\Z') : null,
				'allDay' => $allDay,
			];
		}
		return $out;
	}

	private function calendarId(string $userId, string $uri): ?int {
		foreach ($this->calendars($userId) as $c) {
			if ($c['uri'] === $uri) {
				return $c['id'];
			}
		}
		return null;
	}

	/** A safe object name from a UID (UIDs may contain "/" or "@"). */
	public static function objectUri(string $uid): string {
		return preg_match('/^[A-Za-z0-9._-]{1,200}$/', $uid) ? $uid . '.ics' : sha1($uid) . '.ics';
	}
}
