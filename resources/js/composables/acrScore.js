// The sums of an ACR form, as the appraiser types: the same rules as the server's App\Support\Acr\AcrScorer, which
// works out what is saved. An entry is keyed by item key: { grade } for a grade item, { value, out_of } for a ratio
// item, { points } for a points item.

const numeric = (v) => v !== null && v !== undefined && v !== '' && !Number.isNaN(Number(v));

export const round2 = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100;

/** The most points an item can earn. */
export const itemMax = (item, scale) => (item.kind === 'grade' ? Math.max(0, ...scale.map((g) => Number(g.points))) : Number(item.max ?? 0));

/** The fewest points an item can earn (below zero for a deduction). */
export const itemMin = (item, scale) => {
    if (item.kind === 'grade') return scale.length ? Math.min(...scale.map((g) => Number(g.points))) : 0;
    if (item.kind === 'points') return Number(item.min ?? 0);
    return 0;
};

export const partMax = (part, scale) => round2((part.items ?? []).reduce((sum, item) => sum + itemMax(item, scale), 0));

export const totalMax = (parts, scale) => round2((parts ?? []).reduce((sum, part) => sum + partMax(part, scale), 0));

/** The points one item earns, or null when its entry is missing or not valid. */
export const itemPoints = (item, entry, scale) => {
    entry = entry ?? {};
    if (item.kind === 'grade') {
        const letter = String(entry.grade ?? '').trim().toUpperCase();
        const grade = scale.find((g) => letter !== '' && g.letter === letter);
        return grade ? round2(grade.points) : null;
    }
    if (item.kind === 'ratio') {
        if (!numeric(entry.value) || !numeric(entry.out_of)) return null;
        const value = Number(entry.value);
        const outOf = Number(entry.out_of);
        if (outOf <= 0 || value < 0 || value > outOf) return null;
        const share = value / outOf;
        return round2(Number(item.max) * (item.direction === 'lower' ? 1 - share : share));
    }
    if (item.kind === 'points') {
        if (!numeric(entry.points)) return null;
        const points = Number(entry.points);
        if (points < Number(item.min ?? 0) || points > Number(item.max)) return null;
        return round2(points);
    }
    return null;
};

/** The final grade: the band with the highest start that the total reaches. */
export const band = (bands, total) => {
    let found = null;
    for (const b of bands ?? []) {
        if (total >= Number(b.min_score) && (found === null || Number(b.min_score) > Number(found.min_score))) found = b;
    }
    return found?.label ?? null;
};

/** Every item's points, each part's sum, the total, the final grade and the items not scored yet. */
export const scoreForm = (form, entries) => {
    const scale = form.grade_scale ?? [];
    const items = {};
    const parts = {};
    const missing = [];

    for (const part of form.parts ?? []) {
        let sum = 0;
        for (const item of part.items) {
            const points = itemPoints(item, entries?.[item.key], scale);
            items[item.key] = points;
            if (points === null) missing.push(item.key);
            else sum += points;
        }
        parts[part.key] = { points: round2(sum), max: partMax(part, scale) };
    }

    const total = round2(Object.values(parts).reduce((s, p) => s + p.points, 0));

    return { items, parts, total, max: totalMax(form.parts, scale), grade: band(form.rating_scale, total), missing };
};

/** 52, 7.5, 9.58 — no trailing zeros; a dash for nothing. */
export const formatPoints = (n) => {
    if (n === null || n === undefined || n === '') return '—';
    return String(round2(n));
};

/** "(+-) 5" for a deduction-or-bonus item, else its most points. */
export const maxLabel = (item, scale) => {
    if (item.kind === 'points' && Number(item.min) < 0) {
        return Number(item.min) === -Number(item.max) ? `(+-) ${formatPoints(item.max)}` : `${formatPoints(item.min)} to ${formatPoints(item.max)}`;
    }
    return formatPoints(itemMax(item, scale));
};

export const statusClass = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    submitted: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    approved: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
};

export const statusLabel = { draft: 'Draft', submitted: 'Awaiting approval', approved: 'Approved' };
