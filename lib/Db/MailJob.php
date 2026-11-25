<?php

declare(strict_types=1);

namespace OCA\Tidings\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One pending mail job.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getAccountId()
 * @method void setAccountId(string $accountId)
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method int getDue()
 * @method void setDue(int $due)
 * @method string getData()
 * @method void setData(string $data)
 * @method int getAttempts()
 * @method void setAttempts(int $attempts)
 * @method int getCreated()
 * @method void setCreated(int $created)
 */
class MailJob extends Entity {
	public const SNOOZE = 'snooze';
	public const REMIND = 'remind';
	public const SCHEDULED = 'scheduled';

	protected $userId;
	protected $accountId;
	protected $kind;
	protected $due;
	protected $data;
	protected $attempts;
	protected $created;

	public function __construct() {
		$this->addType('due', 'integer');
		$this->addType('attempts', 'integer');
		$this->addType('created', 'integer');
	}

	/** @return array<string,mixed> */
	public function payload(): array {
		$data = json_decode((string)$this->data, true);
		return is_array($data) ? $data : [];
	}

	/** @param array<string,mixed> $data */
	public function setPayload(array $data): void {
		$this->setData(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
	}

	/** @return array{id:int, kind:string, account:string, due:int, data:array<string,mixed>} */
	public function toArray(): array {
		return ['id' => (int)$this->id, 'kind' => (string)$this->kind, 'account' => (string)$this->accountId, 'due' => (int)$this->due, 'data' => $this->payload()];
	}
}
