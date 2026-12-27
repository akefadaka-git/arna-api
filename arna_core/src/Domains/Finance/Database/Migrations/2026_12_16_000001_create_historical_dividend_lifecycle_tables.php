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
        Schema::create('finance_historical_dividend_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('legal_entity_id')->constrained('legal_entities')->restrictOnDelete();
            $table->foreignId('distribution_id')->constrained('finance_dividend_distributions')->restrictOnDelete();
            $table->foreignId('distribution_item_id')->constrained('finance_dividend_distribution_items', 'id', 'fhdp_item_fk')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders')->restrictOnDelete();
            $table->string('payment_reference', 200);
            $table->string('source_reference', 200);
            $table->string('evidence_reference', 500);
            $table->date('paid_on');
            $table->decimal('amount', 20, 4);
            $table->decimal('entitlement_net_at_record', 20, 4)->nullable();
            $table->decimal('outstanding_net_at_record', 20, 4)->nullable();
            $table->char('currency', 3)->default('ETB');
            $table->string('payment_method', 40);
            $table->string('status', 24)->default('pending');
            $table->string('reconciliation_status', 32)->default('pending');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'distribution_item_id', 'payment_reference'],
                'fhdivpay_item_reference_unique'
            );
            $table->index(['tenant_id', 'distribution_id', 'shareholder_id'], 'fhdivpay_distribution_shareholder_idx');
            $table->index(['tenant_id', 'status', 'paid_on'], 'fhdivpay_status_paid_on_idx');
        });

        Schema::create('finance_historical_dividend_entitlement_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', 'id', 'fhda_tenant_fk')->restrictOnDelete();
            $table->foreignId('distribution_id')->constrained('finance_dividend_distributions', 'id', 'fhda_distribution_fk')->restrictOnDelete();
            $table->foreignId('distribution_item_id')->constrained('finance_dividend_distribution_items', 'id', 'fhda_item_fk')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders', 'id', 'fhda_shareholder_fk')->restrictOnDelete();
            $table->decimal('gross_delta', 20, 4);
            $table->decimal('withholding_delta', 20, 4)->nullable();
            $table->decimal('net_delta', 20, 4)->nullable();
            $table->decimal('before_gross_amount', 20, 4)->nullable();
            $table->decimal('after_gross_amount', 20, 4)->nullable();
            $table->decimal('before_withholding_amount', 20, 4)->nullable();
            $table->decimal('after_withholding_amount', 20, 4)->nullable();
            $table->decimal('before_net_amount', 20, 4)->nullable();
            $table->decimal('after_net_amount', 20, 4)->nullable();
            $table->string('reason', 500);
            $table->string('source_reference', 200);
            $table->string('evidence_reference', 500);
            $table->string('status', 24)->default('pending');
            $table->foreignId('created_by')->constrained('users', 'id', 'fhda_created_by_fk')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fhda_approved_by_fk')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users', 'id', 'fhda_reviewed_by_fk')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'distribution_item_id', 'status'], 'fhdivadj_item_status_idx');
            $table->index(['tenant_id', 'distribution_id', 'shareholder_id'], 'fhdivadj_distribution_shareholder_idx');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER fhdivpay_immutable_update BEFORE UPDATE ON finance_historical_dividend_payments FOR EACH ROW BEGIN IF OLD.status <> 'pending' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Final historical dividend payment records are immutable'; END IF; END");
            DB::unprepared("CREATE TRIGGER fhdivpay_immutable_delete BEFORE DELETE ON finance_historical_dividend_payments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historical dividend payment records cannot be deleted'");
            DB::unprepared("CREATE TRIGGER fhdivadj_immutable_update BEFORE UPDATE ON finance_historical_dividend_entitlement_adjustments FOR EACH ROW BEGIN IF OLD.status <> 'pending' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Final historical dividend adjustments are immutable'; END IF; END");
            DB::unprepared("CREATE TRIGGER fhdivadj_immutable_delete BEFORE DELETE ON finance_historical_dividend_entitlement_adjustments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historical dividend adjustments cannot be deleted'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER fhdivpay_immutable_update BEFORE UPDATE ON finance_historical_dividend_payments WHEN OLD.status <> 'pending' BEGIN SELECT RAISE(ABORT, 'Final historical dividend payment records are immutable'); END");
            DB::unprepared("CREATE TRIGGER fhdivpay_immutable_delete BEFORE DELETE ON finance_historical_dividend_payments BEGIN SELECT RAISE(ABORT, 'Historical dividend payment records cannot be deleted'); END");
            DB::unprepared("CREATE TRIGGER fhdivadj_immutable_update BEFORE UPDATE ON finance_historical_dividend_entitlement_adjustments WHEN OLD.status <> 'pending' BEGIN SELECT RAISE(ABORT, 'Final historical dividend adjustments are immutable'); END");
            DB::unprepared("CREATE TRIGGER fhdivadj_immutable_delete BEFORE DELETE ON finance_historical_dividend_entitlement_adjustments BEGIN SELECT RAISE(ABORT, 'Historical dividend adjustments cannot be deleted'); END");
        }

        Schema::create('finance_historical_dividend_lifecycle_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 60);
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at');
            $table->index(['tenant_id', 'subject_type', 'subject_id'], 'fhdiv_event_subject_idx');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER fhdiv_event_immutable_update BEFORE UPDATE ON finance_historical_dividend_lifecycle_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historical dividend lifecycle events are immutable'");
            DB::unprepared("CREATE TRIGGER fhdiv_event_immutable_delete BEFORE DELETE ON finance_historical_dividend_lifecycle_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historical dividend lifecycle events cannot be deleted'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER fhdiv_event_immutable_update BEFORE UPDATE ON finance_historical_dividend_lifecycle_events BEGIN SELECT RAISE(ABORT, 'Historical dividend lifecycle events are immutable'); END");
            DB::unprepared("CREATE TRIGGER fhdiv_event_immutable_delete BEFORE DELETE ON finance_historical_dividend_lifecycle_events BEGIN SELECT RAISE(ABORT, 'Historical dividend lifecycle events cannot be deleted'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS fhdivpay_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS fhdivpay_immutable_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS fhdivadj_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS fhdivadj_immutable_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS fhdiv_event_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS fhdiv_event_immutable_delete');
        }
        Schema::dropIfExists('finance_historical_dividend_lifecycle_events');
        Schema::dropIfExists('finance_historical_dividend_entitlement_adjustments');
        Schema::dropIfExists('finance_historical_dividend_payments');
    }
};
