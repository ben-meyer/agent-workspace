export type Policy = 'allow' | 'ask' | 'deny';

export type BuilderTool = {
    id: number;
    name: string;
    description: string | null;
    previous_description: string | null;
    review_status: 'new' | 'changed' | 'reviewed' | 'removed';
    kind: string;
    suggested: Policy;
};

export type BuilderProps = {
    agent: null | {
        id: number;
        name: string;
        handle: string;
        avatar_color: string;
        role: string | null;
        instructions: string | null;
        provider: string;
        model: string | null;
        status: string;
        manager_member_id: number | null;
        channel_ids: number[];
        wake_policy: 'channel' | 'named';
        wake_member_ids: number[];
        kb_grants: { kb_id: number; access: 'read' | 'write' }[];
        monthly_run_limit: number;
        monthly_post_limit: number;
        monthly_cost_usd: number;
        per_run_action_limit: number;
        mcp_server_ids: number[];
        tool_policies: Record<string, Policy>;
    };
    options: {
        providers: { id: string; label: string; eu: boolean; default_model: string | null }[];
        managers: { member_id: number; name: string; kind: string }[];
        channels: { id: number; name: string }[];
        members: { id: number; name: string; kind: string }[];
        kbs: { id: number; name: string }[];
        mcp_servers: { id: number; name: string; tools: BuilderTool[] }[];
        suggested_budget: {
            monthly_run_limit: number;
            monthly_post_limit: number;
            monthly_cost_usd: number;
            per_run_action_limit: number;
        };
    };
    can: { grant_kbs: boolean; manage_servers: boolean };
    owner_member_id: number | null;
};

export const AVATAR_COLORS = ['#2B59FF', '#7A4E9C', '#2F4B7C', '#8A5A12', '#1F7A4D', '#9A2B1F', '#0E7490', '#4B5563'];

export const slugify = (s: string) =>
    s
        .toLowerCase()
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 64);
