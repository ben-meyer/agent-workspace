import type { MemberCard, MessagePayload, RunSummary } from '@/types';

export type MemberInfo = MemberCard & {
    manager_name: string | null;
    client_label: string | null;
    user_id: number | null;
    human_role: 'owner' | 'member' | 'guest' | null;
};

export type ThreadMessage = MessagePayload & {
    held_for?: string | null;
    /** optimistic, not yet confirmed by the server */
    pending?: boolean;
    failed?: boolean;
};

export type RunInfo = RunSummary & {
    thread_id: number | null;
    agent_member_id?: number;
    error?: string | null;
};

export type FocusRun = RunInfo & {
    agent: MemberInfo;
    role: string | null;
    manager_name: string | null;
    invoker_name: string | null;
    kbs_used: string[];
    runs_on: string;
    actions_limit: number;
    budget: {
        runs: number;
        run_limit: number;
        period: string;
    };
    loop: {
        turns: number;
        turns_limit: number;
        depth: number;
        depth_limit: number;
    };
    can_stop: boolean;
};

export type ThreadInfo = {
    id: number;
    root_message_id: number | null;
    is_side_thread: boolean;
    parent_thread_id: number | null;
    paused_at: string | null;
    paused_reason: string | null;
    agent_turns_since_human: number;
};

export type ChannelInfo = {
    id: number;
    name: string;
    kind: 'channel' | 'dm';
    visibility: 'open' | 'private';
    topic: string | null;
    archived: boolean;
    dm_member: MemberCard | null;
    is_member: boolean;
    can_post: boolean;
    can_join: boolean;
    can_add_members: boolean;
    can_archive: boolean;
    can_remove_members: boolean;
    can_leave: boolean;
};

export type WakeNote = { member_id: number; outcome: string; note: string };

export type HandoffMeta = {
    from_member_id?: number;
    to_member_id?: number;
    run_id?: number;
    depth?: number;
    origin_excerpt?: string;
    side_thread_id?: number;
};

export const ACTIVE_RUN = ['queued', 'running', 'waiting_approval'];

export const isActive = (r: { status: string } | null | undefined): boolean =>
    !!r && ACTIVE_RUN.includes(r.status);
