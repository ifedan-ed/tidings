<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Exception\NotConfiguredException;
use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;
use OCA\Tidings\Service\JmapProxy;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The JMAP proxy for password and token accounts (see JmapProxy). The
 * browser's JMAP client points its API, upload and download URLs here for
 * those accounts; the routes need the Nextcloud session and its CSRF token
 * like every other app route.
 */
class ProxyController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private JmapProxy $proxy,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	#[NoAdminRequired]
	public function api(string $accountId): Response {
		return $this->passThrough(function () use ($accountId): Response {
			$body = (string)file_get_contents('php://input', false, null, 0, JmapProxy::MAX_API_BODY + 1);
			$result = $this->proxy->api($this->userId(), $accountId, $body);
			return $this->jsonBody($result);
		});
	}

	#[NoAdminRequired]
	public function upload(string $accountId, string $jmapAccount = ''): Response {
		return $this->passThrough(function () use ($accountId, $jmapAccount): Response {
			$input = fopen('php://input', 'rb');
			try {
				$result = $this->proxy->upload($this->userId(), $accountId, $jmapAccount, $input, (string)$this->request->getHeader('Content-Type'));
			} finally {
				if (is_resource($input)) {
					fclose($input);
				}
			}
			return $this->jsonBody($result);
		});
	}

	#[NoAdminRequired]
	public function download(string $accountId, string $jmapAccount = '', string $blobId = '', string $name = '', string $type = ''): Response {
		return $this->passThrough(function () use ($accountId, $jmapAccount, $blobId, $name, $type): Response {
			$upstream = $this->proxy->download($this->userId(), $accountId, $jmapAccount, $blobId, $name, $type);
			$body = $upstream->getBody();
			if ($upstream->getStatusCode() !== 200 || !is_resource($body)) {
				return new JSONResponse(['error' => sprintf('Download failed (HTTP %d).', $upstream->getStatusCode())], Http::STATUS_BAD_GATEWAY);
			}
			$response = new StreamResponse($body);
			$response->addHeader('Content-Type', $upstream->getHeader('Content-Type') ?: 'application/octet-stream');
			$length = $upstream->getHeader('Content-Length');
			if ($length !== '') {
				$response->addHeader('Content-Length', $length);
			}
			// The browser turns this into an object URL; it is never
			// rendered as a page of this origin.
			$response->addHeader('Content-Disposition', 'attachment');
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			return $response;
		});
	}

	/**
	 * The mail server's answer goes back as is (JMAP errors included), so the
	 * browser handles a proxied account exactly like a direct one. A 401
	 * from upstream is mapped to the app's "sign in again" answer, because
	 * a 401 here would look like the Nextcloud session had ended.
	 *
	 * @param array{status:int, body:string} $result
	 */
	private function jsonBody(array $result): Response {
		if ($result['status'] === 401 || $result['status'] === 403) {
			return new JSONResponse(['error' => 'The mail server refused the sign-in.', 'code' => 'not_connected'], Http::STATUS_CONFLICT);
		}
		$response = new DataDisplayResponse($result['body'], $result['status'] >= 500 ? Http::STATUS_BAD_GATEWAY : $result['status']);
		$response->addHeader('Content-Type', 'application/json');
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	/** @param callable():Response $action */
	private function passThrough(callable $action): Response {
		try {
			return $action();
		} catch (NotConnectedException $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'not_connected'], Http::STATUS_CONFLICT);
		} catch (NotConfiguredException|UpstreamException $e) {
			$this->logger->warning('Proxy failure: ' . $e->getMessage(), ['app' => 'tidings']);
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'upstream'], Http::STATUS_BAD_GATEWAY);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'invalid'], Http::STATUS_BAD_REQUEST);
		}
	}

	private function userId(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
