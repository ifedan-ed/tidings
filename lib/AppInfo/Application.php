<?php

declare(strict_types=1);

namespace OCA\Tidings\AppInfo;

use OCA\Tidings\Search\MailSearchProvider;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * App bootstrap. Services are wired by constructor auto-wiring; only the
 * search provider is registered by hand.
 */
class Application extends App implements IBootstrap {
	public const APP_ID = 'tidings';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		// "Mail" in Nextcloud's top search bar.
		$context->registerSearchProvider(MailSearchProvider::class);
	}

	public function boot(IBootContext $context): void {
	}
}
