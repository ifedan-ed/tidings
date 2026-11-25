<?php

declare(strict_types=1);

namespace OCA\Tidings\Exception;

/**
 * A service the app depends on (mail server, indexer) failed or answered with
 * an error. The message is safe to show to the user.
 */
class UpstreamException extends \RuntimeException {
}
