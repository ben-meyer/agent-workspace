import type { MemberCard } from '@/types';

export type KbCard = {
    id: number;
    slug: string;
    name: string;
    description: string | null;
    instructions: string | null;
    allow_quoting: boolean;
    is_memory: boolean;
    memory_agent: MemberCard | null;
    items_count: number;
    access: 'read' | 'write' | null;
    updated_at: string | null;
    pending_requests?: number;
};

export type KbItemRow = {
    id: number;
    kb_id: number;
    kind: 'file' | 'note' | 'thread' | 'doc';
    title: string;
    size: number;
    mime: string | null;
    has_file: boolean;
    index_status: 'pending' | 'indexing' | 'indexed' | 'failed' | 'not_searchable';
    indexed_at: string | null;
    source_thread_id: number | null;
    created_by: MemberCard | null;
    updated_by: MemberCard | null;
    created_at: string | null;
    updated_at: string | null;
    body: string | null;
};

export type SearchResult = {
    item_id: number;
    kb_id: number;
    kb: string;
    kb_slug: string;
    title: string;
    kind: string;
    excerpt: string;
    score: number;
};

export type GrantRow = {
    id: number;
    member: MemberCard;
    role: string;
    access: 'read' | 'write';
    is_creator: boolean;
};

export type AccessRequest = {
    id: number;
    member: MemberCard;
    access: 'read' | 'write';
    reason: string | null;
    created_at: string | null;
};
