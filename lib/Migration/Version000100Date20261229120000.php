<?php

declare(strict_types=1);

namespace OCA\Epistola\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The leases (ADR 0012, 0013): a row per connection and server, saying who
 * collects for it now and until when, and where it stands in Epistola's feed.
 * It names no document, user or folder.
 */
final class Version000100Date20261229120000 extends SimpleMigrationStep {
	/** @param \Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('epistola_leases')) {
			return null;
		}
		$table = $schema->createTable('epistola_leases');
		$table->addColumn('connection_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('node_id', Types::STRING, ['notnull' => true, 'length' => 100]);
		$table->addColumn('holder', Types::STRING, ['notnull' => false, 'length' => 32]);
		$table->addColumn('held_until', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('seen_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('partitions', Types::TEXT, ['notnull' => false]);
		$table->addColumn('backlog', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['connection_id', 'node_id']);
		return $schema;
	}
}
