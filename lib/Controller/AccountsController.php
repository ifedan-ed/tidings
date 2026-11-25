<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Db\MailJobMapper;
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
use OCA\Tidings\Service\StaticCredential;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The user's list of mailboxes: look up a server, add one with a password
 * or token, remove one, and remember which view was open last.
 *
 * OAuth sign-ins start in OauthController; this controller handles the
 * accounts that need a password or an API token, which is how servers
 * without OAuth for apps (Fastmail, Cyrus, James) are reached.
 */
class AccountsController extends Controller {
	use ErrorResponses;

	public const VIEW_KEY = 'view';

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private AccountStore $accounts,
		private AccountViews $views,
		private JmapSessionService $sessions,
		private ServerDiscovery $discovery,
		private OAuthService $oauth,
		private AppSettings $settings,
		private SemanticPreferences $semantic,
		private IndexerClient $indexer,
		private IConfig $config,
		private MailJobMapper $mailJobs,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['accounts' => $this->views->all($this->userId())]));
	}

	/**
	 * Where an address leads and how one signs in there: OAuth when the
	 * server offers it to apps, otherwise a password or token.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 300)]
	public function probe(string $address = ''): JSONResponse {
		return $this->guarded(function () use ($address): JSONResponse {
			['server' => $server, 'loginHint' => $hint] = $this->discovery->resolve($address);
			return new JSONResponse(['server' => $server, 'loginHint' => $hint, 'oauth' => $this->oauth->supportsOAuth($server)]);
		});
	}

	/**
	 * Add a mailbox with a password, app password or API token. The secret
	 * is checked against the server before anything is stored, and is then
	 * kept only in Nextcloud's encrypted credentials store.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 300)]
	public function create(string $address = '', string $kind = Account::AUTH_PASSWORD, string $username = '', #[\SensitiveParameter] string $secret = ''): JSONResponse {
		return $this->guarded(function () use ($address, $kind, $username, $secret): JSONResponse {
			$userId = $this->userId();
			if (!in_array($kind, [Account::AUTH_PASSWORD, Account::AUTH_TOKEN], true)) {
				throw new \InvalidArgumentException('Unknown sign-in kind.');
			}
			if ($secret === '' || ($kind === Account::AUTH_PASSWORD && trim($username) === '')) {
				throw new \InvalidArgumentException($kind === Account::AUTH_TOKEN ? 'Enter the token.' : 'Enter the username and password.');
			}
			['server' => $server, 'loginHint' => $hint] = $this->discovery->resolve($address);
			$credential = new StaticCredential($kind, trim($username) !== '' ? trim($username) : $hint, $secret);
			try {
				$session = $this->sessions->fetch($server, $credential->authorizationHeader());
			} catch (NotConnectedException) {
				throw new \InvalidArgumentException('The mail server did not accept these details.');
			}
			$name = (string)($session['username'] ?? $credential->username);
			$account = $this->accounts->find($userId, $server, $name)
				?? new Account(Account::newId(), $server, $kind, $name, time());
			$account = new Account($account->id, $server, $kind, $name, $account->addedAt);
			$this->accounts->save($userId, $account);
			$this->accounts->putCredential($userId, $account->id, $credential);
			$this->syncIndexer($userId);
			return new JSONResponse(['account' => $this->views->one($userId, $account)['view']], 201);
		});
	}

	/**
	 * Remove a mailbox: revoke its grant at the server, delete its secret,
	 * and drop its search vectors. A removed mailbox must not stay searchable.
	 */
	#[NoAdminRequired]
	public function destroy(string $accountId): JSONResponse {
		return $this->guarded(function () use ($accountId): JSONResponse {
			$userId = $this->userId();
			$account = $this->accounts->get($userId, $accountId);
			if ($account === null) {
				return new JSONResponse(['removed' => false]);
			}
			$grant = $account->isProxied() ? null : $this->accounts->grant($userId, $accountId);
			if ($grant !== null) {
				$this->oauth->revoke($account->server, $grant);
			}
			$this->accounts->remove($userId, $accountId);
			// Snoozes and reminders of that mailbox can no longer run.
			$this->mailJobs->deleteForAccount($userId, $accountId);
			if ($this->config->getUserValue($userId, Application::APP_ID, self::VIEW_KEY, '') === $accountId) {
				$this->config->deleteUserValue($userId, Application::APP_ID, self::VIEW_KEY);
			}
			if ($this->settings->isSemanticAvailable() && $this->semantic->isEnabled($userId)) {
				try {
					$this->indexer->forgetAccount($userId, $accountId);
				} catch (NotConfiguredException|UpstreamException $e) {
					// The indexer drops mailboxes that are no longer listed
					// on its next poll, so this is caught up later.
					$this->logger->warning('Could not reach the indexer on account removal: ' . $e->getMessage(), ['app' => 'tidings']);
				}
				if ($this->accounts->list($userId) === []) {
					$this->semantic->setEnabled($userId, false);
				}
			}
			return new JSONResponse(['removed' => true]);
		});
	}

	/** Remember the open view ("all" or an account id), so the next page load preloads it. */
	#[NoAdminRequired]
	public function setView(string $view = ''): JSONResponse {
		$userId = $this->userId();
		if ($view === 'all' || $this->accounts->get($userId, $view) !== null) {
			$this->config->setUserValue($userId, Application::APP_ID, self::VIEW_KEY, $view);
		}
		return new JSONResponse(['view' => $view]);
	}

	private function syncIndexer(string $userId): void {
		if (!$this->settings->isSemanticAvailable() || !$this->semantic->isEnabled($userId)) {
			return;
		}
		try {
			$this->indexer->sync($userId);
		} catch (NotConfiguredException|UpstreamException $e) {
			$this->logger->info('Indexer not told about the new account: ' . $e->getMessage(), ['app' => 'tidings']);
		}
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
