<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCA\Tidings\Exception\UpstreamException;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * The two places mail meets Nextcloud Files:
 *
 * 1. Attach from Nextcloud: the file is streamed from the user's storage
 *    straight into a JMAP blob on the mail server. Doing this server side
 *    keeps a large file from making a round trip through the browser.
 * 2. Share links (the Thunderbird "FileLink" idea): a file stays in
 *    Nextcloud and the mail carries a read-only public link to it.
 *
 * Nothing else of Files is exposed; the app is not a file manager.
 */
class FilesService {
	public function __construct(
		private IRootFolder $rootFolder,
		private IShareManager $shares,
		private IURLGenerator $urls,
		private IClientService $clientService,
		private IL10N $l10n,
	) {
	}

	/**
	 * Upload a file from the user's Nextcloud as a JMAP blob.
	 *
	 * @param array<string,mixed> $session the account's JMAP session, as the server gives it
	 * @return array{blobId:string, name:string, type:string, size:int}
	 */
	public function attach(string $userId, string $path, Access $access, array $session): array {
		$file = $this->file($userId, $path);
		$max = (int)($session['capabilities']['urn:ietf:params:jmap:core']['maxSizeUpload'] ?? 0);
		if ($max > 0 && $file->getSize() > $max) {
			throw new \InvalidArgumentException('The file is larger than the mail server accepts. Send it as a link instead.');
		}
		$accountId = JmapSessionService::mailAccountId($session);
		$uploadUrl = str_replace('{accountId}', rawurlencode($accountId), (string)($session['uploadUrl'] ?? ''));
		if ($uploadUrl === '') {
			throw new UpstreamException('The mail server session has no upload URL.');
		}
		$stream = $file->fopen('r');
		if ($stream === false) {
			throw new \RuntimeException('The file could not be read.');
		}
		$type = $file->getMimeType() ?: 'application/octet-stream';
		try {
			$response = $this->clientService->newClient()->post($uploadUrl, [
				'body' => $stream,
				'headers' => [
					'Authorization' => $access->authorization,
					'Content-Type' => $type,
				],
				'timeout' => 300,
				'http_errors' => false,
			]);
		} catch (\Throwable $e) {
			throw new UpstreamException('The mail server is not reachable: ' . $e->getMessage(), 0, $e);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
		$json = json_decode((string)$response->getBody(), true);
		if ($response->getStatusCode() >= 300 || !is_array($json) || !isset($json['blobId'])) {
			throw new UpstreamException(sprintf('The mail server refused the upload (HTTP %d).', $response->getStatusCode()));
		}
		return [
			'blobId' => (string)$json['blobId'],
			'name' => $file->getName(),
			'type' => (string)($json['type'] ?? $type),
			'size' => (int)($json['size'] ?? $file->getSize()),
		];
	}

	/**
	 * A read-only public link to a file. An existing plain link share of the
	 * same file by the same user is reused, so sending the same file twice
	 * does not pile up shares.
	 *
	 * @return array{url:string, name:string, size:int}
	 */
	public function shareLink(string $userId, string $path): array {
		$file = $this->file($userId, $path);
		$share = null;
		foreach ($this->shares->getSharesBy($userId, IShare::TYPE_LINK, $file, false, 20) as $existing) {
			if ($existing->getPassword() === null && ($existing->getPermissions() & Constants::PERMISSION_UPDATE) === 0) {
				$share = $existing;
				break;
			}
		}
		if ($share === null) {
			$share = $this->shares->newShare();
			$share->setNode($file)
				->setShareType(IShare::TYPE_LINK)
				->setPermissions(Constants::PERMISSION_READ)
				->setSharedBy($userId);
			try {
				$share = $this->shares->createShare($share);
			} catch (\Throwable $e) {
				// Typically an admin policy, such as enforced passwords.
				throw new \RuntimeException('Nextcloud would not create a share link: ' . $e->getMessage(), 0, $e);
			}
		}
		return [
			'url' => $this->urls->linkToRouteAbsolute('files_sharing.sharecontroller.showShare', ['token' => $share->getToken()]),
			'name' => $file->getName(),
			'size' => $file->getSize(),
		];
	}

	/**
	 * Where the browser should upload a local file that will go out as a
	 * link: a free name inside the "Mail attachments" folder.
	 *
	 * @return array{path:string}
	 */
	public function uploadTarget(string $userId, string $name): array {
		$name = self::cleanName($name);
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$folderName = $this->l10n->t('Mail attachments');
		if ($userFolder->nodeExists($folderName)) {
			$folder = $userFolder->get($folderName);
			if (!$folder instanceof Folder) {
				throw new \RuntimeException('"' . $folderName . '" exists but is not a folder.');
			}
		} else {
			$folder = $userFolder->newFolder($folderName);
		}
		return ['path' => '/' . $folderName . '/' . $folder->getNonExistingName($name)];
	}

	private function file(string $userId, string $path): File {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		try {
			$node = $userFolder->get($path);
		} catch (NotFoundException) {
			throw new \InvalidArgumentException('File not found.');
		}
		if (!$node instanceof File) {
			throw new \InvalidArgumentException('Only files can be attached.');
		}
		if (!$node->isReadable()) {
			throw new \InvalidArgumentException('The file cannot be read.');
		}
		return $node;
	}

	/** A single path segment: no slashes, no leading dots, not empty. */
	public static function cleanName(string $name): string {
		$name = trim(str_replace(['/', '\\', "\0"], '_', $name));
		$name = ltrim($name, '.');
		return $name === '' ? 'attachment' : mb_substr($name, 0, 200);
	}
}
