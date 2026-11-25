<?php

declare(strict_types=1);

namespace OCA\Tidings\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Mail jobs that must run while no browser is open: snoozed mail coming
 * back, "remind me if no reply" checks, and moving a scheduled message to
 * Sent once the mail server has sent it.
 */
class Version000500Date20261123000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('tidings_jobs')) {
			return null;
		}
		$table = $schema->createTable('tidings_jobs');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('account_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
		$table->addColumn('due', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('data', Types::TEXT, ['notnull' => true]);
		$table->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
		$table->addColumn('created', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['due'], 'tidings_jobs_due');
		$table->addIndex(['user_id', 'account_id'], 'tidings_jobs_user');
		return $schema;
	}
}
