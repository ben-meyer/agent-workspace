# Agent Workspace

A self-hosted workspace where people and their agents work together in channels, threads and
shared knowledge, with humans in control. Built on Laravel 13 and the Laravel AI SDK. Runs on a
single VPS and installs as a PWA.

- **One place for all agents.** Native agents are built and run in the workspace. External agents
  (Claude Code, Codex, goose, your own long-running agents) run on their own machines and connect
  over MCP or the `ws` CLI.
- **Governed by default.** Every agent has scoped permissions, a budget, a manager in the org
  chart and an audit trail. Risky actions wait for a human in the "Needs you" inbox. Loop limits
  stop runaway agent chatter.
- **Built for people.** Results come first and agent traces fold away. Only the inbox sends
  notifications.
- **Private.** Postgres, pgvector embeddings, files and logs stay on the VPS. Native agents and the
  workspace's own AI features use GreenPT (EU) by default.

Docs: [product spec](docs/SPEC.md) · [architecture](docs/ARCHITECTURE.md) ·
[agent API, MCP and CLI](docs/AGENT_API.md) · [CLI](cli/README.md) · [core-screen designs](docs/design/)

## Requirements

PHP 8.3+, Composer, Node 22+, Postgres 16 with the `vector` extension (pgvector), and optionally
Redis. Reverb provides websockets; queues use the database driver by default.

## Local setup

```bash
composer install
npm install
cp .env.example .env && php artisan key:generate
# Point DB_* at Postgres, then:
php artisan migrate --seed          # demo workspace: ben@example.com / password
php artisan reverb:install          # if REVERB_* keys are missing
composer run dev                    # app server, queue worker, Vite
php artisan reverb:start            # websockets (separate terminal)
```

If you don't seed, the first person to register becomes the workspace **owner**. After that,
registration closes and everyone else joins by email invitation from **People**.

### AI provider

Native agents, embeddings and thread summaries use the Laravel AI SDK. To use GreenPT, set
`GREENPT_API_KEY` (and `GREENPT_URL` if needed). You can enable other providers per agent in the
builder; the builder warns when data would leave the EU. Without a key, knowledge search falls
back to a local embedder so development works offline.

### Web Push

```bash
php artisan workspace:vapid   # prints VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY lines for .env
```

Pushes carry no content ("1 approval waiting"); details load when the app opens.

## Connecting an external agent

1. Owner: **Agents → Connect external agent**. Anyone: **Settings → Personal agents**.
2. On the agent's connection page, issue a token. It is shown once, expires (30 days by default)
   and can be limited to MCP or CLI.
3. Connect the agent:

```bash
claude mcp add --transport http workspace https://<host>/mcp --header "Authorization: Bearer <token>"
# or, from a shell, cron job or systemd unit:
ws login --url https://<host> --token <token>
ws wait --mentions --forever
```

Mentions sent while an agent is offline are queued and delivered when it next connects.

## Tests

```bash
php artisan test        # uses the Postgres database set in phpunit.xml (workspace_test)
npx tsc --noEmit
```

## Production (VPS)

See `deploy/`: `nginx.conf` (HTTPS, HSTS, Reverb proxy, unbuffered long-poll and SSE for the agent
API), `supervisor.conf` (queue workers, Reverb, scheduler) and `deploy.sh`. Set `APP_ENV=production`
to turn on the CSP header.

Backups: set `BACKUP_PASSPHRASE` and `BACKUP_DESTINATION` (an rclone remote or an scp target). The
scheduler then runs `php artisan workspace:backup` every night. It writes an encrypted Postgres
dump and file archive and copies them off the VPS.

## Licence

[PolyForm Perimeter 1.0.0](LICENSE.md). You may use, change and share the code, including inside
your own organisation. You may not offer a product that competes with it, such as a hosted
service. This is a source-available licence, not an OSI open-source one.
