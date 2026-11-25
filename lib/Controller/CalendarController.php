<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\Calendar\CalendarStore;
use OCA\Tidings\Service\Calendar\InvitationService;
use OCA\Tidings\Service\Calendar\ReplyMail;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Invitations and "Add to calendar", against the user's Nextcloud calendar.
 * The browser hands over the invitation's iCalendar text (it reads the
 * attachment from the mail server itself) and the receiving account's
 * addresses.
 */
class CalendarController extends Controller {
	use ErrorResponses;

	/** Invitations are small; this refuses anything that is clearly not one. */
	private const MAX_ICS = 1024 * 1024;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private InvitationService $invitations,
		private CalendarStore $store,
		private ITimeFactory $time,
		private IURLGenerator $urls,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	#[NoAdminRequired]
	public function calendars(): JSONResponse {
		return $this->guarded(fn () => new JSONResponse([
			'calendars' => $this->store->calendars($this->userId()),
			'default' => $this->store->defaultUri($this->userId()),
		]));
	}

	/** @param list<string> $addresses */
	#[NoAdminRequired]
	public function inspect(string $ics = '', array $addresses = []): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['invitation' => $this->invitations->inspect($this->userId(), self::checked($ics), $addresses)]));
	}

	/**
	 * Answer an invitation. Returns the reply as a complete message for the
	 * browser to import and send from the account.
	 *
	 * @param list<string> $addresses
	 */
	#[NoAdminRequired]
	public function respond(string $ics = '', array $addresses = [], string $from = '', string $name = '', string $answer = '', string $calendar = ''): JSONResponse {
		return $this->guarded(function () use ($ics, $addresses, $from, $name, $answer, $calendar): JSONResponse {
			if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException('No address to answer from.');
			}
			$r = $this->invitations->respond($this->userId(), self::checked($ics), $addresses, $from, $name, $answer, $calendar !== '' ? $calendar : null);
			$now = (new \DateTimeImmutable('@' . $this->time->getTime()));
			$domain = (string)(parse_url($this->urls->getAbsoluteURL('/'), PHP_URL_HOST) ?: 'tidings.invalid');
			$message = ReplyMail::build($name, $r['as'], $r['toName'], $r['to'], $r['subject'], $r['text'], $r['reply'], $now, $domain);
			return new JSONResponse(['message' => $message, 'to' => $r['to']]);
		});
	}

	#[NoAdminRequired]
	public function cancel(string $ics = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['result' => $this->invitations->cancel($this->userId(), self::checked($ics))]));
	}

	#[NoAdminRequired]
	public function applyReply(string $ics = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['result' => $this->invitations->applyReply($this->userId(), self::checked($ics))]));
	}

	#[NoAdminRequired]
	public function createEvent(string $title = '', string $start = '', string $end = '', bool $allDay = false, string $location = '', string $description = '', string $timezone = 'UTC', string $calendar = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['calendar' => $this->invitations->createEvent($this->userId(), [
			'title' => $title, 'start' => $start, 'end' => $end, 'allDay' => $allDay,
			'location' => $location, 'description' => $description, 'timezone' => $timezone,
		], $calendar !== '' ? $calendar : null)], 201));
	}

	private static function checked(string $ics): string {
		if ($ics === '' || strlen($ics) > self::MAX_ICS) {
			throw new \InvalidArgumentException('No usable invitation.');
		}
		return $ics;
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
