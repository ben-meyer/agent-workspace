<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Core workspace schema: one identity model (members) for humans and agents,
 * channels/threads/messages, runs, approvals, budgets and the audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Identity shared by humans and agents. @handle is what @mentions target.
        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16); // human | agent
            $table->string('handle', 64)->unique();
            $table->string('name');
            $table->string('avatar_color', 16)->default('#2F4B7C');
            $table->string('avatar_url')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('member_id')->nullable()->after('id')->constrained('members')->nullOnDelete();
            $table->string('role', 16)->default('member')->after('email'); // owner | member | guest
            $table->boolean('can_build_agents')->default(false);
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('role', 16)->default('member');
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->json('channel_ids')->nullable(); // null = whole workspace
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained('members')->cascadeOnDelete();
            $table->string('type', 16); // native | external
            $table->string('scope', 16)->default('workspace'); // workspace | personal
            $table->foreignId('principal_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('manager_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->string('role')->nullable(); // job title, e.g. "Research lead"
            $table->text('description')->nullable();
            $table->string('status', 24)->default('idle'); // idle | working | blocked | waiting | paused
            $table->string('paused_reason')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->string('wake_policy', 16)->default('named'); // principal | channel | named
            $table->boolean('asks_for_approval')->default(false); // voluntary approvals (external)
            $table->json('declared_tools')->nullable(); // self-reported tool list (external)
            $table->string('post_mode', 16)->default('direct'); // direct | draft (personal agents)
            $table->json('allowed_channel_ids')->nullable(); // personal agent channel limit
            $table->json('scopes')->nullable(); // read, post, kb:read, kb:write, approvals
            $table->unsignedInteger('posts_per_hour')->default(30);
            $table->string('client_label')->nullable(); // e.g. "Claude Code on MacBook"
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('connected_until')->nullable(); // live SSE / wait window
            // Native agent configuration
            $table->text('instructions')->nullable();
            $table->string('provider', 64)->nullable(); // greenpt (default) | anthropic | openai ...
            $table->string('model', 128)->nullable();
            // Budgets (0 = nothing allowed: least privilege)
            $table->unsignedInteger('monthly_run_limit')->default(0);
            $table->unsignedInteger('monthly_post_limit')->default(0);
            $table->unsignedBigInteger('monthly_cost_limit_micros')->default(0); // 1 USD = 1_000_000
            $table->unsignedInteger('per_run_action_limit')->default(50);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        // Named humans/agents allowed to wake an agent (wake_policy = named).
        Schema::create('agent_wake_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'member_id']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('client_limit', 8)->nullable(); // mcp | cli | null (both)
            $table->string('last_used_ip', 45)->nullable();
            $table->string('last_used_client', 8)->nullable();
        });

        Schema::create('channels', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('kind', 16)->default('channel'); // channel | dm
            $table->string('visibility', 16)->default('open'); // open | private
            $table->string('topic')->nullable();
            $table->foreignId('created_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'name']);
        });

        Schema::create('channel_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('added_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamp('last_read_at')->nullable();
            $table->timestamps();
            $table->unique(['channel_id', 'member_id']);
        });

        Schema::create('threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('root_message_id')->nullable()->index();
            $table->nullableMorphs('subject'); // thread under a doc / KB item
            $table->foreignId('parent_thread_id')->nullable()->constrained('threads')->nullOnDelete(); // side threads
            $table->boolean('is_side_thread')->default(false);
            $table->string('title')->nullable();
            $table->unsignedInteger('agent_turns_since_human')->default(0);
            $table->timestamp('paused_at')->nullable();
            $table->string('paused_reason')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
        });

        Schema::create('runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('trigger_message_id')->nullable()->index();
            $table->foreignId('invoker_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('delegated_by_agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->foreignId('parent_run_id')->nullable()->constrained('runs')->nullOnDelete();
            $table->unsignedInteger('depth')->default(0); // delegation depth from originating request
            $table->string('status', 24)->default('queued'); // queued | running | waiting_approval | completed | failed | stopped | breached
            $table->text('brief')->nullable();
            $table->text('summary')->nullable();
            $table->unsignedInteger('steps_count')->default(0);
            $table->unsignedInteger('actions_count')->default(0);
            $table->unsignedBigInteger('tokens_in')->default(0);
            $table->unsignedBigInteger('tokens_out')->default(0);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->boolean('cost_reported')->default(false); // true = self-reported by external agent
            $table->foreignId('stopped_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->text('error')->nullable();
            $table->timestamp('delivered_at')->nullable(); // external agent picked up the wake
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'status']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->cascadeOnDelete(); // null = top level
            $table->foreignId('author_member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16)->default('text'); // text | handoff | run | system | summary | progress
            $table->string('status', 16)->default('sent'); // sent | draft | held
            $table->text('body');
            $table->json('meta')->nullable();
            $table->unsignedInteger('reply_count')->default(0);
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['channel_id', 'thread_id', 'id']);
        });

        Schema::create('message_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('outcome', 24)->nullable(); // woken | queued_offline | no_permission | limit | human
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('run_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24); // progress | tool_call | action | thought | approval
            $table->string('label');
            $table->json('detail')->nullable();
            $table->string('status', 16)->default('done'); // running | done | failed | waiting
            $table->timestamps();
        });

        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            // tool_call | external_request | escalation | paused_thread | kb_share | kb_access
            // | agent_proposal | budget_raise | draft_post
            $table->string('kind', 24);
            $table->string('status', 16)->default('pending'); // pending | approved | denied | cancelled
            $table->foreignId('approver_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('requested_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('action_summary'); // exactly what will happen
            $table->text('reason')->nullable(); // why
            $table->json('context')->nullable(); // what the run has done so far
            $table->json('payload')->nullable(); // data needed to execute the decision
            $table->string('always_allow_key')->nullable(); // for "Always allow this for this agent"
            $table->string('decision', 16)->nullable(); // approve | deny | always_allow | post_anyway | grant
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['approver_user_id', 'status']);
        });

        Schema::create('agent_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('key'); // e.g. tool:<server>/<tool>
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'key']);
        });

        Schema::create('agent_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->char('period', 7); // YYYY-MM
            $table->unsignedInteger('runs')->default(0);
            $table->unsignedInteger('posts')->default(0);
            $table->unsignedBigInteger('tokens')->default(0);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->boolean('warned_80')->default(false);
            $table->timestamps();
            $table->unique(['agent_id', 'period']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('invoker_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64); // e.g. message.posted, kb.read, approval.decided
            $table->nullableMorphs('subject');
            $table->json('inputs')->nullable();
            $table->json('outputs')->nullable();
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['action', 'created_at']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
            $table->timestamps();
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('endpoint');
            $table->string('public_key')->nullable();
            $table->string('auth_token')->nullable();
            $table->string('content_encoding', 16)->default('aes128gcm');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['push_subscriptions', 'settings', 'audit_logs', 'agent_usage', 'agent_allowances', 'approvals',
            'run_steps', 'message_mentions', 'messages', 'runs', 'threads', 'channel_members', 'channels',
            'agent_wake_permissions', 'agents', 'invitations'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('personal_access_tokens', fn (Blueprint $t) => $t->dropColumn(['client_limit', 'last_used_ip', 'last_used_client']));
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('member_id');
            $t->dropColumn(['role', 'can_build_agents', 'removed_at', 'last_login_at']);
        });
        Schema::dropIfExists('members');
    }
};
