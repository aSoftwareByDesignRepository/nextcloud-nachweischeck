<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Sixth schema step — planning lifecycle Slice 1 (FM-03/FM-04):
 *  - nw_pdesc: one Antragstext row per project (Ausgangslage/Ziele/
 *    Inhalt/Mehrwert, last-writer-wins, length-gated in the service).
 *  - nw_pdoc: typed project documents linking Files nodes by file_id
 *    (never copies); source/needs_review keep partner input behind the
 *    lead review gate whenever the portal slice (FM-09) starts writing.
 */

namespace OCA\NachweisCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1005Date20261210000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('nw_pdesc')) {
			$t = $schema->createTable('nw_pdesc');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('project_id', 'bigint', ['notnull' => true]);
			$t->addColumn('ausgangslage', 'text', ['notnull' => false]);
			$t->addColumn('ziele', 'text', ['notnull' => false]);
			$t->addColumn('inhalt', 'text', ['notnull' => false]);
			$t->addColumn('mehrwert', 'text', ['notnull' => false]);
			$t->addColumn('updated_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'nw_pdesc_pk');
			$t->addUniqueIndex(['project_id'], 'nw_pdesc_p_uidx');
		}

		if (!$schema->hasTable('nw_pdoc')) {
			$t = $schema->createTable('nw_pdoc');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('project_id', 'bigint', ['notnull' => true]);
			$t->addColumn('kind', 'string', ['length' => 32, 'notnull' => true]);
			$t->addColumn('file_id', 'bigint', ['notnull' => true]);
			$t->addColumn('label', 'string', ['length' => 200, 'notnull' => false]);
			$t->addColumn('source', 'string', ['length' => 16, 'notnull' => true, 'default' => 'internal']);
			$t->addColumn('needs_review', 'boolean', ['notnull' => false, 'default' => false]);
			$t->addColumn('uploaded_by', 'string', ['length' => 64, 'notnull' => true]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'nw_pdoc_pk');
			$t->addIndex(['project_id', 'kind'], 'nw_pdoc_proj_kind_idx');
			$t->addIndex(['file_id'], 'nw_pdoc_file_idx');
		}

		return $schema;
	}
}
