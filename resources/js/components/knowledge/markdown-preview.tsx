import { Fragment, type ReactNode } from 'react';

/**
 * Tiny, dependency-free markdown preview (headings, lists, quotes, code, bold, italic, inline code, links).
 * Everything is rendered as React nodes, never as HTML, so untrusted KB text can't inject markup.
 */
export function MarkdownPreview({ source }: { source: string }) {
    const lines = source.replace(/\r\n/g, '\n').split('\n');
    const out: ReactNode[] = [];
    let i = 0;
    let key = 0;

    while (i < lines.length) {
        const line = lines[i];
        if (/^```/.test(line)) {
            const code: string[] = [];
            i++;
            while (i < lines.length && !/^```/.test(lines[i])) {
                code.push(lines[i++]);
            }
            i++;
            out.push(
                <pre key={key++} className="overflow-x-auto rounded-lg bg-hover p-3 text-[13px]">
                    <code>{code.join('\n')}</code>
                </pre>,
            );
            continue;
        }
        const heading = /^(#{1,4})\s+(.*)$/.exec(line);
        if (heading) {
            const level = heading[1].length;
            const cls = ['text-xl', 'text-lg', 'text-base', 'text-sm'][level - 1];
            out.push(
                <p key={key++} className={`font-display font-semibold ${cls}`}>
                    {inline(heading[2])}
                </p>,
            );
            i++;
            continue;
        }
        if (/^\s*([-*]|\d+\.)\s+/.test(line)) {
            const ordered = /^\s*\d+\./.test(line);
            const items: string[] = [];
            while (i < lines.length && /^\s*([-*]|\d+\.)\s+/.test(lines[i])) {
                items.push(lines[i++].replace(/^\s*([-*]|\d+\.)\s+/, ''));
            }
            const Tag = ordered ? 'ol' : 'ul';
            out.push(
                <Tag key={key++} className={`${ordered ? 'list-decimal' : 'list-disc'} flex flex-col gap-1 pl-5`}>
                    {items.map((t, n) => (
                        <li key={n}>{inline(t)}</li>
                    ))}
                </Tag>,
            );
            continue;
        }
        if (/^>\s?/.test(line)) {
            const quote: string[] = [];
            while (i < lines.length && /^>\s?/.test(lines[i])) {
                quote.push(lines[i++].replace(/^>\s?/, ''));
            }
            out.push(
                <blockquote key={key++} className="border-l-2 border-line-strong pl-3 text-ink-3">
                    {inline(quote.join(' '))}
                </blockquote>,
            );
            continue;
        }
        if (line.trim() === '') {
            i++;
            continue;
        }
        const para: string[] = [];
        while (
            i < lines.length &&
            lines[i].trim() !== '' &&
            !/^(```|#{1,4}\s|>\s?|\s*([-*]|\d+\.)\s+)/.test(lines[i])
        ) {
            para.push(lines[i++]);
        }
        out.push(
            <p key={key++} className="whitespace-pre-wrap">
                {inline(para.join('\n'))}
            </p>,
        );
    }

    return <div className="flex flex-col gap-3 text-sm leading-relaxed text-ink">{out}</div>;
}

function inline(text: string): ReactNode {
    const parts: ReactNode[] = [];
    const re = /(`[^`]+`)|(\*\*[^*]+\*\*)|(\*[^*\n]+\*)|(\[[^\]]+\]\((https?:\/\/[^)\s]+)\))/g;
    let last = 0;
    let m: RegExpExecArray | null;
    let k = 0;
    while ((m = re.exec(text))) {
        if (m.index > last) {
            parts.push(text.slice(last, m.index));
        }
        const tok = m[0];
        if (m[1]) {
            parts.push(
                <code key={k++} className="rounded bg-hover px-1 py-0.5 text-[13px]">
                    {tok.slice(1, -1)}
                </code>,
            );
        } else if (m[2]) {
            parts.push(<strong key={k++}>{tok.slice(2, -2)}</strong>);
        } else if (m[3]) {
            parts.push(<em key={k++}>{tok.slice(1, -1)}</em>);
        } else {
            const label = tok.slice(1, tok.indexOf(']('));
            parts.push(
                <a key={k++} href={m[5]} target="_blank" rel="noopener noreferrer nofollow" className="text-brand underline">
                    {label}
                </a>,
            );
        }
        last = m.index + tok.length;
    }
    if (last < text.length) {
        parts.push(text.slice(last));
    }

    return <Fragment>{parts}</Fragment>;
}
