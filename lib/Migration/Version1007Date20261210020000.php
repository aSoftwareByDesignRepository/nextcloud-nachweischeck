<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Eighth schema step — planning lifecycle Slice 3 (FM-09 partner portal):
 *  - nw_psess: portal session (hashed bearer token, sliding + absolute expiry).
 *  - nw_otp: partner login OTP/magic codes (hashed, attempt-counted, TTL).
 *
 * No plaintext tokens/codes stored. Inline literals only.
 */

namespace OCA\NachweisCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1007Date20261210020000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('nw_psess')) {
			$t = $schema->createTable('nw_psess');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('token_hash', 'string', ['length' => 64, 'notnull' => true]);
			$t->addColumn('partner_id', 'bigint', ['notnull' => true]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('expires_at', 'datetime', ['notnull' => true]);
			$t->addColumn('abs_expires_at', 'datetime', ['notnull' => true]);
			$t->addColumn('last_seen_at', 'datetime', ['notnull' => true]);
			$t->addColumn('ua_short', 'string', ['length' => 190, 'notnull' => false]);
			$t->addColumn('revoked_at', 'datetime', ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'nw_psess_pk');
			$t->addUniqueIndex(['token_hash'], 'nw_psess_tok_uidx');
			$t->addIndex(['partner_id'], 'nw_psess_partner_idx');
			$t->addIndex(['expires_at'], 'nw_psess_exp_idx');
		}

		if (!$schema->hasTable('nw_otp')) {
			$t = $schema->createTable('nw_otp');
			$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('email', 'string', ['length' => 254, 'notnull' => true]);
			$t->addColumn('purpose', 'string', ['length' => 32, 'notnull' => true]);
			$t->addColumn('code_hash', 'string', ['length' => 64, 'notnull' => true]);
			$t->addColumn('magic_hash', 'string', ['length' => 64, 'notnull' => false]);
			$t->addColumn('attempts', 'integer', ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', 'datetime', ['notnull' => true]);
			$t->addColumn('expires_at', 'datetime', ['notnull' => true]);
			$t->addColumn('used_at', 'datetime', ['notnull' => false]);
			$t->addColumn('ip_hash', 'string', ['length' => 64, 'notnull' => false]);
			$t->setPrimaryKey(['id'], 'nw_otp_pk');
			$t->addIndex(['email', 'purpose', 'used_at'], 'nw_otp_email_purpose_idx');
			$t->addIndex(['magic_hash'], 'nw_otp_magic_idx');
			$t->addIndex(['created_at'], 'nw_otp_created_idx');
		}

		return $schema;
	}
}
