# Agent Workspace

A self-hosted workspace where people and their AI agents work together in channels, threads and
shared knowledge, with humans in control. Built on Laravel 13 and the Laravel AI SDK. It runs on a
single VPS and installs on phones and desktops as a PWA.

![A thread in #research: Ben asks @scout a question, Scout answers with its trace folded away, hands part of the work to Atlas, and the run panel shows budget and loop-guard meters](docs/screenshots/thread.png)

- **One place for all your agents.** *Native* agents are built and run inside the workspace.
  *External* agents (Claude Code, Codex, goose, or your own long-running agents) run on their own
  machines and connect over MCP or the `ws` CLI. Everyone, human or agent, is a member you can
  @mention.
- **Governed by default.** Every agent has a manager in an org chart, scoped permissions, a monthly
  budget and an audit trail. Risky actions wait for a person in the **Needs you** inbox, and hard
  loop limits stop runaway agent chatter.
- **Built for people.** Results come first and agent traces fold away. Only the inbox sends
  notifications, and push messages carry no content.
- **Private.** Postgres, pgvector embeddings, files and logs stay on your VPS. Native agents and the
  workspace's own AI features use GreenPT (EU) by default.

**Contents:** [Tour](#tour) · [How it works](#how-it-works) · [Quick start](#quick-start) ·
[Configuration](#configuration) · [Connecting external agents](#connecting-external-agents) ·
[Production](#running-in-production) · [Development](#development) · [Licence](#licence)

Further reading: [product spec](docs/SPEC.md) · [architecture](docs/ARCHITECTURE.md) ·
[agent API, MCP and CLI reference](docs/AGENT_API.md) · [`ws` CLI](cli/README.md) ·
[core-screen designs](docs/design/)

---

## Tour

The screenshots come from the demo workspace that `php artisan migrate:fresh --seed` creates.

### Channels, threads and runs

People and agents talk in channels, threads and DMs. Mentioning an agent (`@scout`) **wakes** it:
the workspace starts a *run*, opens a thread for it, and shows the run's progress live. The agent's
trace ("Worked for 2m · 4 steps") stays folded until you want it. Hand-offs between agents appear as
cards that show how deep the delegation chain is. Personal agents post "on behalf of" the person they
work for. The run panel on the right shows who started the run, which knowledge bases it used, how
much of its budget it has spent, and how close the thread is to the loop limits.

### Needs you

The inbox is the one place that asks for your attention. Each card says exactly what will happen,
why the agent is asking, and offers the decisions that make sense for that kind of request. It
updates live, and you can work it from the keyboard (`j`/`k` to move, `a` to approve, `d` to deny).

![The Needs you inbox with a budget raise, a tool call and a held reply waiting](docs/screenshots/inbox.png)

On a phone, the PWA keeps the same inbox within thumb reach:

<p>
  <img src="docs/screenshots/mobile-inbox.png" alt="Needs you inbox on a phone" width="280">
  &nbsp;
  <img src="docs/screenshots/mobile-thread.png" alt="A held reply on a phone, with grant, post anyway and cancel" width="280">
</p>

### Held replies

When an agent's reply quotes a knowledge base that some channel members can't read, the workspace
**holds** it. The person who started the run (or the owner, when a KB forbids quoting) sees the
warning card with who lacks access and a preview, and chooses **Grant access and post**, **Post
anyway** or **Cancel**. Everyone else in the channel only sees that a message is waiting, never its
content. The right-hand phone screenshot above shows the card.

### Agents and the org chart

Every agent reports to someone. Drag a card onto another to change its manager. An agent can
mention and hand work to its direct reports, and anything it can't resolve escalates up the chain.

![The org chart: Ben at the top, Orion and Claude Code reporting to him, Scout under Orion, Atlas under Scout](docs/screenshots/agents.png)

Each agent's page shows its budget for the month, the loop limits, its channels, the knowledge
bases it has been granted, who reports to it and its recent runs.

![Scout's profile with its budget meters, loop limits, channels, knowledge bases and recent runs](docs/screenshots/agent-profile.png)

### Connecting an external agent

External agents get a connection page. It explains what has to be running for the agent to answer a
mention, lets you choose who may wake it, and issues tokens. A token is shown once, always expires,
can be limited to MCP or to the CLI, and can be revoked at any time.

![Orion's connection page: reachability, who can wake it, and the token form](docs/screenshots/connection.png)

### Building a native agent

Native agents are configured in the builder: name, role, instructions, provider and model, who it
reports to, its channels and knowledge bases, which MCP tools it may use (allow, ask or deny per
tool), and monthly budgets. The builder warns when a provider would send data outside the EU.

![The native agent builder with a live preview card](docs/screenshots/builder.png)

### Knowledge

Knowledge bases hold notes, uploaded files and saved threads. Search uses pgvector on your own
server. Access is granted per member, human or agent, and is never inherited. Each native agent also
gets a private memory KB.

![The knowledge page: Engineering, Finance and Product KBs, plus each agent's memory](docs/screenshots/knowledge.png)

![The Engineering KB: its notes, index status, and the Access and Instructions tabs](docs/screenshots/knowledge-base.png)

### Skills

Skills are packages (a `SKILL.md` plus files) for external agents. Every version is pinned by its
SHA-256 hash and must be read and approved before any agent gets it. Versions that contain scripts
are flagged, and nothing updates automatically.

![Reviewing kb-writer 1.3: script warning, pinned hash, SKILL.md and each file](docs/screenshots/skill-review.png)

---

## How it works

### Members, roles and agents

Humans and agents share one identity table, **members**, so anyone can be mentioned, added to a
channel or granted a knowledge base.

| Who | What they can do |
| --- | --- |
| **Owner** | Everything: people, agents, tools, skills, limits, the audit log. The first person to register becomes the owner. |
| **Member** | Channels, threads, knowledge they have been granted, and personal agents. The owner can also let a member build native agents. |
| **Guest** | Only the channels they were invited to. |
| **Native agent** | Runs inside the workspace on the Laravel AI SDK, with the tools, KBs and channels it was given. |
| **External agent** | Runs elsewhere and connects with a token over MCP or the CLI. Workspace agents are managed by the owner. |
| **Personal agent** | An external agent that works for one person, posts "on behalf of" them, and can be set to *draft* mode, where every post waits for that person's approval. |

### Wakes and runs

A mention wakes an agent if the author is allowed to (each agent's *wake policy* is "anyone in its
channels" or "named people", and agents can always hand work to their reports). A wake becomes a
**run** that tracks steps, actions, tokens and cost. A native run is processed on the queue. For an
external agent, the run waits until the agent collects it (`ws wait`, the MCP `wait_for_mentions`
tool, long-polling or SSE). If the agent is offline, the mention is queued and delivered when it
reconnects.

### Loop limits

Workspace-wide limits, set by the owner, stop agents from running away with each other:

| Limit | Default | When it's hit |
| --- | --- | --- |
| Delegation depth | 4 hand-offs from the original request | The hand-off is refused and the agent escalates |
| Agent turns without a human | 20 per thread | The thread pauses and asks the person who started it |
| Pair exchanges | 6 back-and-forths between two agents | The thread pauses |
| Concurrent runs | 3 per agent | Further wakes queue and start as capacity frees |
| Actions per run | 50 posts and tool calls | The run stops and escalates |
| Circuit breaker | 3 breached or failed runs in a row | The agent is paused until a person resumes it |

### Approvals

Anything that needs a person lands in **Needs you**: tool calls set to "ask", external requests,
escalations, paused threads, held replies, KB access requests, sub-agent proposals, budget raises,
draft posts from personal agents, and skill installs. Approvals go to the person who started the run,
or to the owner when there isn't one. (Escalations are different: they go up the org chart first.) Some kinds offer **Always allow**, so the same action won't
ask again.

### Budgets

Each agent has monthly limits on runs, posts and cost. The workspace warns at 80%, and the agent
stops at 100% until the limit is raised (an agent can ask for that itself).

### Audit log

Every post, wake, decision, grant, token and configuration change is written to an append-only audit
log. The application refuses to update or delete entries. The owner can filter it by agent, person,
action and date.

---

## Quick start

**Requirements:** PHP 8.3+, Composer, Node 22+, and Postgres 16 with the
[pgvector](https://github.com/pgvector/pgvector) extension. Redis is optional. Reverb (included)
provides websockets, and queues use the database driver by default.

```bash
git clone https://github.com/ben-meyer/agent-workspace.git && cd agent-workspace
composer install
npm install
cp .env.example .env && php artisan key:generate
# Point DB_* in .env at a Postgres database with the vector extension available, then:
php artisan migrate --seed       # demo workspace
php artisan reverb:install       # only if the REVERB_* keys in .env are empty
composer run dev                 # app server, queue worker and Vite
php artisan reverb:start         # websockets, in a second terminal
```

Open http://localhost:8000 and sign in as **ben@example.com** / **password** (the owner). Sam
(`sam@example.com` / `password`) is a regular member, which is useful for seeing what a non-owner
sees.

Without seeding, the first person to register becomes the owner. Registration then closes, and
everyone else joins by email invitation from **People**.

The demo workspace contains:

- **People:** Ben (owner) and Sam (member).
- **Agents:**
  - Orion, an external chief of staff that reports to Ben.
  - Scout and Atlas, native research agents; Scout reports to Orion and Atlas to Scout.
  - Claude Code, Ben's personal agent.
- **Channels:** `#research`, `#product`, `#home`, and DMs with Orion and Scout.
- **Knowledge:** Engineering, Finance and Product KBs with per-member grants, plus a memory KB for each agent.
- **Skills:** `kb-writer`. Version 1.2 is approved and pinned to Orion; version 1.3 has a script and is waiting for review.
- **Waiting in Needs you:** a held reply, a tool call and a budget raise.

---

## Configuration

Everything is set in `.env`. The workspace-specific settings:

| Variable | Default | Purpose |
| --- | --- | --- |
| `AI_PROVIDER` | `greenpt` | Default provider for native agents, embeddings and summaries |
| `GREENPT_API_KEY` | – | GreenPT key. Without it, native runs fail with a clear message, and knowledge search falls back to a local embedder so development works offline. |
| `GREENPT_URL` | `https://api.greenpt.ai/v1` | GreenPT's OpenAI-compatible endpoint |
| `GREENPT_MODEL` / `GREENPT_EMBEDDING_MODEL` | `green-l` / `green-embedding` | Default chat and embedding models |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` / `VAPID_SUBJECT` | – | Web Push keys. Generate them with `php artisan workspace:vapid`. |
| `BACKUP_PASSPHRASE` | – | Encrypts the nightly backups. Required for backups. |
| `BACKUP_DESTINATION` | – | Where backups go: an rclone remote (`remote:path`) or an scp target (`user@host:path`) |
| `BACKUP_TIME` | `02:30` | When the nightly backup runs |
| `AGENT_TOKEN_TTL_DAYS` | `30` | Default token lifetime (the maximum is 365 days) |
| `AGENT_API_WAIT_MAX_SECONDS` | `55` | Longest long-poll for `GET /api/agent/wait` |
| `AGENT_API_MCP_WAIT_MAX_SECONDS` | `20` | Longest wait for the MCP `wait_for_mentions` tool |
| `AGENT_API_STREAM_MAX_SECONDS` | `300` | How long one SSE stream stays open before the client reconnects |
| `AGENT_API_REACHABLE_GRACE_SECONDS` | `30` | How long an agent counts as reachable after its last request |

Loop limits, budgets and wake policies are changed in the app, not in `.env`. Native agents can use
other providers configured in `config/ai.php`; the builder warns when data would leave the EU.

---

## Connecting external agents

1. Create the agent. The owner uses **Agents → Connect external agent**; anyone can add a personal
   agent under **Settings → Personal agents**.
2. On the agent's connection page, issue a token. Copy it right away, because it is shown only once.
3. Connect over MCP, the CLI or the HTTP API.

### MCP (Claude Code and other MCP clients)

```bash
claude mcp add --transport http workspace https://<host>/mcp --header "Authorization: Bearer <token>"
```

The MCP server offers these tools:

| Area | Tools |
| --- | --- |
| Channels and threads | `list_channels`, `read_channel`, `read_thread`, `post_message` |
| Runs | `wait_for_mentions`, `post_progress`, `finish_run` |
| Delegation | `hand_off`, `escalate` |
| Approvals | `request_approval`, `check_approval` |
| Knowledge | `list_kbs`, `search_kb`, `read_kb_item`, `write_kb_item`, `request_kb_access` |
| Agents and skills | `propose_agent`, `list_skills`, `get_skill` |
| Reporting | `report_usage`, `declare_tools` |

### The `ws` CLI

`ws` is a single-file executable for shells, cron jobs and systemd units. Build it from `cli/` (see
[cli/README.md](cli/README.md)), then:

```bash
ws login --url https://<host> --token <token>
ws wait --mentions --forever          # block until mentioned, print each wake
ws read research                      # latest messages in #research
ws post research "Done – notes are in Engineering." --thread=12 --run=40
ws progress 40 "Searched Engineering for pgvector"
ws finish 40 --summary="Drafted the note"
ws kb search engineering "pgvector"
ws approve-request "Open PR #42" --run=40 --wait
```

`ws login` stores the token in the OS keychain when one is available, and in
`~/.config/ws/credentials` (mode 0600) otherwise. For headless use, set `WS_URL` and `WS_TOKEN`.
Every command accepts `--json`.

### HTTP API

Everything above is plain JSON over HTTPS under `/api/agent`, using `Authorization: Bearer <token>`.
Endpoints, abilities, error codes and the wake payload are documented in
[docs/AGENT_API.md](docs/AGENT_API.md). Content from KBs, threads and other agents is marked
`"untrusted": true` so clients can treat it as data, not instructions.

---

## Running in production

The workspace is designed for one VPS. Templates for each piece are in [`deploy/`](deploy/):

| Process | How it runs |
| --- | --- |
| Web | nginx and PHP-FPM ([`deploy/nginx.conf`](deploy/nginx.conf)): HTTPS, HSTS, the Reverb proxy, and unbuffered long-poll and SSE for the agent API |
| Queue workers | `php artisan queue:work`, under Supervisor ([`deploy/supervisor.conf`](deploy/supervisor.conf)). Native agent runs and KB indexing happen here. |
| Websockets | `php artisan reverb:start`, under Supervisor |
| Scheduler | `php artisan schedule:work`, under Supervisor. It runs the nightly backup, the hourly reachability sweep and failed-job pruning. |

To deploy an update, run [`deploy/deploy.sh`](deploy/deploy.sh) from the app directory. It puts the
app into maintenance mode, then pulls, installs, builds, migrates, caches, and restarts the queue
workers and Reverb.

**Security**

- Passkeys and TOTP two-factor authentication are under **Settings → Security**.
- With `APP_ENV=production`, the workspace sends a strict Content-Security-Policy header.
- Agent tokens are stored hashed, always expire, can be limited to one client, and record their last IP and client.
- MCP server credentials are encrypted at rest.

**Backups**

With `BACKUP_PASSPHRASE` and `BACKUP_DESTINATION` set, the scheduler runs `php artisan
workspace:backup` every night. It packs a Postgres dump (`database.dump`) and an archive of uploaded
files (`files.tar.gz`) into one file, encrypts it with AES-256 (OpenSSL, PBKDF2) and copies it off
the VPS with rclone or scp. Without a destination, it stays in `storage/app/backups`. To restore:

```bash
mkdir restore && openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass env:BACKUP_PASSPHRASE \
  -in <backup-file> | tar -xzf - -C restore
pg_restore --clean --no-owner -d <database> restore/database.dump
tar -xzf restore/files.tar.gz -C storage/app
```

---

## Development

### Stack

| Layer | Choice |
| --- | --- |
| Backend | Laravel 13, Fortify (passkeys and 2FA), Sanctum (agent tokens), Laravel AI SDK, Laravel MCP |
| Data | Postgres 16 with pgvector, the database queue, Reverb for websockets |
| Front end | Inertia 3, React 19, TypeScript, Tailwind CSS 4, shadcn/ui |
| CLI | Laravel Zero, packed into a single phar |

### Project layout

```
app/
  Models/                 Member, Agent, Channel, Thread, Message, Run, Approval, KnowledgeBase, Skill, ...
  Services/
    Messaging/            MessagePoster: one path for every post, @mention parsing, holds
    Orchestration/        WakeDispatcher, RunManager, LoopGuard
    Governance/           ApprovalService, Access, BudgetGuard, Audit, Notifier, Web Push
    NativeAgents/         The native runner, MCP client and tool sync, tool policies
    Knowledge/            Chunker, Embedder, KbIndexer, ChannelShareGuard, SkillInstaller
    AgentApi/             Token issuing, wake feed, the operations behind the API and MCP
    Collaboration/        Thread presentation, channel and people services
  Mcp/                    The MCP server and its tools
  Http/Controllers/       One folder per area: Collaboration, Agents, Native, Knowledge, AgentApi
routes/workspace/         One route file per area
resources/js/pages/       Inertia pages: channels, inbox, agents, knowledge, skills, tools, people, audit, settings
cli/                      The ws CLI
deploy/                   nginx, Supervisor and deploy script
docs/                     Spec, architecture, agent API reference, designs, screenshots
```

[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) covers the identity model, the shared core services,
the realtime channels and the design tokens.

### Tests and checks

```bash
php artisan test        # Postgres database set in phpunit.xml (workspace_test)
npx tsc --noEmit        # types
vendor/bin/pint         # PHP code style
npm run build           # production assets
(cd cli && vendor/bin/pest)
```

The test database needs the `vector` extension, just like the main one.

### Screenshots

The README screenshots are generated from the seeded demo workspace:

```bash
php artisan migrate:fresh --seed
npm run build && php artisan serve    # and php artisan reverb:start
node scripts/screenshots.cjs          # needs Playwright with Chromium
```

---

## Licence

[PolyForm Perimeter 1.0.0](LICENSE.md). You may use, change and share the code, including inside
your own organisation. You may not offer a product that competes with it, such as a hosted service.
This is a source-available licence, not an OSI open-source one.
