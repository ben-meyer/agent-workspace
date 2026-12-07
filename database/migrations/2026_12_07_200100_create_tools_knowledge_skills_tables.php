<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Native-agent MCP servers and tool policies, knowledge bases (pgvector) and the skills library.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Remote (HTTP) MCP servers added once to the workspace, attached per native agent.
        Schema::create('mcp_servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url');
            $table->string('auth_type', 16)->default('none'); // none | bearer | header
            $table->string('auth_header')->nullable(); // header name when auth_type = header
            $table->text('credentials')->nullable(); // encrypted at rest (cast: encrypted)
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('mcp_server_tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_server_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->char('description_hash', 64)->nullable();
            $table->text('previous_description')->nullable();
            $table->json('input_schema')->nullable();
            $table->string('review_status', 16)->default('new'); // new | reviewed | changed | removed
            $table->timestamps();
            $table->unique(['mcp_server_id', 'name']);
        });

        Schema::create('agent_mcp_server', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mcp_server_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'mcp_server_id']);
        });

        Schema::create('agent_tool_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mcp_server_tool_id')->constrained()->cascadeOnDelete();
            $table->string('policy', 8)->default('deny'); // allow | ask | deny
            $table->timestamps();
            $table->unique(['agent_id', 'mcp_server_tool_id']);
        });

        Schema::create('knowledge_bases', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->text('instructions')->nullable(); // optional instructions for agents
            $table->foreignId('memory_agent_id')->nullable()->unique()->constrained('agents')->cascadeOnDelete(); // private agent memory KB
            $table->boolean('allow_quoting')->default(false); // granted agents may quote in channels
            $table->foreignId('created_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('kb_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_base_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // file | note | thread | doc
            $table->string('title');
            $table->longText('body')->nullable(); // extracted / authored text
            $table->string('file_path')->nullable();
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('source_thread_id')->nullable()->constrained('threads')->nullOnDelete();
            $table->foreignId('created_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('updated_by_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->string('index_status', 16)->default('pending'); // pending | indexing | indexed | failed
            $table->timestamp('indexed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('kb_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kb_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('knowledge_base_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('content');
            $table->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            // Untyped vector so the embedding model's dimension can change without a migration.
            DB::statement('ALTER TABLE kb_chunks ADD COLUMN embedding vector');
        } else {
            Schema::table('kb_chunks', fn (Blueprint $t) => $t->json('embedding')->nullable());
        }

        Schema::create('kb_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_base_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('access', 8)->default('read'); // read | write
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['knowledge_base_id', 'member_id']);
        });

        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('skill_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('skill_id')->constrained()->cascadeOnDelete();
            $table->string('version', 32);
            $table->char('hash', 64); // sha256 over SKILL.md + files, pins the version
            $table->longText('skill_md');
            $table->json('files')->nullable(); // [{path, content, is_script}]
            $table->boolean('has_scripts')->default(false);
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['skill_id', 'version']);
        });

        Schema::create('agent_skill', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('skill_version_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['agent_id', 'skill_version_id']);
        });
    }

    public function down(): void
    {
        foreach (['agent_skill', 'skill_versions', 'skills', 'kb_grants', 'kb_chunks', 'kb_items', 'knowledge_bases',
            'agent_tool_policies', 'agent_mcp_server', 'mcp_server_tools', 'mcp_servers'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
