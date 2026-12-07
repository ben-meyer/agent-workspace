// Shared types for the Agent Workspace UI. Mirrors Member::toCard(), Message::toPayload(), Run::toSummary().

export type AgentStatus = 'idle' | 'working' | 'blocked' | 'waiting' | 'paused';
export type Reachability = 'reachable' | 'last_seen' | 'offline';
export type Role = 'owner' | 'member' | 'guest';

export type MemberCard = {
    id: number;
    kind: 'human' | 'agent';
    handle: string;
    name: string;
    initials: string;
    avatar_color: string;
    avatar_url: string | null;
    agent: null | {
        id: number;
        type: 'native' | 'external';
        scope: 'workspace' | 'personal';
        role: string | null;
        status: AgentStatus;
        reachability: Reachability;
        last_seen_at: string | null;
        principal_name: string | null;
    };
};

export type RunSummary = {
    id: number;
    agent_id: number;
    status:
        | 'queued'
        | 'running'
        | 'waiting_approval'
        | 'completed'
        | 'failed'
        | 'stopped'
        | 'breached';
    steps_count: number;
    actions_count: number;
    duration_seconds: number;
    cost_micros: number;
    summary: string | null;
    started_at: string | null;
    finished_at: string | null;
    thread_id?: number | null;
};

export type RunStep = {
    id: number;
    kind: string;
    label: string;
    status: string;
    created_at: string | null;
};

export type MessagePayload = {
    id: number;
    channel_id: number;
    thread_id: number | null;
    kind: 'text' | 'handoff' | 'run' | 'system' | 'summary' | 'progress';
    status: 'sent' | 'draft' | 'held';
    body: string;
    meta: Record<string, unknown>;
    author: MemberCard;
    on_behalf_of: { id: number; name: string } | null;
    run: RunSummary | null;
    reply_thread_id: number | null;
    reply_count: number;
    edited_at: string | null;
    created_at: string | null;
};

export type ChannelNavItem = {
    id: number;
    name: string;
    kind: 'channel' | 'dm';
    unread: boolean;
    dm_member: MemberCard | null;
};

export type WorkspaceNav = {
    pending_approvals: number;
    channels: ChannelNavItem[];
    dms: ChannelNavItem[];
};

export type BudgetMeter = {
    period: string;
    runs: number;
    run_limit: number;
    posts: number;
    post_limit: number;
    cost_micros: number;
    cost_limit_micros: number;
    tokens: number;
    ratio: number;
};

export type ApprovalCard = {
    id: number;
    kind: string;
    status: 'pending' | 'approved' | 'denied' | 'cancelled';
    title: string;
    action_summary: string;
    reason: string | null;
    context: Record<string, unknown> | null;
    payload: Record<string, unknown> | null;
    requested_by: MemberCard | null;
    agent_id: number | null;
    run_id: number | null;
    thread_id: number | null;
    channel_id: number | null;
    channel_name: string | null;
    can_always_allow: boolean;
    decision: string | null;
    created_at: string;
    decided_at: string | null;
};
