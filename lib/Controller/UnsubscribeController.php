<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\Unsubscriber;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** One-click unsubscribe (see Unsubscriber). */
class UnsubscribeController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private Unsubscriber $unsubscriber,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	#[NoAdminRequired]
	public function oneClick(string $url = ''): JSONResponse {
		return $this->guarded(function () use ($url) {
			$this->unsubscriber->oneClick($url);
			return new JSONResponse(['done' => true]);
		});
	}
}
