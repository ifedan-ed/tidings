<?php

declare(strict_types=1);

namespace OCA\Tidings\Search;

use OCA\Tidings\AppInfo\Application;
use OCP\IDateTimeFormatter;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * "Mail" in Nextcloud's top search bar. Each result opens the
 * conversation in Tidings.
 */
class MailSearchProvider implements IProvider {
	public function __construct(
		private MailSearch $search,
		private IURLGenerator $urls,
		private IDateTimeFormatter $dates,
	) {
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'Mail';
	}

	public function getOrder(string $route, array $routeParameters): ?int {
		// First inside Tidings, after files and talk elsewhere.
		return str_starts_with($route, Application::APP_ID . '.') ? -1 : 25;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$limit = max(1, min($query->getLimit(), 50));
		$offset = max(0, (int)$query->getCursor());
		$rows = $this->search->search($user->getUID(), $query->getTerm(), $limit, $offset);
		$entries = array_map(fn (array $r) => new SearchResultEntry(
			'',
			$r['subject'] !== '' ? $r['subject'] : '(no subject)',
			self::subline($r['fromName'] !== '' ? $r['fromName'] : $r['fromEmail'], $this->when($r['receivedAt']), $r['meaning']),
			$this->urls->linkToRouteAbsolute('tidings.page.index') . '?open=' . rawurlencode($r['account'] . ':' . $r['emailId']),
			'icon-mail',
		), $rows);
		return count($entries) === $limit
			? SearchResult::paginated($this->getName(), $entries, $offset + $limit)
			: SearchResult::complete($this->getName(), $entries);
	}

	/** "Ngozi Eze · 3 Dec 2026", marked when found by meaning only. */
	public static function subline(string $from, string $when, bool $meaning): string {
		return implode(' · ', array_filter([$from, $when, $meaning ? 'by meaning' : '']));
	}

	private function when(string $iso): string {
		$t = strtotime($iso);
		return $t ? $this->dates->formatDate($t, 'medium') : '';
	}
}
