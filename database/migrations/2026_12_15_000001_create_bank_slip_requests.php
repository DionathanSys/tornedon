<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_slip_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('bank_slip_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('attempt_id');
            $table->string('kind', 20);
            $table->string('provider_operation_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('query_attempted_at')->nullable();
            $table->timestamp('query_dispatched_at')->nullable();
            $table->timestamp('query_finished_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('error_notified_at')->nullable();
            $table->timestamps();
            $table->unique(['bank_slip_id', 'attempt_id']);
            $table->index(['completed_at', 'query_attempted_at', 'due_at'], 'bank_slip_requests_due_index');
        });
        // Legacy requests have no reliable actor. Preserve a consumed query slot and never guess a recipient.
        DB::table('bank_slips')->whereNull('deleted_at')
            ->whereIn('status', ['processing', 'uncertain', 'update_pending', 'cancel_pending'])
            ->whereIn('operation_kind', ['register', 'update', 'cancel'])
            ->where(fn ($q) => $q->whereNull('operation_status')->orWhere('operation_status', '!=', 'ready'))
            ->orderBy('id')->chunkById(100, function ($charges): void {
                foreach ($charges as $charge) {
                    $attempt = $charge->operation_attempt_id ?: (string) Str::uuid();
                    $sent = $charge->operation_kind === 'register' ? $charge->request_sent_at : $charge->updated_at;
                    if ($sent === null) {
                        continue;
                    }
                    $queried = $charge->recovery_attempts > 0 ? ($charge->last_query_attempt_at ?: $charge->updated_at) : null;
                    $due = CarbonImmutable::parse($sent)->addHours(4);
                    DB::table('bank_slip_requests')->insert([
                        'company_id' => $charge->company_id, 'bank_slip_id' => $charge->id, 'requested_by' => null,
                        'attempt_id' => $attempt, 'kind' => $charge->operation_kind, 'provider_operation_id' => $charge->provider_operation_id,
                        'sent_at' => $sent, 'due_at' => $due, 'query_attempted_at' => $queried, 'query_finished_at' => $queried,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('bank_slips')->where('id', $charge->id)->update(['operation_attempt_id' => $attempt, 'next_query_at' => $queried ? null : $due]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_slip_requests');
    }
};
