import type { AgentStatus, BudgetMeter, MemberCard, Reachability } from '@/types';

export type OrgNode = {
    id: number;
    member: MemberCard;
    type: 'native' | 'external';
    scope: 'workspace' | 'personal';
    role: string | null;
    principal_name: string | null;
    status: AgentStatus;
    paused_reason: string | null;
    reachability: Reachability;
    last_seen_at: string | null;
    budget_ratio: number;
    runs: number;
    run_limit: number;
    pending_approvals: number;
    parent_member_id: number | null;
    manager_name: string | null;
    asks_for_approval: boolean;
    declared_tools_count: number;
};

export type ManagerOption = { member_id: number; name: string; kind: 'human' | 'agent' };

export type PersonOption = {
    member_id: number;
    name: string;
    role: string;
    initials: string;
    avatar_color: string;
};

export type AgentProfile = {
    id: number;
    member: MemberCard;
    type: 'native' | 'external';
    scope: 'workspace' | 'personal';
    role: string | null;
    description: string | null;
    status: AgentStatus;
    paused_reason: string | null;
    consecutive_failures: number;
    reachability: Reachability;
    last_seen_at: string | null;
    client_label: string | null;
    manager: { member_id: number; name: string; agent_id: number | null } | null;
    principal: { id: number; name: string; member_id: number | null } | null;
    asks_for_approval: boolean;
    declared_tools: string[];
    wake_policy: 'principal' | 'channel' | 'named';
    wake_member_ids: number[];
    post_mode: 'direct' | 'draft';
    allowed_channel_ids: number[] | null;
    scopes: string[];
    budget: BudgetMeter;
    limits: {
        monthly_run_limit: number;
        monthly_post_limit: number;
        monthly_cost_usd: number;
        per_run_action_limit: number;
        posts_per_hour: number;
    };
    loop_limits: { label: string; value: number; hint: string }[];
    channels: { id: number; name: string }[];
    kb_grants: { kb_id: number; name: string; access: 'read' | 'write' }[];
    skills: { id: number; name: string | null; slug: string | null; version: string }[];
    runs: {
        id: number;
        status: string;
        excerpt: string;
        summary: string | null;
        channel_id: number | null;
        channel_name: string | null;
        thread_id: number | null;
        duration_seconds: number;
        steps_count: number;
        cost_micros: number;
        started_at: string | null;
    }[];
    reports: { id: number; member: MemberCard; role: string | null }[];
    pending_approvals: number;
    token_count: number;
};
