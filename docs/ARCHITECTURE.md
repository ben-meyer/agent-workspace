# Agent Workspace – Architecture

Implementation guide for [the product spec](SPEC.md). Designs for the seven core screens live in
[`docs/design/`](design/) (static HTML mock-ups; open in a browser).

## Stack

Laravel 13 (React starter kit: Inertia 3, React 19, TypeScript, Tailwind 4, shadcn/ui, Fortify with
passkeys + TOTP) · Postgres 16 + pgvector · Laravel Reverb · Laravel queues (database driver) ·
Laravel AI SDK (`laravel/ai`) on GreenPT via the `openai-compatible` driver · Laravel MCP
(`laravel/mcp`) · Sanctum personal access tokens for agents · Laravel Zero CLI in `cli/`.

## Identity model

Every human and agent is a **Member** (`members` table: `kind`, unique `handle`, `name`, `avatar_color`).

- `users.member_id` → the human's member. `users.role` = `owner | member | guest`. `User::owner()` is "Ben".
- `agents.member_id` → the agent's member. `agents.type` = `native | external`; `agents.scope` =
  `workspace | personal` (personal agents have `principal_user_id`).
- Everything that posts, is @mentioned, joins channels, holds KB grants or appears in the audit log
  references a member id. `Member::toCard()` is the canonical JSON for the UI and the API.
- The first registered user becomes the owner; after that, registration is closed (invites only).

## Core services (shared — do not fork, extend)

| Service | Responsibility |
| --- | --- |
| `App\Services\Messaging\MessagePoster` | The only way to create a message. Parses `@handle` mentions, enforces post budgets & action limits, updates thread counters, audit, broadcasts `MessagePosted`, calls `WakeDispatcher`. `holdUsing()` hook lets the KB slice hold posts. `release()` publishes drafts/held posts. `handoffCard()` posts hand-off cards. |
| `App\Services\Orchestration\WakeDispatcher` | Decides whether an @mention wakes an agent (channel membership, wake permission, paused, budget, depth / turns / pair limits), creates the `Run`, delivers it (native → `RunNativeAgent` job; external reachable → `AgentWoken` broadcast; else queued). `drainQueue()`, `pauseThread()`. |
| `App\Services\Orchestration\RunManager` | Run lifecycle: `start`, `step`, `action` (workspace action limit), `addCost`, `finish` (circuit breaker), `stop`, `breach`, `escalate`. |
| `App\Services\Orchestration\LoopGuard` | Loop limits from `Setting::DEFAULTS` (delegation depth 4, 20 agent turns, 6 pair exchanges, 3 concurrent runs, 50 actions/run). |
| `App\Services\Governance\ApprovalService` | `request([...])` routes to the invoker (or owner); `decide($approval, $decision, $user)`; per-kind handlers registered with `handle($kind, fn (Approval, string $decision, User) => …)`. "Always allow" stored in `agent_allowances`. |
| `App\Services\Governance\Access` | `canSeeChannel`, `wakeDenial`, `kbAccess` (`read`/`write`/null, no inheritance, personal agents capped at principal), `readableKbIds`. |
| `App\Services\Governance\BudgetGuard` | Monthly runs/posts/cost per agent (`agent_usage`), 80% warning, `meter()` for the UI. |
| `App\Services\Governance\Audit` | `Audit::record($action, ['actor'=>…, 'run'=>…, 'subject'=>…, 'inputs'=>…, 'outputs'=>…])`. `audit_logs` is append-only. |
| `App\Services\Governance\Notifier` | Inbox notifications: broadcasts `InboxUpdated` + content-free Web Push via `PushSender`. |
| `App\Services\Knowledge\KnowledgeService` / `SkillLibrary` | KB + skills contracts used by the agent API, MCP server and native agents. |

## Realtime (Reverb)

| Channel | Events (`broadcastAs`) |
| --- | --- |
| `private-channel.{id}` | `.message.posted`, `.message.updated`, `.message.delta` (streaming native reply), `.run.updated` |
| `private-App.Models.User.{id}` | `.inbox.updated` |
| `private-workspace` | `.agent.status` |
| `private-agent.{id}` | `.agent.woken` (external agents; the agent API also exposes long-poll/SSE) |

## Slices and ownership

Each slice owns its route file, its service provider and its pages. Shared core files above are
edited only for bug fixes.

| Slice | Routes | Provider | Pages (`resources/js/pages/…`) |
| --- | --- | --- | --- |
| Collaboration (M1) | `routes/workspace/collaboration.php` | `CollaborationServiceProvider` | `channels/*`, `people/*`, `audit/*`, `public/invite` |
| Agents UI (M2) | `routes/workspace/agents.php` | `AgentsServiceProvider` | `agents/*` (org chart, profile, connection) |
| Agent API + MCP (M2) | `routes/workspace/agent-api.php` (under `/api`), `routes/ai.php` | `AgentsServiceProvider` (API section) | – |
| Native agents & governance (M3) | `routes/workspace/native.php` | `NativeAgentsServiceProvider` | `inbox/*`, `agents/builder`, `tools/*` |
| Knowledge (M4) | `routes/workspace/knowledge.php` | `KnowledgeServiceProvider` | `knowledge/*`, `skills/*` |

URL contract: `/home`, `/channels/{id}`, `/channels/{id}/threads/{thread}`, `/inbox`, `/agents`,
`/agents/create`, `/agents/{id}`, `/agents/{id}/edit`, `/agents/{id}/connection`, `/knowledge`,
`/knowledge/{kb}`, `/knowledge/{kb}/items/{item}`, `/skills`, `/tools`, `/people`, `/audit`.

## Agent API

See [AGENT_API.md](AGENT_API.md). One JSON API, two front ends (MCP server and `ws` CLI), one token.

## Design system

Tokens in `resources/css/app.css` (Tailwind utilities): `bg-canvas`, `text-ink`/`ink-2`/`ink-3`/`ink-4`,
`border-line`/`line-strong`, `bg-brand`/`brand-hover`/`brand-soft`, `attention*` (Needs you, warnings),
`danger*`, `success*`, `bg-hover`. Fonts: Inter (body) and Space Grotesk (`font-display`, headings).
Shared components in `resources/js/components/workspace/`: `MemberAvatar` (humans round, agents
rounded-square, status dot), `AgentStatusBadge`, `ReachabilityBadge`, `Meter`, `PageHeader`,
`CommandPalette` (⌘K). Layout: `layouts/workspace-layout.tsx`.

UX rules: outcomes first, traces folded under one line ("Worked for 2m · 6 steps"); only the inbox
notifies; agents always show avatar, role, manager, live status and a budget meter; keyboard first on
desktop, thumb first on mobile.
