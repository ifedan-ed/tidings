<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\FilesService;
use OCA\Tidings\Service\JmapSessionService;
use OCA\Tidings\Service\TokenProvider;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** Attach from Nextcloud and share links. See FilesService. */
class FilesController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private FilesService $files,
		private TokenProvider $tokens,
		private JmapSessionService $sessions,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	/** Copy a Nextcloud file into a blob of the account the message is sent from. */
	#[NoAdminRequired]
	public function attach(string $path = '', string $account = ''): JSONResponse {
		return $this->guarded(function () use ($path, $account): JSONResponse {
			$userId = $this->userId();
			$access = $this->tokens->access($userId, $account);
			return new JSONResponse(['attachment' => $this->files->attach($userId, $path, $access, $this->sessions->get($userId, $access))]);
		});
	}

	#[NoAdminRequired]
	public function shareLink(string $path = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['link' => $this->files->shareLink($this->userId(), $path)]));
	}

	#[NoAdminRequired]
	public function uploadTarget(string $name = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse($this->files->uploadTarget($this->userId(), $name)));
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
