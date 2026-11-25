<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Db\MailJob;
use OCA\Tidings\Service\MailJobs;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Snooze, "remind me if no reply" and scheduled-send filing. The browser
 * does the visible part (moving to Snoozed, sending with a hold) and
 * registers the job here; the server finishes it later (MailJobs).
 */
class JobsController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private MailJobs $jobs,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	#[NoAdminRequired]
	public function index(string $account = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['jobs' => $this->jobs->list($this->userId(), $account)]));
	}

	/** @param list<string> $emailIds */
	#[NoAdminRequired]
	public function snooze(string $account = '', array $emailIds = [], string $snoozedId = '', int $until = 0): JSONResponse {
		return $this->guarded(function () use ($account, $emailIds, $snoozedId, $until) {
			$ids = array_values(array_filter($emailIds, static fn ($id) => is_string($id) && $id !== ''));
			if ($ids === [] || $snoozedId === '') {
				throw new \InvalidArgumentException('Nothing to snooze.');
			}
			$job = $this->jobs->add($this->userId(), $account, MailJob::SNOOZE, $until, ['emailIds' => array_slice($ids, 0, 500), 'snoozedId' => $snoozedId]);
			return new JSONResponse(['job' => $job->toArray()], 201);
		});
	}

	#[NoAdminRequired]
	public function remind(string $account = '', string $emailId = '', int $until = 0): JSONResponse {
		return $this->guarded(function () use ($account, $emailId, $until) {
			if ($emailId === '') {
				throw new \InvalidArgumentException('Which message?');
			}
			return new JSONResponse(['job' => $this->jobs->add($this->userId(), $account, MailJob::REMIND, $until, ['emailId' => $emailId])->toArray()], 201);
		});
	}

	#[NoAdminRequired]
	public function scheduled(string $account = '', string $emailId = '', string $submissionId = '', int $sendAt = 0): JSONResponse {
		return $this->guarded(function () use ($account, $emailId, $submissionId, $sendAt) {
			if ($emailId === '' || $submissionId === '') {
				throw new \InvalidArgumentException('Which message?');
			}
			// Checked a minute after the send time.
			$job = $this->jobs->add($this->userId(), $account, MailJob::SCHEDULED, $sendAt + 60, ['emailId' => $emailId, 'submissionId' => $submissionId, 'sendAt' => $sendAt]);
			return new JSONResponse(['job' => $job->toArray()], 201);
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['removed' => $this->jobs->cancel($this->userId(), $id)]));
	}

	/** Run a job at once, e.g. "Unsnooze". */
	#[NoAdminRequired]
	public function run(int $id): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['done' => $this->jobs->runNow($this->userId(), $id)]));
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
