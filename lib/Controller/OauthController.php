<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Exception\NotConfiguredException;
use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Service\Account;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\AccountViews;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\IndexerClient;
use OCA\Tidings\Service\JmapSessionService;
use OCA\Tidings\Service\OAuthService;
use OCA\Tidings\Service\SemanticPreferences;
use OCA\Tidings\Service\ServerDiscovery;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\Defaults;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Signing in to mailboxes with the mail server's OAuth, and handing out
 * tokens. One Nextcloud user can connect several mailboxes; each gets its
 * own grant.
 */
class OauthController extends Controller {
	use ErrorResponses;

	private const SESSION_KEY = 'tidings-oauth-pending';
	/** A started sign-in must finish within this many seconds. */
	private const PENDING_TTL = 900;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private ISession $session,
		private OAuthService $oauth,
		private AccountStore $accounts,
		private AccountViews $views,
		private JmapSessionService $sessions,
		private ServerDiscovery $discovery,
		private AppSettings $settings,
		private SemanticPreferences $semantic,
		private IndexerClient $indexer,
		private IURLGenerator $urls,
		private Defaults $defaults,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	/** The OAuth client ID metadata document; its URL is the client_id. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function clientMetadata(): JSONResponse {
		$response = new JSONResponse($this->oauth->clientMetadata($this->defaults->getName() . ' Mail'));
		$response->cacheFor(3600, true);
		return $response;
	}

	/**
	 * Start a sign-in and send the browser to the mail server's page.
	 *
	 * - account: sign in to that existing account again.
	 * - address: add a mailbox on the server found from it (see ServerDiscovery).
	 * - neither: add a mailbox on the admin's main mail server.
	 *
	 * Adding a further mailbox asks the server for its sign-in form even if
	 * the browser is already signed in there, so another login can be used.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UseSession]
	public function connect(string $account = '', string $address = ''): RedirectResponse {
		$userId = $this->userId();
		try {
			$existing = $account !== '' ? $this->accounts->get($userId, $account) : null;
			if ($account !== '' && $existing === null) {
				return $this->backToApp('This account is not connected.');
			}
			$hint = '';
			if ($existing !== null) {
				$server = $existing->server;
				$hint = $existing->username;
				$fresh = false;
			} elseif ($address !== '') {
				['server' => $server, 'loginHint' => $hint] = $this->discovery->resolve($address);
				$fresh = true;
			} else {
				$server = $this->settings->getJmapUrl();
				$first = $this->accounts->list($userId) === [];
				// The first mailbox is most likely the one named like the
				// Nextcloud account; later ones are someone else's login.
				$hint = $first ? (string)$this->userSession->getUser()?->getEMailAddress() : '';
				$fresh = !$first;
			}
			$state = bin2hex(random_bytes(16));
			$verifier = OAuthService::newVerifier();
			$this->session->set(self::SESSION_KEY, ['state' => $state, 'verifier' => $verifier, 'at' => time(), 'server' => $server, 'account' => $existing?->id]);
			return new RedirectResponse($this->oauth->authorizationUrl($server, $state, $verifier, $hint, $fresh));
		} catch (NotConfiguredException|UpstreamException|\InvalidArgumentException $e) {
			return $this->backToApp($e->getMessage());
		}
	}

	/** The mail server sends the browser back here with a code. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UseSession]
	#[UserRateLimit(limit: 20, period: 300)]
	public function callback(string $code = '', string $state = '', string $error = '', string $error_description = ''): RedirectResponse {
		$pending = $this->session->get(self::SESSION_KEY);
		$this->session->remove(self::SESSION_KEY);
		if ($error !== '') {
			return $this->backToApp($error === 'access_denied' ? 'Access was not granted.' : ($error_description ?: $error));
		}
		if (!is_array($pending) || !hash_equals((string)$pending['state'], $state) || time() - (int)$pending['at'] > self::PENDING_TTL) {
			return $this->backToApp('The sign-in expired. Try again.');
		}
		$userId = $this->userId();
		$server = (string)$pending['server'];
		try {
			$grant = $this->oauth->exchangeCode($server, $code, (string)$pending['verifier']);
			$username = (string)($this->sessions->fetch($server, 'Bearer ' . $grant->accessToken)['username'] ?? '');
			$target = is_string($pending['account'] ?? null) ? $this->accounts->get($userId, $pending['account']) : null;
			if ($target !== null && $target->username !== '' && strcasecmp($target->username, $username) !== 0) {
				$this->oauth->revoke($server, $grant);
				return $this->backToApp('That was ' . $username . ', not ' . $target->username . '.');
			}
			// Signing in to a mailbox that is already connected renews it
			// rather than listing it twice.
			$target ??= $this->accounts->find($userId, $server, $username);
			$target ??= new Account(Account::newId(), $server, Account::AUTH_OAUTH, $username, time());
			$this->accounts->save($userId, $target->withUsername($username));
			$this->accounts->putGrant($userId, $target->id, $grant);
		} catch (NotConfiguredException|NotConnectedException|UpstreamException|\UnexpectedValueException|\InvalidArgumentException $e) {
			$this->logger->warning('Mail sign-in failed: ' . $e->getMessage(), ['app' => 'tidings']);
			return $this->backToApp('Sign-in failed: ' . $e->getMessage());
		}
		$this->syncIndexer($userId);
		return new RedirectResponse($this->urls->linkToRoute('tidings.page.index', ['account' => $target->id]));
	}

	/** A working access token and the JMAP session of one account, for the browser. */
	#[NoAdminRequired]
	public function token(string $account = ''): JSONResponse {
		return $this->guarded(function () use ($account): JSONResponse {
			$userId = $this->userId();
			$found = $this->accounts->get($userId, $account);
			if ($found === null) {
				throw new NotConnectedException('This account is not connected.');
			}
			$one = $this->views->one($userId, $found);
			if (!$one['view']['connected']) {
				if ($one['view']['needsSignIn'] ?? false) {
					throw new NotConnectedException((string)$one['view']['error']);
				}
				throw new UpstreamException((string)$one['view']['error']);
			}
			$response = new JSONResponse($one['view']);
			$response->addHeader('Cache-Control', 'no-store');
			return $response;
		});
	}

	private function syncIndexer(string $userId): void {
		if (!$this->settings->isSemanticAvailable() || !$this->semantic->isEnabled($userId)) {
			return;
		}
		try {
			$this->indexer->sync($userId);
		} catch (NotConfiguredException|UpstreamException $e) {
			// The indexer picks new accounts up on its next poll anyway.
			$this->logger->info('Indexer not told about the new account: ' . $e->getMessage(), ['app' => 'tidings']);
		}
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	private function backToApp(string $error): RedirectResponse {
		return new RedirectResponse($this->urls->linkToRoute('tidings.page.index', ['connectError' => $error]));
	}
}
