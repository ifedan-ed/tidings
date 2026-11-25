<?php

declare(strict_types=1);

namespace OCA\Tidings\Exception;

/**
 * The user has no usable mail server grant: never connected, revoked, or the
 * refresh token expired. The UI answers this by showing the connect screen.
 */
class NotConnectedException extends \RuntimeException {
}
