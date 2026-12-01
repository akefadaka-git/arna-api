<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_file_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('file_id');
            $table->unsignedInteger('file_version');
            $table->string('storage_disk', 64);
            $table->string('storage_path', 512);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size');
            $table->foreignId('captured_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('captured_at');
            $table->unique(['tenant_id', 'id'], 'doc_file_version_tenant_id_unique');
            $table->unique(['tenant_id', 'id', 'file_id', 'file_version'], 'doc_file_version_identity_unique');
            $table->unique(['tenant_id', 'file_id', 'file_version'], 'doc_file_version_source_unique');
            $table->unique(['storage_disk', 'storage_path'], 'doc_file_version_path_unique');
            $table->foreign(['tenant_id', 'file_id'], 'doc_file_version_file_tenant_fk')
                ->references(['tenant_id', 'id'])->on('files')->restrictOnDelete();
        });

        Schema::create('document_signing_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('key_id', 100);
            $table->foreignId('signer_user_id')->constrained('users')->restrictOnDelete();
            $table->string('algorithm', 16)->default('Ed25519');
            $table->string('public_key_base64', 128);
            $table->foreignId('trusted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('trust_reference', 255);
            $table->timestamp('trusted_at');
            $table->timestamp('valid_until')->nullable();
            $table->unique(['tenant_id', 'id'], 'doc_signing_key_tenant_id_unique');
            $table->unique(['tenant_id', 'key_id'], 'doc_signing_key_tenant_key_unique');
            $table->index(['tenant_id', 'signer_user_id', 'algorithm'], 'doc_signing_key_signer_idx');
        });

        Schema::create('document_signing_key_revocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('signing_key_id');
            $table->foreignId('revoked_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500);
            $table->timestamp('revoked_at');
            $table->unique(['tenant_id', 'signing_key_id'], 'doc_signing_key_revocation_unique');
            $table->foreign(['tenant_id', 'signing_key_id'], 'doc_signing_key_revocation_fk')
                ->references(['tenant_id', 'id'])->on('document_signing_keys')->restrictOnDelete();
        });

        Schema::create('document_signature_evidence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('workflow_id');
            $table->unsignedBigInteger('signing_key_id');
            $table->foreignId('signer_user_id')->constrained('users')->restrictOnDelete();
            $table->string('algorithm', 16)->default('Ed25519');
            $table->text('signature_base64');
            $table->char('payload_sha256', 64);
            $table->timestamp('signed_at');
            $table->timestamp('verified_at');
            $table->unique(['tenant_id', 'id'], 'doc_signature_tenant_id_unique');
            $table->unique(['tenant_id', 'workflow_id'], 'doc_signature_workflow_unique');
            $table->foreign(['tenant_id', 'workflow_id'], 'doc_signature_workflow_fk')
                ->references(['tenant_id', 'id'])->on('document_workflow_aggregates')->restrictOnDelete();
            $table->foreign(['tenant_id', 'signing_key_id'], 'doc_signature_key_fk')
                ->references(['tenant_id', 'id'])->on('document_signing_keys')->restrictOnDelete();
        });

        Schema::table('document_workflow_aggregates', function (Blueprint $table): void {
            $table->unsignedBigInteger('submitted_file_evidence_id')->nullable();
            $table->foreign(['tenant_id', 'submitted_file_evidence_id', 'submitted_file_id', 'submitted_file_version'], 'doc_workflow_file_evidence_fk')
                ->references(['tenant_id', 'id', 'file_id', 'file_version'])->on('document_file_versions')->restrictOnDelete();
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->unsignedBigInteger('immutable_file_version_id')->nullable();
            $table->unsignedBigInteger('signature_evidence_id')->nullable();
            $table->foreign(['tenant_id', 'immutable_file_version_id', 'file_id', 'file_version'], 'documents_immutable_file_version_fk')
                ->references(['tenant_id', 'id', 'file_id', 'file_version'])->on('document_file_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'signature_evidence_id'], 'documents_signature_evidence_fk')
                ->references(['tenant_id', 'id'])->on('document_signature_evidence')->restrictOnDelete();
        });

        foreach ([
            'document_file_versions',
            'document_signing_keys',
            'document_signing_key_revocations',
            'document_signature_evidence',
        ] as $table) {
            $update = $table . '_no_update';
            $delete = $table . '_no_delete';
            if (DB::getDriverName() === 'mysql') {
                DB::unprepared("CREATE TRIGGER {$update} BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document evidence records are append-only'");
                DB::unprepared("CREATE TRIGGER {$delete} BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document evidence records are append-only'");
            } elseif (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$update} BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'Document evidence records are append-only'); END");
                DB::unprepared("CREATE TRIGGER {$delete} BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Document evidence records are append-only'); END");
            }
        }
    }

    /**
     * Rebuild a SQLite table while removing only columns and named constraints
     * introduced by this migration. SQLite's native DROP COLUMN rejects
     * columns that are still referenced by composite foreign-key definitions.
     *
     * @param list<string> $columns
     * @param list<string> $constraints
     */
    private function rebuildSqliteTableWithout(string $table, array $columns, array $constraints): void
    {
        $row = DB::selectOne(
            'SELECT sql FROM sqlite_master WHERE type = ? AND name = ?',
            ['table', $table],
        );
        if (! $row || ! is_string($row->sql ?? null)) {
            return;
        }

        $createSql = $row->sql;
        $open = strpos($createSql, '(');
        $close = strrpos($createSql, ')');
        if ($open === false || $close === false || $close <= $open) {
            throw new \RuntimeException("Unable to inspect SQLite schema for {$table}.");
        }

        $definitions = $this->splitSqliteTableDefinitions(substr($createSql, $open + 1, $close - $open - 1));
        $definitions = array_values(array_filter($definitions, static function (string $definition) use ($columns, $constraints): bool {
            $definition = ltrim($definition);
            foreach ($columns as $column) {
                if (preg_match('/^["`]?'.preg_quote($column, '/').'["`]?\\s+/i', $definition) === 1) {
                    return false;
                }
            }
            foreach ($constraints as $constraint) {
                if (preg_match('/^CONSTRAINT\\s+["`]?'.preg_quote($constraint, '/').'["`]?\\s+/i', $definition) === 1) {
                    return false;
                }
            }
            // SQLite's schema grammar omits the explicit constraint names and
            // stores these composite keys as anonymous FOREIGN KEY clauses.
            if (preg_match('/^FOREIGN\\s+KEY\\s*\\((.*?)\\)/is', $definition, $foreignKey) === 1) {
                foreach ($columns as $column) {
                    if (preg_match('/\\b'.preg_quote($column, '/').'\\b/i', $foreignKey[1]) === 1) {
                        return false;
                    }
                }
            }

            return true;
        }));

        $temporaryTable = $table.'_rollback';
        DB::statement('DROP TABLE IF EXISTS "'.$temporaryTable.'"');
        $prefix = substr($createSql, 0, $open);
        $prefix = preg_replace('/\\b'.preg_quote($table, '/').'\\b/', $temporaryTable, $prefix, 1);
        if (! is_string($prefix)) {
            throw new \RuntimeException("Unable to prepare SQLite rollback schema for {$table}.");
        }
        $temporarySql = $prefix.'('.implode(', ', $definitions).')'.substr($createSql, $close + 1);

        $indexesAndTriggers = DB::select(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL",
            [$table],
        );
        $tableColumns = DB::select('PRAGMA table_info("'.$table.'")');
        $copyColumns = array_values(array_diff(
            array_map(static fn (object $column): string => (string) $column->name, $tableColumns),
            $columns,
        ));
        if ($copyColumns === []) {
            throw new \RuntimeException("No retained columns found while rebuilding SQLite table {$table}.");
        }
        $quotedColumns = implode(', ', array_map(static fn (string $column): string => '"'.$column.'"', $copyColumns));

        DB::statement($temporarySql);
        DB::statement('INSERT INTO "'.$temporaryTable.'" ('.$quotedColumns.') SELECT '.$quotedColumns.' FROM "'.$table.'"');
        DB::statement('DROP TABLE "'.$table.'"');
        DB::statement('ALTER TABLE "'.$temporaryTable.'" RENAME TO "'.$table.'"');

        foreach ($indexesAndTriggers as $object) {
            if (is_string($object->sql ?? null) && $object->sql !== '') {
                DB::unprepared($object->sql);
            }
        }
    }

    /**
     * Split a SQLite CREATE TABLE body on commas outside nested expressions
     * and quoted strings/identifiers.
     *
     * @return list<string>
     */
    private function splitSqliteTableDefinitions(string $sql): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $quote = null;
        $length = strlen($sql);

        for ($index = 0; $index < $length; $index++) {
            $character = $sql[$index];
            if ($quote !== null) {
                $buffer .= $character;
                if ($character === $quote) {
                    if (($quote === '"' || $quote === "`" || $quote === "'")
                        && $index + 1 < $length && $sql[$index + 1] === $quote) {
                        $buffer .= $sql[++$index];
                    } else {
                        $quote = null;
                    }
                } elseif ($quote === ']' && $character === ']') {
                    $quote = null;
                }
                continue;
            }

            if ($character === '"' || $character === "`" || $character === "'") {
                $quote = $character;
                $buffer .= $character;
                continue;
            }
            if ($character === '[') {
                $quote = ']';
                $buffer .= $character;
                continue;
            }
            if ($character === '(') {
                $depth++;
            } elseif ($character === ')') {
                $depth--;
            }

            if ($character === ',' && $depth === 0) {
                $parts[] = trim($buffer);
                $buffer = '';
                continue;
            }
            $buffer .= $character;
        }

        if (trim($buffer) !== '') {
            $parts[] = trim($buffer);
        }

        return $parts;
    }

    public function down(): void
    {
        // DatabaseMigrations tears down an isolated in-memory SQLite database
        // after each test. SQLite cannot drop named foreign keys; avoid a
        // partial rollback only in this disposable test environment.
        if (
            app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
        ) {
            // Keep SQLite from validating partially rolled-back historical FK
            // definitions while the remaining migrations tear down this
            // disposable database. The connection is discarded after the test.
            Schema::disableForeignKeyConstraints();

            return;
        }

        foreach ([
            'document_file_versions',
            'document_signing_keys',
            'document_signing_key_revocations',
            'document_signature_evidence',
        ] as $table) {
            if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'sqlite') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
            }
        }

        if (DB::getDriverName() === 'mysql') {
            Schema::table('documents', function (Blueprint $table): void {
                $table->dropForeign('documents_signature_evidence_fk');
                $table->dropForeign('documents_immutable_file_version_fk');
                $table->dropColumn(['signature_evidence_id', 'immutable_file_version_id']);
            });
            Schema::table('document_workflow_aggregates', function (Blueprint $table): void {
                $table->dropForeign('doc_workflow_file_evidence_fk');
                $table->dropColumn('submitted_file_evidence_id');
            });
        } elseif (DB::getDriverName() === 'sqlite') {
            // SQLite cannot drop a column that participates in a table-level
            // composite foreign key. Rebuild each affected table from its
            // existing CREATE TABLE definition, excluding only this migration's
            // columns and named constraints, while retaining all prior schema,
            // indexes, triggers, data, and external references.
            DB::statement('PRAGMA defer_foreign_keys = ON');
            $this->rebuildSqliteTableWithout(
                'documents',
                ['signature_evidence_id', 'immutable_file_version_id'],
                ['documents_signature_evidence_fk', 'documents_immutable_file_version_fk'],
            );
            $this->rebuildSqliteTableWithout(
                'document_workflow_aggregates',
                ['submitted_file_evidence_id'],
                ['doc_workflow_file_evidence_fk'],
            );
        }

        Schema::dropIfExists('document_signature_evidence');
        Schema::dropIfExists('document_signing_key_revocations');
        Schema::dropIfExists('document_signing_keys');
        Schema::dropIfExists('document_file_versions');
    }
};
