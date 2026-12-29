<?php

declare(strict_types=1);

namespace OCA\Epistola\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The lease of each connection (ADR 0012): one row per connection, saying who
 * collects now and until when. It holds nothing about documents.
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
		$table->addColumn('holder', Types::STRING, ['notnull' => false, 'length' => 32]);
		$table->addColumn('held_until', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['connection_id']);
		return $schema;
	}
}
