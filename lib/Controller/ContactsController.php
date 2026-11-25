<?php

declare(strict_types=1);

namespace OCA\Tidings\Controller;

use OCA\Tidings\AppInfo\Application;
use OCA\Tidings\Service\ContactsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Recipient autocomplete and "save sender", backed by Nextcloud Contacts. */
class ContactsController extends Controller {
	use ErrorResponses;

	public function __construct(
		IRequest $request,
		private ContactsService $contacts,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function logger(): LoggerInterface {
		return $this->logger;
	}

	#[NoAdminRequired]
	public function search(string $q = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['contacts' => $this->contacts->search($q)]));
	}

	/** @param string $emails comma-separated addresses */
	#[NoAdminRequired]
	public function lookup(string $emails = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['known' => $this->contacts->lookup(explode(',', $emails))]));
	}

	/** Add or update a contact with details the user confirmed (from a signature). */
	#[NoAdminRequired]
	public function upsert(string $name = '', string $email = '', string $phone = '', string $org = '', string $title = '', string $address = '', string $url = ''): JSONResponse {
		// Spelled out: compact() inside an arrow function sees none of these
		// (arrow functions only capture variables named in their code).
		$details = ['phone' => $phone, 'org' => $org, 'title' => $title, 'address' => $address, 'url' => $url];
		return $this->guarded(fn () => new JSONResponse(['contact' => $this->contacts->upsert($name, $email, $details)]));
	}

	#[NoAdminRequired]
	public function create(string $name = '', string $email = ''): JSONResponse {
		return $this->guarded(fn () => new JSONResponse(['contact' => $this->contacts->create($name, $email)], 201));
	}
}
