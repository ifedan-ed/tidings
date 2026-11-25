<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\AppSettings;
use OCA\Tidings\Service\JmapSessionService;
use OCA\Tidings\Service\SemanticPreferences;
use OCA\Tidings\Service\TokenProvider;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The two endpoints the indexing service calls. They are public routes
 * (the indexer has no Nextcloud login) protected by the shared secret, with
 * brute-force throttling on a wrong secret.
 *
 * Nextcloud stays the only holder of refresh tokens and passwords: the
 * indexer asks here for an Authorization header whenever it needs one and
 * keeps it only in memory.
 */
class IndexerController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private AppSettings $settings,
		private SemanticPreferences $prefs,
		private TokenProvider $tokens,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	/** Every mailbox to index: one entry per account of each user who switched it on. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'tidings_indexer')]
	public function mailboxes(): JSONResponse {
		if (!$this->authorised()) {
			return $this->denied();
		}
		return new JSONResponse(['mailboxes' => $this->prefs->indexedMailboxes()]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'tidings_indexer')]
	public function token(string $user = '', string $account = ''): JSONResponse {
		if (!$this->authorised()) {
			return $this->denied();
		}
		return $this->guarded(function () use ($user, $account): JSONResponse {
			// Never hand out access for a user who has not switched
			// indexing on, even to a caller holding the secret.
			if (!$this->prefs->isEnabled($user)) {
				return new JSONResponse(['error' => 'Indexing is off for this user.', 'code' => 'not_enabled'], Http::STATUS_FORBIDDEN);
			}
			$access = $this->tokens->access($user, $account);
			return new JSONResponse([
				'authorization' => $access->authorization,
				'expiresAt' => $access->expiresAt,
				'sessionUrl' => JmapSessionService::sessionUrl($access->account->server),
			]);
		});
	}

	private function authorised(): bool {
		$secret = $this->settings->getIndexerSecret();
		$header = $this->request->getHeader('Authorization');
		return $secret !== '' && str_starts_with($header, 'Bearer ') && hash_equals($secret, substr($header, 7));
	}

	private function denied(): JSONResponse {
		$response = new JSONResponse(['error' => 'Unauthorised'], Http::STATUS_UNAUTHORIZED);
		$response->throttle(['action' => 'tidings_indexer']);
		return $response;
	}
}
