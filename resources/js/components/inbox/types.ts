import type { ApprovalCard } from '@/types';

export type InboxApproval = ApprovalCard & {
    agent_name: string | null;
    run_id: number | null;
    link: string | null;
    context: {
        steps?: { label: string; kind: string; status: string }[];
        actions_count?: number;
        started_at?: string;
    } | null;
};

export type Decision = {
    decision: string;
    label: string;
    extra?: Record<string, string>;
    tone: 'primary' | 'secondary' | 'danger';
};

export const KIND_LABELS: Record<string, string> = {
    tool_call: 'Tool call',
    external_request: 'Approval request',
    escalation: 'Escalation',
    paused_thread: 'Paused thread',
    kb_share: 'Held reply',
    kb_access: 'KB access',
    agent_proposal: 'New agent',
    budget_raise: 'Budget',
    draft_post: 'Draft',
    skill_install: 'Skill install',
};

export const kindLabel = (k: string) => KIND_LABELS[k] ?? k.replace(/_/g, ' ');

/** The buttons for a pending card, in display order. The first is "a", the one with tone danger/secondary-deny is "d". */
export function decisionsFor(a: InboxApproval): { primary: Decision; deny: Decision; others: Decision[] } {
    switch (a.kind) {
        case 'escalation':
            return {
                primary: { decision: 'approve', label: 'Resume', tone: 'primary' },
                deny: { decision: 'deny', label: 'Stop', tone: 'secondary' },
                others: [],
            };
        case 'paused_thread':
            return {
                primary: { decision: 'approve', label: 'Resume', tone: 'primary' },
                deny: { decision: 'deny', label: 'Keep paused', tone: 'secondary' },
                others: [],
            };
        case 'kb_access': {
            const requested = a.payload?.access === 'write' ? 'write' : 'read';
            const other = requested === 'write' ? 'read' : 'write';

            return {
                primary: {
                    decision: 'approve',
                    label: `Grant ${requested}`,
                    extra: { access: requested },
                    tone: 'primary',
                },
                deny: { decision: 'deny', label: 'Deny', tone: 'secondary' },
                others: [
                    {
                        decision: 'approve',
                        label: `Grant ${other} instead`,
                        extra: { access: other },
                        tone: 'secondary',
                    },
                ],
            };
        }
        case 'kb_share':
            return {
                primary: { decision: 'grant', label: 'Grant access', tone: 'primary' },
                deny: { decision: 'cancel', label: 'Cancel', tone: 'secondary' },
                others: [{ decision: 'post_anyway', label: 'Post anyway', tone: 'secondary' }],
            };
        case 'draft_post':
            return {
                primary: { decision: 'approve', label: 'Send', tone: 'primary' },
                deny: { decision: 'deny', label: 'Discard', tone: 'secondary' },
                others: [],
            };
        default:
            return {
                primary: { decision: 'approve', label: 'Approve', tone: 'primary' },
                deny: { decision: 'deny', label: 'Deny', tone: 'secondary' },
                others: a.can_always_allow
                    ? [
                          {
                              decision: 'always_allow',
                              label: `Always allow this for ${a.agent_name ?? 'this agent'}`,
                              tone: 'secondary',
                          },
                      ]
                    : [],
            };
    }
}
