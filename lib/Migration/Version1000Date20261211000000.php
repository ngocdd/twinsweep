<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Duplicate Finder Plus contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DupFinderPlus\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261211000000 extends SimpleMigrationStep {
	/**
	 * @param array<string, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('dupfinder_files')) {
			$table = $schema->createTable('dupfinder_files');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
			$table->addColumn('storage_id', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('path', Types::TEXT, ['notnull' => false]);
			$table->addColumn('name', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => null]);
			$table->addColumn('mime', Types::STRING, ['notnull' => false, 'length' => 255, 'default' => null]);
			$table->addColumn('size', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('mtime', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('hash_exact', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
			$table->addColumn('hash_image', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => null]);
			$table->addColumn('hash_doc', Types::STRING, ['notnull' => false, 'length' => 32, 'default' => null]);
			$table->addColumn('hash_archive', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
			$table->addColumn('hash_media', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
			$table->addColumn('meta', Types::TEXT, ['notnull' => false]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'pending']);
			$table->addColumn('error', Types::TEXT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['file_id'], 'df_files_file_id');
			$table->addIndex(['status'], 'df_files_status');
			$table->addIndex(['user_id'], 'df_files_user');
			$table->addIndex(['hash_exact'], 'df_files_hexact');
			$table->addIndex(['hash_image'], 'df_files_himage');
			$table->addIndex(['hash_doc'], 'df_files_hdoc');
			$table->addIndex(['hash_archive'], 'df_files_harchive');
			$table->addIndex(['hash_media'], 'df_files_hmedia');
			$table->addIndex(['size'], 'df_files_size');
		}

		if (!$schema->hasTable('dupfinder_groups')) {
			$table = $schema->createTable('dupfinder_groups');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('signature', Types::STRING, ['notnull' => true, 'length' => 96]);
			$table->addColumn('member_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('total_size', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('wasted_size', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('keeper_file_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'open']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['type', 'signature'], 'df_groups_type_sig');
			$table->addIndex(['type'], 'df_groups_type');
			$table->addIndex(['status'], 'df_groups_status');
		}

		if (!$schema->hasTable('dupfinder_members')) {
			$table = $schema->createTable('dupfinder_members');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('group_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'length' => 20]);
			$table->addColumn('distance', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('is_keeper', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['group_id', 'file_id'], 'df_members_group_file');
			$table->addIndex(['file_id'], 'df_members_file');
		}

		if (!$schema->hasTable('dupfinder_scans')) {
			$table = $schema->createTable('dupfinder_scans');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('scope', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'all']);
			$table->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'queued']);
			$table->addColumn('options', Types::TEXT, ['notnull' => false]);
			$table->addColumn('cursor', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('total_files', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('processed_files', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('hashed_files', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('error_files', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('group_count', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('reclaimable', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('message', Types::TEXT, ['notnull' => false]);
			$table->addColumn('started_at', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('finished_at', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['status'], 'df_scans_status');
		}

		if (!$schema->hasTable('dupfinder_audit')) {
			$table = $schema->createTable('dupfinder_audit');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('group_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('keeper_file_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('actor', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => 'system']);
			$table->addColumn('details', Types::TEXT, ['notnull' => false]);
			$table->addColumn('prev_hash', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$table->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['created_at'], 'df_audit_created');
		}

		if (!$schema->hasTable('dupfinder_dismissed')) {
			$table = $schema->createTable('dupfinder_dismissed');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('signature', Types::STRING, ['notnull' => true, 'length' => 96]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'length' => 20, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['signature'], 'df_dismissed_sig');
		}

		return $schema;
	}
}
