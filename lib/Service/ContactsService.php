<?php

declare(strict_types=1);

namespace OCA\Tidings\Service;

use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\IAddressBook;

/**
 * The user's Nextcloud Contacts, used for recipient autocomplete and for
 * saving senders. There is deliberately no contact store of our own.
 *
 * Results from the system address book (every user of this Nextcloud) are
 * left out: whether users may discover each other is governed by sharing
 * settings that belong to Nextcloud, and mail recipients are the user's own
 * contacts.
 */
class ContactsService {
	private const LIMIT = 20;

	public function __construct(
		private IManager $contacts,
	) {
	}

	public function isAvailable(): bool {
		return $this->contacts->isEnabled();
	}

	/**
	 * One entry per (contact, address) pair that matches the term.
	 *
	 * @return list<array{name:string, email:string}>
	 */
	public function search(string $term): array {
		$term = trim($term);
		if ($term === '' || !$this->isAvailable()) {
			return [];
		}
		$rows = $this->contacts->search($term, ['FN', 'EMAIL', 'NICKNAME', 'ORG'], ['limit' => self::LIMIT, 'enumeration' => false]);
		$out = [];
		$seen = [];
		foreach ($rows as $row) {
			if (!empty($row['isLocalSystemBook'])) {
				continue;
			}
			$name = is_string($row['FN'] ?? null) ? trim($row['FN']) : '';
			foreach (self::emailsOf($row) as $email) {
				$key = strtolower($email);
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$out[] = ['name' => $name === $email ? '' : $name, 'email' => $email];
			}
		}
		// Exact and prefix matches first, then by name, so typing "ann"
		// puts "Ann Smith" above "Joanna".
		$needle = strtolower($term);
		usort($out, static function (array $a, array $b) use ($needle): int {
			return self::rank($a, $needle) <=> self::rank($b, $needle)
				?: strcasecmp($a['name'] ?: $a['email'], $b['name'] ?: $b['email']);
		});
		return array_slice($out, 0, self::LIMIT);
	}

	/**
	 * Which of the given addresses are already in the user's contacts.
	 *
	 * @param list<string> $emails
	 * @return array<string,bool> lower-cased address => known
	 */
	public function lookup(array $emails): array {
		$result = [];
		foreach (array_slice($emails, 0, 50) as $email) {
			$email = strtolower(trim($email));
			if ($email === '' || isset($result[$email])) {
				continue;
			}
			$result[$email] = false;
			if (!$this->isAvailable()) {
				continue;
			}
			$rows = $this->contacts->search($email, ['EMAIL'], ['strict_search' => true, 'limit' => 5, 'enumeration' => false]);
			foreach ($rows as $row) {
				if (empty($row['isLocalSystemBook']) && in_array($email, array_map('strtolower', self::emailsOf($row)), true)) {
					$result[$email] = true;
					break;
				}
			}
		}
		return $result;
	}

	/**
	 * Save a new contact in the user's own address book.
	 *
	 * @return array{name:string, email:string}
	 */
	public function create(string $name, string $email): array {
		$email = trim($email);
		$name = trim($name);
		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			throw new \InvalidArgumentException('That is not a valid email address.');
		}
		$book = $this->writableAddressBook();
		if ($book === null) {
			throw new \RuntimeException('No address book to save to.');
		}
		$this->contacts->createOrUpdate([
			'FN' => $name !== '' ? $name : $email,
			'EMAIL' => [['type' => 'HOME', 'value' => $email]],
		], $book->getKey());
		return ['name' => $name, 'email' => $email];
	}

	/**
	 * The address book new contacts go to: the user's own default book
	 * ("contacts") if writable, else the first other own writable book.
	 */
	/**
	 * Add a contact with details from a signature, or fill in the contact
	 * that already has this address. Existing values are kept unless the
	 * user changed them in the dialog; a new phone number is added next to
	 * the old ones rather than replacing them.
	 *
	 * @param array{phone?:string, org?:string, title?:string, address?:string, url?:string} $details
	 * @return array{result:string, name:string, email:string}
	 */
	public function upsert(string $name, string $email, array $details): array {
		$email = trim($email);
		$name = trim($name);
		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			throw new \InvalidArgumentException('That is not a valid email address.');
		}
		$clean = static fn (?string $v) => trim(preg_replace('/\s+/', ' ', (string)$v) ?? '');
		$phone = $clean($details['phone'] ?? '');
		$org = $clean($details['org'] ?? '');
		$title = $clean($details['title'] ?? '');
		$address = $clean($details['address'] ?? '');
		$url = $clean($details['url'] ?? '');
		[$book, $card] = $this->findCard($email);
		$book ??= $this->writableAddressBook();
		if ($book === null) {
			throw new \RuntimeException('No address book to save to.');
		}
		$props = $card !== null ? ['URI' => $card['URI']] : ['EMAIL' => [['type' => 'WORK', 'value' => $email]]];
		$props['FN'] = $name !== '' ? $name : ($card['FN'] ?? $email);
		if ($phone !== '') {
			$phones = self::values($card['TEL'] ?? []);
			$digits = static fn (string $v) => preg_replace('/\D/', '', $v);
			if (!in_array($digits($phone), array_map($digits, $phones), true)) {
				$phones[] = $phone;
			}
			$props['TEL'] = array_map(static fn ($v) => ['type' => 'WORK', 'value' => $v], $phones);
		}
		if ($org !== '') {
			$props['ORG'] = $org;
		}
		if ($title !== '') {
			$props['TITLE'] = $title;
		}
		if ($address !== '') {
			// One free-text line in the street field: the signature does not
			// say which part is the city or the postcode.
			$props['ADR'] = [['type' => 'WORK', 'value' => ';;' . str_replace(';', ',', $address) . ';;;;']];
		}
		if ($url !== '') {
			$props['URL'] = preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
		}
		$this->contacts->createOrUpdate($props, $book->getKey());
		return ['result' => $card !== null ? 'updated' : 'created', 'name' => (string)$props['FN'], 'email' => $email];
	}

	/**
	 * The writable address book and card that hold this address.
	 *
	 * @return array{0:?IAddressBook, 1:?array<string,mixed>}
	 */
	private function findCard(string $email): array {
		foreach ($this->contacts->getUserAddressBooks() as $book) {
			if ($book->isSystemAddressBook() || $book->isShared() || ($book->getPermissions() & Constants::PERMISSION_UPDATE) === 0) {
				continue;
			}
			foreach ($book->search($email, ['EMAIL'], ['strict_search' => true, 'limit' => 5]) as $row) {
				if (in_array(strtolower($email), array_map('strtolower', self::emailsOf($row)), true) && isset($row['URI'])) {
					return [$book, $row];
				}
			}
		}
		return [null, null];
	}

	/** @return list<string> */
	private static function values(mixed $raw): array {
		$raw = is_array($raw) ? $raw : [$raw];
		$out = [];
		foreach ($raw as $entry) {
			$value = is_array($entry) ? ($entry['value'] ?? '') : $entry;
			if (is_string($value) && trim($value) !== '') {
				$out[] = trim($value);
			}
		}
		return $out;
	}

	private function writableAddressBook(): ?IAddressBook {
		$candidates = [];
		foreach ($this->contacts->getUserAddressBooks() as $book) {
			if ($book->isSystemAddressBook() || $book->isShared()) {
				continue;
			}
			if (($book->getPermissions() & Constants::PERMISSION_CREATE) === 0) {
				continue;
			}
			if ($book->getUri() === 'contacts') {
				return $book;
			}
			$candidates[] = $book;
		}
		return $candidates[0] ?? null;
	}

	/** @return list<string> */
	private static function emailsOf(array $row): array {
		$raw = $row['EMAIL'] ?? [];
		$raw = is_array($raw) ? $raw : [$raw];
		$emails = [];
		foreach ($raw as $entry) {
			$value = is_array($entry) ? ($entry['value'] ?? '') : $entry;
			if (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
				$emails[] = $value;
			}
		}
		return $emails;
	}

	/** 0 exact, 1 prefix of name or address, 2 anything else. */
	private static function rank(array $entry, string $needle): int {
		$name = strtolower($entry['name']);
		$email = strtolower($entry['email']);
		if ($email === $needle || $name === $needle) {
			return 0;
		}
		if (str_starts_with($email, $needle) || str_starts_with($name, $needle)) {
			return 1;
		}
		return 2;
	}
}
