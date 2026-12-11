<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Seventh schema step — planning lifecycle Slice 2 (FM-05/06/07/08):
 *  - nw_apstep: work steps under a work package (soft-gate readiness).
 *  - nw_partner: external partner directory rows (portal auth is Slice 3;
 *    the rows + state machine land now because FM-06/FM-08 need them).
 *  - nw_outbox: queued outbound mail (idempotency UNIQUE, encrypted
 *    recipient + to_hash, backoff state carried on the row).
 *  - nw_project: report_cadence/report_interval_days (FM-07).
 *  - nw_project_member: mail_remind opt-out (FM-08, default on).
 */

namespace OCA\NachweisCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1006Date20261210010000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('nw_apstep')) {
			$t = $schema->createTable('nw_apstep');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('ap_id', 'bigint', ['notnull' => true]);
			$t->addColumn('title', 'string', ['length' => 190, 'notnull' => true]);
			$t->addColumn('text', 'text', ['notnull' => false]);
			$t->addColumn('sort', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('done', 'boolean', ['notnull' => false, 'default' => false]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('updated_at', 'datetime', ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'nw_apstep_pk');
			$t->addIndex(['ap_id', 'sort'], 'nw_apstep_ap_sort_idx');
		}

		if (!$schema->hasTable('nw_partner')) {
			$t = $schema->createTable('nw_partner');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('project_id', 'bigint', ['notnull' => true]);
			$t->addColumn('email', 'string', ['length' => 254, 'notnull' => true]);
			$t->addColumn('display_name', 'string', ['length' => 190, 'notnull' => false]);
			$t->addColumn('org_name', 'string', ['length' => 190, 'notnull' => false]);
			$t->addColumn('state', 'string', ['length' => 16, 'notnull' => true, 'default' => 'invited']);
			$t->addColumn('locale', 'string', ['length' => 8, 'notnull' => true, 'default' => 'de']);
			$t->addColumn('mail_remind', 'boolean', ['notnull' => false, 'default' => true]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('last_login_at', 'datetime', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'nw_partner_pk');
			$t->addUniqueIndex(['project_id', 'email'], 'nw_partner_proj_email_uidx');
			$t->addIndex(['project_id', 'state'], 'nw_partner_proj_state_idx');
		}

		if (!$schema->hasTable('nw_outbox')) {
			$t = $schema->createTable('nw_outbox');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('idem_key', 'string', ['length' => 191, 'notnull' => true]);
			$t->addColumn('kind', 'string', ['length' => 32, 'notnull' => true]);
			$t->addColumn('project_id', 'bigint', ['notnull' => false]);
			$t->addColumn('to_hash', 'string', ['length' => 64, 'notnull' => true]);
			$t->addColumn('to_enc', 'text', ['notnull' => false]);
			$t->addColumn('locale', 'string', ['length' => 8, 'notnull' => true, 'default' => 'de']);
			$t->addColumn('params_json', 'text', ['notnull' => false]);
			$t->addColumn('discard', 'boolean', ['notnull' => false, 'default' => false]);
			$t->addColumn('state', 'string', ['length' => 16, 'notnull' => true, 'default' => 'pending']);
			$t->addColumn('tries', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('next_try_at', 'datetime', ['notnull' => true]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('sent_at', 'datetime', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'nw_outbox_pk');
			$t->addUniqueIndex(['idem_key'], 'nw_outbox_idem_uidx');
			$t->addIndex(['state', 'next_try_at'], 'nw_outbox_due_idx');
			$t->addIndex(['project_id', 'created_at'], 'nw_outbox_proj_idx');
		}

		if ($schema->hasTable('nw_project')) {
			$t = $schema->getTable('nw_project');
			if (!$t->hasColumn('report_cadence')) {
				$t->addColumn('report_cadence', 'string', ['length' => 16, 'notnull' => false]);
			}
			if (!$t->hasColumn('report_interval_days')) {
				$t->addColumn('report_interval_days', 'integer', ['notnull' => false]);
			}
		}

		if ($schema->hasTable('nw_project_member')) {
			$t = $schema->getTable('nw_project_member');
			if (!$t->hasColumn('mail_remind')) {
				$t->addColumn('mail_remind', 'boolean', ['notnull' => false, 'default' => true]);
			}
		}

		return $schema;
	}
}
