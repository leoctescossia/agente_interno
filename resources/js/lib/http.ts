/** JSON com o token CSRF do Laravel (cookie XSRF-TOKEN), para chamadas fora do fluxo do Inertia. */
export async function sendJson<T>(method: 'POST' | 'PUT' | 'PATCH', url: string, body: unknown): Promise<{ ok: boolean; status: number; data: T }> {
    const token = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
    const response = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify(body),
    });
    const data = (await response.json().catch(() => ({}))) as T;
    return { ok: response.ok, status: response.status, data };
}

export function postJson<T>(url: string, body: unknown): Promise<{ ok: boolean; status: number; data: T }> {
    return sendJson<T>('POST', url, body);
}
