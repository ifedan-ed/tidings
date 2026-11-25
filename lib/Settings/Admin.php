<?php

declare(strict_types=1);

namespace OCA\Tidings\Settings;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\AppSettings;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\Settings\ISettings;
use OCP\Util;

/** The admin form, shown under Administration > Groupware. */
class Admin implements ISettings {
	public function __construct(
		private AppSettings $settings,
		private IAppConfig $appConfig,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'tidings-admin');
		return new TemplateResponse(Application::APP_ID, 'admin', [
			'jmapUrl' => $this->appConfig->getValueString(Application::APP_ID, AppSettings::KEY_JMAP_URL),
			'oauthClientId' => $this->settings->getOAuthClientId(),
			'indexerUrl' => $this->settings->getIndexerUrl(),
			'hasSecret' => $this->settings->getIndexerSecret() !== '',
			'linkThresholdMb' => $this->settings->getLinkThresholdMb(),
		], '');
	}

	public function getSection(): string {
		return 'groupware';
	}

	public function getPriority(): int {
		return 60;
	}
}
