<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\Exception\NotConfiguredException;
use OCA\Tidings\Exception\NotConnectedException;
use OCA\Tidings\Exception\UpstreamException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;

/**
 * One mapping from the app's exceptions to HTTP answers, shared by all API
 * controllers so the front end can rely on the same shape everywhere:
 * {"error": "<message for people>", "code": "<machine code>"}.
 *
 * 409 rather than 401 for "not connected": a 401 from a Nextcloud route
 * would look like the Nextcloud session itself had expired.
 */
trait ErrorResponses {
	abstract protected function logger(): LoggerInterface;

	/** @param callable():JSONResponse $action */
	protected function guarded(callable $action): JSONResponse {
		try {
			return $action();
		} catch (NotConnectedException $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'not_connected'], Http::STATUS_CONFLICT);
		} catch (NotConfiguredException $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'not_configured'], Http::STATUS_SERVICE_UNAVAILABLE);
		} catch (UpstreamException $e) {
			$this->logger()->warning('Upstream failure: ' . $e->getMessage(), ['app' => 'tidings']);
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'upstream'], Http::STATUS_BAD_GATEWAY);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'invalid'], Http::STATUS_BAD_REQUEST);
		} catch (\RuntimeException $e) {
			$this->logger()->error($e->getMessage(), ['app' => 'tidings', 'exception' => $e]);
			return new JSONResponse(['error' => $e->getMessage(), 'code' => 'failed'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}
}
