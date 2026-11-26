<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hx_maintenance_schedules', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('title', 128);
            $table->text('reason');
            $table->enum('scope', ['node', 'server']);
            $table->unsignedInteger('target_node_id')->nullable();
            $table->char('target_node_uuid_snapshot', 36)->nullable();
            $table->enum('action_type', ['node_reboot', 'server_restart', 'server_stop']);
            $table->json('countdown_steps');
            $table->timestamp('execute_at');
            $table->unsignedInteger('schedule_version')->default(1);
            $table->enum('status', [
                'scheduled',
                'countdown_active',
                'draining',
                'rebooting',
                'completed',
                'cancelled',
                'failed',
            ])->default('scheduled');
            $table->boolean('auto_clear_node_maintenance')->default(false);
            $table->unsignedInteger('drain_timeout_seconds')->default(90);
            $table->timestamp('reboot_dispatched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->foreign('target_node_id')->references('id')->on('nodes')->onDelete('cascade');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');
            $table->foreign('cancelled_by')->references('id')->on('users')->onDelete('set null');

            $table->index(['status', 'execute_at'], 'idx_hx_maint_status_exec');
            $table->index(['target_node_id', 'status'], 'idx_hx_maint_node_status');
        });

        Schema::create('hx_maintenance_target_servers', function (Blueprint $table) {
            $table->unsignedBigInteger('maintenance_schedule_id');
            $table->unsignedInteger('server_id');

            $table->primary(['maintenance_schedule_id', 'server_id'], 'pk_hx_maint_srv');
            $table->foreign('maintenance_schedule_id', 'fk_hx_mts_sched')
                ->references('id')->on('hx_maintenance_schedules')->onDelete('cascade');
            $table->foreign('server_id', 'fk_hx_mts_srv')
                ->references('id')->on('servers')->onDelete('cascade');
        });

        Schema::create('hx_announcements', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('title', 64)->nullable();
            $table->string('subtitle', 128)->nullable();
            $table->text('message');
            $table->enum('type', [
                'info',
                'maintenance',
                'node_reboot',
                'emergency',
                'warning',
                'service_update',
                'network_issue',
            ]);
            $table->enum('priority', ['low', 'normal', 'high', 'urgent'])->default('normal');
            $table->json('display_channels');
            $table->string('sound_key', 64)->nullable();
            $table->enum('status', ['draft', 'scheduled', 'active', 'completed', 'cancelled'])->default('scheduled');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('expires_at');
            $table->unsignedInteger('repeat_interval_seconds')->default(0);
            $table->timestamp('repeat_until')->nullable();
            $table->unsignedInteger('occurrence_count')->default(0);
            $table->timestamp('next_run_at')->nullable();
            $table->unsignedBigInteger('maintenance_schedule_id')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('maintenance_schedule_id')->references('id')->on('hx_maintenance_schedules')->onDelete('set null');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');

            $table->index(['status', 'scheduled_at'], 'idx_hx_ann_status_sched');
            $table->index(['status', 'next_run_at'], 'idx_hx_ann_repeat');
            $table->index('maintenance_schedule_id', 'idx_hx_ann_maint');
        });

        Schema::create('hx_announcement_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('announcement_id');
            $table->enum('target_type', ['all', 'node', 'server', 'nest', 'egg']);
            $table->unsignedInteger('target_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('announcement_id')->references('id')->on('hx_announcements')->onDelete('cascade');
            $table->index(['announcement_id', 'target_type', 'target_id'], 'idx_hx_target_lookup');
        });

        Schema::create('hx_announcement_deliveries', function (Blueprint $table) {
            $table->id();
            $table->char('delivery_uuid', 36)->unique();
            $table->unsignedBigInteger('announcement_id');
            $table->unsignedInteger('occurrence_index')->default(1);
            $table->unsignedInteger('server_id');
            $table->string('adapter_type', 32);
            $table->enum('status', [
                'pending',
                'dispatched',
                'acknowledged',
                'acknowledged_empty',
                'failed',
                'expired',
            ])->default('pending');
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->string('last_error', 512)->nullable();
            $table->unsignedInteger('online_players_reported')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->foreign('announcement_id')->references('id')->on('hx_announcements')->onDelete('cascade');
            $table->foreign('server_id')->references('id')->on('servers')->onDelete('cascade');

            $table->unique(['announcement_id', 'server_id', 'occurrence_index'], 'uq_hx_ann_srv_occ');
            $table->index(['server_id', 'status', 'expires_at'], 'idx_hx_deliv_poll');
            $table->index(['announcement_id', 'status'], 'idx_hx_deliv_stats');
        });

        Schema::create('hx_server_integrations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->string('adapter_type', 32)->default('minecraft_plugin');
            $table->boolean('is_enabled')->default(true);
            $table->enum('connection_state', ['online', 'degraded', 'offline', 'never_connected'])->default('never_connected');
            $table->string('plugin_version', 32)->nullable();
            $table->string('game_software', 64)->nullable();
            $table->json('capabilities')->nullable();
            $table->text('adapter_config_encrypted')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedInteger('last_player_count')->default(0);
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->onDelete('cascade');
            $table->index(['connection_state', 'last_seen_at'], 'idx_hx_integ_state');
        });

        Schema::create('hx_plugin_credentials', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->string('key_id', 40)->unique();
            $table->text('secret_encrypted');
            $table->enum('status', ['active', 'grace', 'revoked'])->default('active');
            $table->timestamp('grace_expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->onDelete('cascade');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');
            $table->index(['server_id', 'status'], 'idx_hx_cred_srv_status');
        });

        Schema::create('hx_maintenance_executions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('maintenance_schedule_id');
            $table->unsignedInteger('schedule_version');
            $table->enum('step_type', [
                'announcement',
                'enable_node_maintenance',
                'drain_servers',
                'node_reboot',
                'post_reboot_verify',
                'cancel_notice',
            ]);
            $table->integer('step_offset_seconds');
            $table->unsignedBigInteger('announcement_id')->nullable();
            $table->enum('status', ['pending', 'running', 'completed', 'failed', 'skipped'])->default('pending');
            $table->json('execution_details')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->foreign('maintenance_schedule_id', 'fk_hx_me_sched')
                ->references('id')->on('hx_maintenance_schedules')->onDelete('cascade');
            $table->foreign('announcement_id', 'fk_hx_me_ann')
                ->references('id')->on('hx_announcements')->onDelete('set null');

            $table->unique(
                ['maintenance_schedule_id', 'schedule_version', 'step_type', 'step_offset_seconds'],
                'uq_hx_maint_ver_step'
            );
        });

        Schema::create('hx_admin_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('actor_user_id')->nullable();
            $table->string('actor_ip', 45);
            $table->string('action', 64);
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('actor_user_id')->references('id')->on('users')->onDelete('set null');
            $table->index(['actor_user_id', 'created_at'], 'idx_hx_audit_actor');
            $table->index(['action', 'created_at'], 'idx_hx_audit_action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hx_admin_audit_logs');
        Schema::dropIfExists('hx_maintenance_executions');
        Schema::dropIfExists('hx_plugin_credentials');
        Schema::dropIfExists('hx_server_integrations');
        Schema::dropIfExists('hx_announcement_deliveries');
        Schema::dropIfExists('hx_announcement_targets');
        Schema::dropIfExists('hx_announcements');
        Schema::dropIfExists('hx_maintenance_target_servers');
        Schema::dropIfExists('hx_maintenance_schedules');
    }
};
