<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\AccountViews;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\ContactsService;
use OCA\Tidings\Service\FirstScreenService;
use OCA\Tidings\Service\SemanticPreferences;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

/**
 * Serves the single page. To make the first paint fast, the page already
 * carries every account's session and access token, and the inbox of the
 * view that was open last, so the browser can draw it without a request.
 */
class PageController extends Controller {
	/** Inboxes preloaded into the page at most (unified view with many accounts). */
	private const PRELOAD_MAX = 4;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private AppSettings $settings,
		private AccountStore $accounts,
		private AccountViews $views,
		private SemanticPreferences $semantic,
		private ContactsService $contacts,
		private FirstScreenService $firstScreen,
		private IInitialState $initialState,
		private IConfig $config,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param string $account open this account (after a sign-in)
	 * @param string $connectError a sign-in error to show
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(string $connectError = '', string $account = ''): TemplateResponse {
		$userId = $this->userSession->getUser()?->getUID() ?? '';
		$configured = $this->settings->isConfigured();
		$view = $account !== '' ? $account : $this->config->getUserValue($userId, Application::APP_ID, AccountsController::VIEW_KEY, '');

		$accountViews = [];
		$preload = [];
		$sessions = [];
		foreach ($this->accounts->list($userId) as $item) {
			$one = $this->views->one($userId, $item);
			$accountViews[] = $one['view'];
			if ($one['session'] !== null) {
				if (!$item->isProxied()) {
					$sessions[] = $one['session'];
				}
				$preload[$item->id] = $one;
			}
		}
		// Which inboxes the page carries: the account that was open, or
		// every account in the unified view. Only accounts on the main
		// server are fetched here (a few milliseconds each); another server
		// could be slow and would hold up the whole page, so the browser
		// loads those itself.
		if ($view === 'all' && count($preload) > 1) {
			$inView = array_keys($preload);
		} else {
			$inView = [isset($preload[$view]) ? $view : (array_key_first($preload) ?? '')];
		}
		$firstScreens = [];
		$main = $configured ? $this->settings->getJmapUrl() : '';
		foreach (array_slice(array_filter($inView), 0, self::PRELOAD_MAX) as $id) {
			$one = $preload[$id];
			if ($one['access'] === null || $one['access']->account->server !== $main) {
				continue;
			}
			$screen = $this->firstScreen->load($one['access'], $one['session']);
			if ($screen !== null) {
				$firstScreens[$id] = $screen;
			}
		}

		$this->initialState->provideInitialState('boot', [
			'configured' => $configured,
			'mainServer' => $main,
			'error' => $connectError,
			'semanticAvailable' => $this->settings->isSemanticAvailable(),
			'semanticEnabled' => $this->semantic->isEnabled($userId),
			'contactsAvailable' => $this->contacts->isAvailable(),
			'linkThresholdBytes' => $this->settings->getLinkThresholdBytes(),
			'accounts' => $accountViews,
			'view' => $view,
			'firstScreens' => (object)$firstScreens,
		]);

		Util::addScript(Application::APP_ID, 'tidings-main');
		Util::addStyle(Application::APP_ID, 'tidings-main');

		$response = new TemplateResponse(Application::APP_ID, 'main');
		$response->setContentSecurityPolicy($this->policy($main, $sessions));
		return $response;
	}

	/**
	 * Let the page talk to the mail servers of OAuth accounts. Remote images
	 * are allowed by the page policy because the message frame carries its
	 * own, stricter policy that blocks them until the reader asks.
	 *
	 * @param list<array<string,mixed>> $sessions raw sessions of the connected OAuth accounts
	 */
	private function policy(string $main, array $sessions): ContentSecurityPolicy {
		$policy = new ContentSecurityPolicy();
		$origins = [self::origin($main)];
		foreach ($sessions as $session) {
			foreach (['apiUrl', 'uploadUrl', 'downloadUrl', 'eventSourceUrl'] as $key) {
				if (is_string($session[$key] ?? null)) {
					$origins[] = self::origin($session[$key]);
				}
			}
		}
		foreach (array_unique(array_filter($origins)) as $origin) {
			$policy->addAllowedConnectDomain($origin);
		}
		$policy->addAllowedImageDomain('*');
		$policy->addAllowedImageDomain('blob:');
		$policy->addAllowedFrameDomain("'self'");
		return $policy;
	}

	private static function origin(string $url): string {
		$parts = parse_url($url);
		if (!isset($parts['scheme'], $parts['host'])) {
			return '';
		}
		return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
	}
}
