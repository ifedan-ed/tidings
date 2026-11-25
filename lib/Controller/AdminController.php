<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\AppSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Saves the admin settings form. Admin only (no NoAdminRequired). */
class AdminController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private AppSettings $settings,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	public function save(?string $jmapUrl = null, ?string $oauthClientId = null, ?string $indexerUrl = null, ?string $indexerSecret = null, ?int $linkThresholdMb = null): JSONResponse {
		return $this->guarded(function () use ($jmapUrl, $oauthClientId, $indexerUrl, $indexerSecret, $linkThresholdMb): JSONResponse {
			$values = array_filter([
				'jmapUrl' => $jmapUrl,
				'oauthClientId' => $oauthClientId,
				'indexerUrl' => $indexerUrl,
				'indexerSecret' => $indexerSecret,
				'linkThresholdMb' => $linkThresholdMb,
			], static fn ($v) => $v !== null);
			$this->settings->save($values);
			return new JSONResponse(['saved' => true]);
		});
	}
}
