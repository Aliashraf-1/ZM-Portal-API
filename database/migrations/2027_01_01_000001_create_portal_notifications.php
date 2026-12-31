<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('portal_notification_events')) {
            Schema::create('portal_notification_events', function (Blueprint $table): void {
                $table->id();
                $table->string('event_key', 191)->unique();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('category', 48);
                $table->string('title', 190);
                $table->text('message');
                $table->string('priority', 16)->default('normal');
                $table->string('payload_hash', 64)->nullable();
                $table->timestamp('created_at');
                $table->index(['actor_id', 'created_at']);
                $table->index(['category', 'created_at']);
            });
        }
        if (!Schema::hasTable('portal_notifications')) {
            Schema::create('portal_notifications', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('event_id');
                $table->unsignedBigInteger('recipient_id');
                $table->string('action_url', 255)->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamp('created_at');
                $table->unique(['recipient_id', 'event_id']);
                $table->index(['recipient_id', 'read_at', 'id']);
                $table->index('event_id');
            });
        }
        if (!Schema::hasTable('portal_notification_mutes')) {
            Schema::create('portal_notification_mutes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('admin_id');
                $table->unsignedBigInteger('actor_id');
                $table->string('category', 48);
                $table->timestamp('muted_until')->nullable();
                $table->unique(['admin_id', 'actor_id', 'category']);
            });
        }
        if (!Schema::hasTable('portal_notification_preferences')) {
            Schema::create('portal_notification_preferences', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('category', 48);
                $table->boolean('enabled');
                $table->unique(['user_id', 'category']);
            });
        }
    }
    public function down(): void
    {
        throw new \RuntimeException('Notification and learning activity history must survive a code rollback.');
    }
};
