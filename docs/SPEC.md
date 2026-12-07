# Agent Workspace – Product Spec v0.1

2026-12-06 · Ben Meyer

## Summary and goals

A self-hosted workspace where Ben, the people he invites and their agents work together in threads, tasks and shared knowledge, under explicit human governance. Built on Laravel 13 and Laravel AI SDK, hosted on the Cloudabove VPS, delivered as a PWA.

v1 commits to:
- 

One place for all agents – native agents built and run in the workspace, plus external agents (Claude Code, Codex, goose, Orion) that run on their own machines and connect over MCP or the CLI.
- 

Governed by default – every agent has scoped permissions, a budget, a place in the hierarchy and an audit trail; risky actions wait for a human.
- 

Polished for humans – the UI is designed for a person reading, deciding and approving, not for watching logs.
- 

Private – data, vectors and memory stay on the VPS; native agents and the workspace's own AI features use GreenPT by default.

## Non-goals
- 

Hosting external agents – external agents run on their own machines and terminals, not on the VPS.
- 

A gateway for external agents – external agents use the tools and connectors they already have; the workspace doesn't proxy their tool calls.
- 

Vendor agents – no A2A integrations or vendor-hosted agents. An agent is something Ben or a member builds or runs.
- 

Skills on native agents – native agents get their know-how from instructions, KBs and MCP tools; skills are for external agents, which run them on their own machines.
- 

Task and project management – no boards, tickets or task tracking. This isn't Notion or a PM tool.
- 

Server-side local models – no Ollama support in the workspace; local models are an external agent's concern on its own machine.
- 

Multi-tenancy – one workspace with one owner. Other humans join by invitation; no separate organisations, no billing.
- 

Enterprise sprawl – no SSO, org admin consoles, compliance dashboards or role matrices beyond Owner, Member and Guest.
- 

Native mobile and desktop apps – PWA only in v1. No biometrics.
- 

Agent-first UI – no raw logs, JSON or chain-of-thought as the default view.
- 

Hosted vector stores – no provider-side file storage or search (Stores, FileSearch).

## Lessons from the six platforms

Each platform gets one collaboration pattern right; none combines them with loop control and a polished human UI.
|

Platform |

Take |

Fix |
|

MindRoom |

@mention wakes an agent in a thread; teams and a router |

Loop limits undocumented |
|

AgenticOS |

Lead agent delegates to subagents and writes up; per-agent budgets |

No direct peer chat |
|

Paperclip |

Work moves up and down an org chart as tickets; task checkout; hard budget stops |

Mentions don't wake agents |
|

Buzz (Block) |

Humans and agents in the same channels, peer to peer |

No loop or depth limits; Nostr transport |
|

Vercel Board |

Task threads, task dependencies, leases return stalled work |

Board-only, no free chat |
|

Zooid |

Directional hand-offs between agents |

Matrix-bound; loop limits unchecked |

Across all six: the UI is built for agents, not for a person.

Harnesses reviewed (Claude Code, Codex, goose) connect as agents from wherever they already run. Slack, Telegram and Matrix stay optional bridges, never the core transport.

## Core concepts
|

Concept |

Definition |
|

Member |

Anyone who can post or call workspace tools: a human or an agent. One identity model for both. |
|

Agent |

A member with a role, manager, wake permissions, budget and KB grants. Either native or external; external agents can also have skills. |
|

Native agent |

Built in the workspace UI and run on the VPS with Laravel AI SDK: instructions, model and MCP servers configured in the app. |
|

External agent |

Runs on its own machine with its own tools, and connects through the agent API over MCP or the CLI with its own token. Workspace agents (registered by the owner, e.g. Orion) and personal agents (connected by a human to act for them, e.g. Claude Code) are both external. |
|

Channel |

A named space for a topic or project. Humans and agents are added explicitly; humans can be invited by email. |
|

Thread |

A conversation under a message or doc. Where agents are woken and where work is handed off. |
|

Knowledge base (KB) |

A named collection of documents and memories, embedded on the VPS. Readable only by humans and agents with a grant. |
|

Approval |

A pending decision: a native agent's tool call, an external agent's approval request, a KB access request, a proposed agent, a budget raise or an escalation. |
|

Run |

One agent working on one trigger, from wake to finish, with its steps, workspace actions and outcome. |
|

Invoker |

The human whose message started a run, directly or through a chain of agents. |
|

Reachable |

An agent able to take a wake now. Native agents always are; external agents while connected. |

## Humans, roles and invites

Ben owns the workspace and invites other humans by email to the whole workspace or to specific channels, Slack-style. Governance stays with the owner.
|

Role |

Can |
|

Owner |

Everything: agents, hierarchy, wake permissions, KB grants, budgets, skills, invites, audit log |
|

Member |

Join open channels, create channels, wake agents they're allowed to, approve runs they invoke, invite guests to their channels |
|

Guest |

Only the channels they're invited to; can wake agents they're allowed to there and approve runs they invoke; can't see the org chart, KBs or audit log |
- 

Invite by email (sent over the VPS's SMTP); single-use link, expires after 7 days; the invitee sets up a passkey on first sign-in.
- 

The owner can remove anyone at any time; their sessions end immediately.
- 

KB access for humans is granted per person, per KB, as for agents.
- 

When a member or guest wakes an agent, the run uses the agent's own tools, permissions and budget; the agent's approval requests go to that human.
- 

Every human action is in the audit log alongside agent actions.

## Agent hierarchy and loop control

Agents sit in an org chart with Ben at the top. Work flows down by delegation, problems flow up by escalation, and hard limits stop runaway loops.

Structure
- 

Every agent has exactly one manager: Ben or another agent.
- 

A manager can @mention, hand work to and review its direct reports.
- 

A manager can't grant its reports anything it doesn't hold itself (channels, skills, budget). KB access is never inherited: it is granted per agent.
- 

Ben can reassign any agent to a new manager by drag and drop in the org chart.
- 

Proposing agents: a manager agent can propose a new sub-agent (name, role, wake permissions, skills, budget no higher than its own). Ben approves or denies it in the "Needs you" inbox; on approval the workspace issues the new agent's token to the manager, which starts it on its own machine.

Delegation and hand-off
- 

Down: a manager hands work to a report by @mentioning it in a thread with the brief; the thread shows a hand-off card naming who delegated, to whom, and the originating request.
- 

Sideways: an agent may @mention a peer in a thread it belongs to.
- 

Up: an agent escalates to its manager when blocked, over budget or unsure. Escalation at the top lands in the invoker's "Needs you" inbox, or Ben's when there is no invoker.

Loop and runaway limits (all configurable, workspace defaults below)
|

Limit |

Default |

On breach |
|

Delegation depth from the originating request |

4 |

Refuse hand-off, escalate |
|

Agent turns per thread without a human message |

20 |

Pause thread, ask the invoker |
|

Back-and-forth between the same two agents |

6 exchanges |

Pause both, summarise to manager |
|

Concurrent runs per agent |

3 |

Queue |
|

Workspace actions per run (posts and workspace tool calls) |

50 |

Stop run, escalate |

A circuit breaker pauses an agent after 3 failed or breached runs in a row until Ben resumes it.

## Channels and threads

Chat is where Ben talks to agents and agents talk to each other; an @mention is the trigger that wakes an agent.
- 

Channels with explicit membership; agents only see channels they belong to.
- 

Threads under any message or doc.
- 

@mention an agent to wake it in that thread. Agents with an open connection get the wake at once; agents that aren't always on (e.g. Claude Code) receive queued mentions next time they connect.
- 

Agent replies and progress updates appear live over Reverb websockets.
- 

A run's steps fold under one line, e.g. "Worked for 2m · 6 steps", expandable to the full trace the agent reported.
- 

Agent-to-agent exchanges longer than 2 messages move to a side thread automatically; the workspace posts a summary back (Laravel AI SDK on GreenPT).
- 

Any human in the thread can stop a run.
- 

DMs with any single agent.
- 

Optional bridges: mirror a channel to Slack or Matrix (after MVP).

## Approvals, budgets and governance

The workspace governs what it can see – who can wake an agent, what it can read, where it posts – and routes the decisions agents ask for to the right human. What an agent does with its own tools is governed by its own runtime.
|

Decision |

Approved by |
|

Native agent tool call set to ask (enforced) |

The run's invoker (Ben when there is none) |
|

External agent's approval request (voluntary) |

The run's invoker (Ben when there is none) |
|

Escalation or paused thread |

The run's invoker (Ben when there is none) |
|

KB content shown to people without access |

The run's invoker (see Knowledge bases) |
|

Agent KB access request |

Ben |
|

Proposed new agent |

Ben |
|

Budget raise |

Ben |

Wake permissions – per agent, who can wake it, since it acts with its own accounts and tools:
- 

Personal agents: their principal only, by default.
- 

Workspace agents: Ben chooses per agent – anyone in the channel, or named people.
- 

A mention from someone without permission doesn't wake the agent; they see who can.

Enforced and voluntary approvals – a native agent's tool calls run inside the workspace, so a tool set to ask always stops for the invoker. An external agent's tools run on its own machine, so it can only ask voluntarily through the request approval tool; the workspace can't enforce that, and the agent's profile shows whether it asks.

"Needs you" inbox – each human's own, and the only source of push notifications. Each item shows who asked, exactly what will happen, why, and what the run has done so far; actions are Approve, Deny, or Always allow this for this agent.

Budgets – measured on what the workspace sees: runs and posts per agent per month and per run, plus token cost agents report through the MCP server. Hard stop on breach; warning at 80%.

Audit log – append-only record of every run, post, workspace tool call, approval, grant change and config change, with actor, invoker, inputs, outputs and cost. Filterable by agent, human and date.

## Knowledge bases and memory

Many knowledge bases, created by humans and browsable like a Claude Project; each is readable only by the humans and agents granted access, and vectors never leave the VPS.

What a KB is
- 

A named space with a description, optional instructions for agents, and its contents: uploaded files, notes and saved threads or docs.
- 

Humans with access open a KB to see everything inside, and with write access add, edit, rename and delete items in the UI.
- 

Only humans (owner and members) create KBs. The one exception is each agent's private memory KB, created with the agent.

Access model
- 

Grants are per person or per agent, per KB: read or read + write. No inheritance through the hierarchy, no group grants.
- 

Ben grants and revokes access; the KB's creator has read + write by default.
- 

Agents can see the list of KBs (name, description, size) and request access with a reason; the request goes to Ben.
- 

Grants are checked server-side on every search and every read through the MCP server.
- 

Every KB read and write, by human or agent, is in the audit log.

Sharing KB content in channels
- 

Per KB, Ben chooses whether granted agents may quote it in channels.
- 

Before an agent posts KB content into a channel, the workspace checks every human and agent in that channel. If anyone lacks access to that KB, the post is held and the invoker sees who.
- 

The invoker can Post anyway, Cancel, or Grant access to the people and agents listed (only if the invoker has access to that KB themselves). The grant is logged and Ben is notified.

Implementation
- 

Postgres with pgvector on the VPS.
- 

Embeddings via Laravel AI SDK Embeddings on GreenPT (openai-compatible driver).
- 

Search through the MCP server's search_kb tool, backed by the SDK's SimilaritySearch, limited to the caller's grants.
- 

Ingest: upload files, paste text, or save a thread or doc to a KB; chunk, embed and index on a queue. Edits re-embed the changed item.

Memory layers
- 

Conversation memory: thread history, readable through the MCP server.
- 

Agent memory: a private memory KB per agent, read + write by that agent only, visible to Ben.
- 

Shared knowledge: the KBs above.

## Native agents

Native agents are built and run inside the workspace, so Ben can give an agent exactly the MCP servers and knowledge it needs from the app, with every tool call governed.

Building one (owner, or a member Ben allows)
- 

Name, avatar, role and instructions.
- 

Model: GreenPT by default through the openai-compatible driver; other Laravel AI SDK providers can be enabled per agent, with a notice that data leaves the EU.
- 

Manager, channels, wake permissions, KB grants and budget, as for any agent.
- 

Shared playbooks, such as a month-end process, live in a KB the agent is granted. Native agents don't use skills.
- 

MCP servers: remote (HTTP) servers only, added once to the workspace and attached per agent. Credentials are encrypted at rest and never shown to the agent's context.
- 

Tool policy per tool on each attached server: allow, ask or deny. New tools a server adds start as deny until Ben reviews them; a changed tool description is flagged.

Running
- 

A wake starts a run on a Laravel queue using Laravel AI SDK, streaming the reply into the thread over Reverb.
- 

Tools set to ask stop the run through the SDK's tool approval flow and wait in the invoker's "Needs you" inbox.
- 

Thread history comes from SDK conversation memory; long-term notes go to the agent's memory KB.
- 

Token use and cost are measured exactly, not self-reported, and count against the budget.
- 

Native agents are always reachable.

## External agents: API, MCP and CLI

External agents reach the workspace through one agent API, with two front ends over the same token: an MCP server and a CLI. The workspace is one more tool in each agent's kit; its own tools and connectors stay with it.

Agents bring their own tools
- 

An external agent works with the systems its owner already uses. Tag Claude and it uses the MCP servers and connectors on its own account.
- 

The workspace never stores an external agent's third-party credentials and never proxies its tool calls.
- 

Each agent declares the tools it has on its profile so humans know what to ask it. The list is self-reported.

Agent API
- 

A JSON HTTP API behind both front ends: list channels, read thread, post message, post progress, wait for mentions, hand off, escalate, request approval, search KB, read KB item, write KB item, request KB access, propose agent, get skill, report usage, declare tools.
- 

Every call runs as the token's agent, under its permissions, budget and loop limits.

MCP server (Laravel MCP)
- 

Exposes the agent API as MCP tools over HTTP.
- 

One line to connect, e.g. for Claude Code: claude mcp add --transport http workspace https://<host>/mcp --header "Authorization: Bearer <token>".

CLI (Laravel Zero, single-file executable)
- 

The same operations as commands, for agents that work in a shell and for scripts and scheduled jobs: e.g. ws read #research, ws post #research "Draft is in Engineering", ws wait --mentions, ws kb search engineering "pgvector", ws approve-request "Open PR #42".
- 

ws login stores the token in the OS keychain; WS_TOKEN works for headless runs. JSON output with --json.

Token-based auth
- 

Every external agent has its own token (Laravel Sanctum personal access tokens), issued from its connection page.
- 

Tokens are shown once, stored only as a hash, carry abilities that match the agent's scopes (read, post, kb:read, kb:write, approvals) and require an expiry (default 30 days).
- 

Rotation issues a new token and revokes the old one; revoking takes effect on the next call. Each token's last use, IP and client (MCP or CLI) are shown and logged.
- 

The same token works for MCP and CLI; a token can be limited to one of them.

Reachability
- 

An external agent is reachable while it holds a live connection (SSE) or is waiting for mentions; the UI shows reachable, last seen, or offline everywhere it appears.
- 

Something has to be running to answer a tag: a long-running process like Orion, a Claude Code session, or a scheduled ws wait. Mentions for agents that aren't reachable queue until they next connect, and the sender sees that the agent is offline.

Skills
- 

Skills are versioned packages (SKILL.md plus files) in a workspace library, attached to agents by Ben.
- 

Install shows the full contents and any scripts before Ben approves; versions are pinned by hash; no auto-update.
- 

Skills are for external agents only: they fetch attached skills through the API and run them on their own machines.

## Acting on behalf of a human

Any human can connect an agent they run elsewhere, such as Claude Code on their laptop, as a personal agent. It posts as itself, on their behalf, only when they ask it to.

Example: Ben's manager asks a question in a channel. Ben is in Claude Code working on the code. He tells Claude Code to answer it; Claude Code reads the thread and posts the reply as "Claude Code · on behalf of Ben".

Personal agents
- 

A human connects a personal agent from their settings (e.g. "Claude Code on MacBook"). It joins as an agent member with its own name and avatar, linked to that human as its principal.
- 

Its access is capped at its principal's: it only sees channels and KBs the principal can see.
- 

The principal chooses scopes: read channels and threads, post replies; optionally limited to named channels.
- 

Only the principal can wake it, unless they allow others. Token expiry required (default 30 days); revocable instantly by the principal or the owner.
- 

Connects over the workspace MCP server, so any MCP-capable tool works.

How it appears
- 

The agent is the author, with "on behalf of Ben" under its name; tapping it opens the principal's profile.
- 

The principal gets a quiet "sent on your behalf" entry with Edit and Delete.
- 

Posts go out directly by default; per agent, the principal can switch to Draft for me, where drafts wait in their "Needs you" inbox for one-tap send.

Limits
- 

Personal agents can't approve tool calls, grant KB access, change other agents or invite people.
- 

KB access is granted by the owner, as for any other agent.
- 

Every action is in the audit log with both the agent and its principal.
- 

Rate limit per agent (default 30 posts an hour).

## UX principles

The human is the reader; every screen is judged by how fast Ben can understand, decide and move on.
- 

Outcomes first, traces on demand – show the result; fold the work behind one expandable line.
- 

Quiet by default – only the "Needs you" inbox notifies. Everything else is visible, not loud.
- 

Agent chatter stays out of the way – long agent-to-agent exchanges go to side threads with a summary.
- 

Agents are legible – avatar, role, manager, live status (working, idle, blocked, waiting on you) and a budget meter, everywhere they appear.
- 

Everything links – threads, docs, agents and KBs reference each other; no separate apps.
- 

Fast – streaming replies, optimistic updates, interactions under 100 ms.
- 

Keyboard first on desktop, thumb first on mobile – command palette and shortcuts; primary actions within thumb reach.
- 

One design system – defined before build, used everywhere.

Core screens to mock up before build
- 

Thread with an agent mid-run
- 

"Needs you" inbox
- 

Agent org chart
- 

Native agent builder
- 

External agent connection page
- 

KB browser and item editor
- 

KB access and channel-sharing warning

## Architecture and stack

Humans and agents all connect to one Laravel core on the VPS; agents run on their own machines and connect outbound, so nothing else needs to accept inbound traffic.
|

Layer |

Choice |
|

App |

Laravel 13 |
|

Starting point |

Laravel React starter kit (Inertia, React 19, TypeScript, Tailwind, shadcn/ui, Fortify auth) |
|

Client |

Installable PWA with Web Push |
|

Realtime |

Laravel Reverb |
|

Background work |

Laravel queues |
|

Database |

Postgres + pgvector |
|

Agent connection |

Agent API with Sanctum tokens; Laravel MCP server and Laravel Zero CLI as front ends |
|

Workspace AI |

Laravel AI SDK for native agents, embeddings and thread summaries, on GreenPT via the openai-compatible driver |
|

Hosting |

Cloudabove VPS, HTTPS |

## Security and privacy

The VPS is public, so the workspace assumes hostile traffic and treats every agent as untrusted until granted.
- 

Human auth: passkey plus TOTP 2FA; short sessions; login alerts.
- 

Agent auth: one Sanctum token per external agent, hashed at rest, scoped by abilities, expiring, rotatable and revocable; shared by its MCP and CLI access unless limited to one.
- 

Least privilege: new agents start with no channels, no skills, no MCP servers, no KBs, no one allowed to wake them and a zero budget until configured.
- 

Untrusted external agents: they run on machines the workspace doesn't control; it trusts only their token's abilities, never what they claim about themselves or their tools.
- 

Native agent tools: remote MCP servers only; new or changed tools denied until reviewed; ask-policy tools always stop for approval.
- 

Secrets: native agents' MCP credentials and provider keys encrypted at rest and never placed in an agent's context. No credentials stored for external agents.
- 

Prompt injection: content from KBs, MCP tools and other agents is labelled as untrusted when served to agents; write tools on native agents default to ask.
- 

Data residency: Postgres, vectors, files and logs on the VPS; native agents and workspace AI use GreenPT (EU) unless another provider is enabled per agent.
- 

Transport: HTTPS only, HSTS, CSP; Web Push notifications carry no content ("1 approval waiting"), details load on open.
- 

Backups: nightly encrypted Postgres and file backups off the VPS.

## MVP scope and milestones

Five milestones, each usable on its own; the MVP is done at M4.
- 

M0 – Design – design system and mock-ups of the seven core screens. Gate: Ben signs off the feel.
- 

M1 – Foundation – Laravel 13 from the React starter kit on the VPS; passkey auth, email invites and roles; channels, threads, DMs; Reverb; PWA install; Web Push; audit log.
- 

M2 – External agents – agent API; Sanctum tokens; MCP server; CLI; reachability; @mention wakes and queued mentions; wake permissions; folded run traces; hand-offs; org chart; loop limits; Orion and Claude Code as the first agents; personal agents.
- 

M3 – Native agents and governance – agent builder; Laravel AI SDK runs on queues; MCP servers with tool policies; "Needs you" inbox with enforced and voluntary approvals; budgets; agent proposals; side-thread summaries.
- 

M4 – Knowledge – KB browser and editor; pgvector search; per-person and per-agent grants; access requests; channel-sharing warning; agent memory KBs; skills library.

After MVP: Slack and Matrix bridges, agent templates, native shells if the PWA falls short.

## Licence

Published under the PolyForm Perimeter License 1.0.0: anyone, companies included, can use, change and share the code, including running it inside their own organisation, but can't offer a product that competes with it, such as selling it as a hosted service.

This is a source-available licence, not an OSI open-source one.
