function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    return m ? decodeURIComponent(m[1]) : '';
}

export type ApiResult<T> =
    | { ok: true; data: T }
    | { ok: false; error: string; status: number };

/** Small JSON helper for the thread screen (CSRF via the XSRF cookie). */
export async function jsonRequest<T = unknown>(
    method: 'GET' | 'POST' | 'PATCH' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<ApiResult<T>> {
    try {
        const res = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrf(),
                ...(body !== undefined
                    ? { 'Content-Type': 'application/json' }
                    : {}),
            },
            body: body !== undefined ? JSON.stringify(body) : undefined,
        });
        if (!res.ok) {
            let error = `Request failed (${res.status})`;
            try {
                const j = await res.json();
                error =
                    j.message ??
                    (j.errors ? Object.values(j.errors).flat().join(' ') : error);
            } catch {
                /* ignore */
            }

            return { ok: false, error: String(error), status: res.status };
        }

        return {
            ok: true,
            data: (res.status === 204 ? null : await res.json()) as T,
        };
    } catch {
        return { ok: false, error: 'Network error. Check your connection.', status: 0 };
    }
}
