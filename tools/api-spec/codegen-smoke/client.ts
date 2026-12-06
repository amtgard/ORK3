// H-10 codegen smoke: a typed client over the generated types (openapi-typescript output). It is compiled with
// `tsc --noEmit` and never run. If an anonymous schema, a duplicated name or an unusable envelope sneaks into the
// spec, this file stops compiling. Keep it to the three calls the plan names.
import type { components, operations } from './api';

type Problem = components['schemas']['Problem'];
type Ok<Op extends keyof operations, S extends number> = operations[Op]['responses'][S & keyof operations[Op]['responses']] extends { content: { 'application/json': infer B } } ? B : never;

const BASE = 'https://ork.example/api/v2';
const headers = { 'X-ORK-Key': 'ork_sk_live_x', Accept: 'application/json' };

export async function getPlayer(id: number): Promise<Ok<'getPlayer', 200>> {
    const res = await fetch(`${BASE}/players/${id}`, { headers });
    if (!res.ok) throw await problem(res);
    return (await res.json()) as Ok<'getPlayer', 200>;
}

/** Follows `links.next` until it is null; collects every `data` item. */
export async function listPlayerAttendance(id: number): Promise<components['schemas']['PlayerAttendanceEntry'][]> {
    const out: components['schemas']['PlayerAttendanceEntry'][] = [];
    let next: string | null = `/api/v2/players/${id}/attendance`;
    while (next !== null) {
        const res = await fetch(new URL(next, BASE).toString(), { headers });
        if (!res.ok) throw await problem(res);
        const page = (await res.json()) as Ok<'listPlayerAttendance', 200>;
        out.push(...page.data);
        next = page.links.next;
    }
    return out;
}

export async function createPlayerNote(id: number, input: components['schemas']['PlayerNoteInput']): Promise<'created' | 'invalid' | 'forbidden' | 'other'> {
    const res = await fetch(`${BASE}/players/${id}/notes`, { method: 'POST', headers: { ...headers, 'Content-Type': 'application/json', 'Idempotency-Key': crypto.randomUUID() }, body: JSON.stringify(input) });
    if (res.status === 201) {
        const note = (await res.json()) as Ok<'createPlayerNote', 201>;
        return note.data.title === input.title ? 'created' : 'other';
    }
    const p = (await res.json()) as Problem;
    switch (p.code) {   // narrowing on Problem.code: a misspelt code is a compile error
        case 'validation_failed':
            return 'invalid';
        case 'forbidden':
        case 'insufficient_scope':
            return 'forbidden';
        default:
            return 'other';
    }
}

async function problem(res: Response): Promise<Error> {
    const p = (await res.json()) as Problem;
    return new Error(`${p.status} ${p.code}`);
}
