<?php

declare(strict_types=1);

namespace OCA\Tidings\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<MailJob> */
class MailJobMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tidings_jobs', MailJob::class);
	}

	/** @return list<MailJob> jobs due by $now, oldest first */
	public function due(int $now, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->lte('due', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('due', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** @return list<MailJob> */
	public function forAccount(string $userId, string $accountId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)))
			->orderBy('due', 'ASC');
		return $this->findEntities($qb);
	}

	public function forUser(string $userId, int $id): ?MailJob {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** Jobs of an account that was removed. */
	public function deleteForAccount(string $userId, string $accountId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('account_id', $qb->createNamedParameter($accountId)))
			->executeStatement();
	}
}
