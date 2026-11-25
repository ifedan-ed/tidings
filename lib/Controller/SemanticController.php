<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Exception\NotConfiguredException;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Service\AccountStore;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\IndexerClient;
use OCA\Tidings\Service\SemanticPreferences;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The user's side of search by meaning: the on/off switch, the indexing
 * status per account, and the search itself (proxied to the indexer, which
 * owns the vectors and the embedding model key).
 */
class SemanticController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private AppSettings $settings,
		private SemanticPreferences $prefs,
		private AccountStore $accounts,
		private IndexerClient $indexer,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	/**
	 * Whether it is offered, whether it is on, and when on, what the indexer
	 * reports for each account (progress, or why it cannot work right now).
	 */
	#[NoAdminRequired]
	public function status(): JSONResponse {
		$userId = $this->userId();
		$out = [
			'available' => $this->settings->isSemanticAvailable(),
			'enabled' => $this->prefs->isEnabled($userId),
			'indexer' => null,
			'error' => null,
		];
		if ($out['available'] && $out['enabled']) {
			try {
				$out['indexer'] = $this->indexer->status($userId);
			} catch (NotConfiguredException|UpstreamException $e) {
				$out['error'] = $e->getMessage();
			}
		}
		return new JSONResponse($out);
	}

	#[NoAdminRequired]
	public function setEnabled(bool $enabled = false): JSONResponse {
		return $this->guarded(function () use ($enabled): JSONResponse {
			$userId = $this->userId();
			if (!$this->settings->isSemanticAvailable()) {
				throw new NotConfiguredException('Search by meaning is not set up on this server.');
			}
			if ($enabled) {
				if ($this->accounts->list($userId) === []) {
					throw new \InvalidArgumentException('Add a mailbox first.');
				}
				$this->prefs->setEnabled($userId, true);
				$this->indexer->sync($userId);
			} else {
				$this->prefs->setEnabled($userId, false);
				$this->indexer->forget($userId);
			}
			return $this->status();
		});
	}

	/**
	 * Mail ids ranked by meaning, in the given accounts of the user. The
	 * browser merges these with the mail servers' own full-text results.
	 *
	 * @param string $accounts comma-separated account ids
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function search(string $q = '', string $accounts = '', int $limit = 40): JSONResponse {
		return $this->guarded(function () use ($q, $accounts, $limit): JSONResponse {
			$userId = $this->userId();
			$q = trim($q);
			if (!$this->prefs->isEnabled($userId)) {
				throw new \InvalidArgumentException('Search by meaning is off.');
			}
			// Only the user's own accounts can be named; the indexer filters
			// by user as well, so a forged id finds nothing either way.
			$own = array_map(static fn ($a) => $a->id, $this->accounts->list($userId));
			$wanted = array_values(array_intersect(array_filter(explode(',', $accounts)), $own));
			if ($q === '' || $wanted === []) {
				return new JSONResponse(['results' => []]);
			}
			return new JSONResponse(['results' => $this->indexer->search($userId, $wanted, mb_substr($q, 0, 500), max(1, min($limit, 100)))]);
		});
	}

	/**
	 * Mail like one message, in the given accounts of the user.
	 *
	 * @param string $accounts comma-separated account ids
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function similar(string $account = '', string $emailId = '', string $accounts = '', int $limit = 30): JSONResponse {
		return $this->guarded(function () use ($account, $emailId, $accounts, $limit): JSONResponse {
			$userId = $this->userId();
			if (!$this->prefs->isEnabled($userId)) {
				throw new \InvalidArgumentException('Search by meaning is off.');
			}
			$own = array_map(static fn ($a) => $a->id, $this->accounts->list($userId));
			$wanted = array_values(array_intersect(array_filter(explode(',', $accounts)), $own));
			if (!in_array($account, $own, true) || $emailId === '' || $wanted === []) {
				return new JSONResponse(['results' => []]);
			}
			return new JSONResponse(['results' => $this->indexer->similar($userId, $wanted, $account, $emailId, max(1, min($limit, 100)))]);
		});
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
