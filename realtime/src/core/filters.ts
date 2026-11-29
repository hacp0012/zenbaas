import type { SubscriptionFilter } from '../types.js';

function getFieldValue(record: Record<string, unknown>, field: string): unknown {
    if (field === 'id' || field === 'collection' || field === 'created_at' || field === 'updated_at') {
        return record[field];
    }

    const segments = field.split('.');
    let current: unknown =
        record.data && typeof record.data === 'object' ? record.data : record;

    for (const segment of segments) {
        if (current === null || current === undefined || typeof current !== 'object') {
            return undefined;
        }
        current = (current as Record<string, unknown>)[segment];
    }

    if (current !== undefined) {
        return current;
    }

    // Fallback to top-level flattened attribute
    let topCurrent: unknown = record;
    for (const segment of segments) {
        if (topCurrent === null || topCurrent === undefined || typeof topCurrent !== 'object') {
            return undefined;
        }
        topCurrent = (topCurrent as Record<string, unknown>)[segment];
    }

    return topCurrent;
}

function matchLike(actual: string, pattern: string): boolean {
    const escaped = pattern
        .replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
        .replace(/%/g, '.*')
        .replace(/_/g, '.');

    return new RegExp(`^${escaped}$`, 'i').test(actual);
}

export function matchesFilters(
    record: Record<string, unknown> | null,
    filters: SubscriptionFilter[] | undefined,
): boolean {
    if (!filters || filters.length === 0) {
        return true;
    }

    if (!record) {
        return false;
    }

    for (const filter of filters) {
        const actual = getFieldValue(record, filter.field);
        const expected = filter.value;
        const op = String(filter.operator ?? '=').toLowerCase();

        switch (op) {
            case '=':
            case '==':
                if (actual !== expected) {
                    return false;
                }
                break;
            case '!=':
            case '<>':
                if (actual === expected) {
                    return false;
                }
                break;
            case '>':
                if (typeof actual !== 'number' || typeof expected !== 'number' || !(actual > expected)) {
                    return false;
                }
                break;
            case '>=':
                if (typeof actual !== 'number' || typeof expected !== 'number' || !(actual >= expected)) {
                    return false;
                }
                break;
            case '<':
                if (typeof actual !== 'number' || typeof expected !== 'number' || !(actual < expected)) {
                    return false;
                }
                break;
            case '<=':
                if (typeof actual !== 'number' || typeof expected !== 'number' || !(actual <= expected)) {
                    return false;
                }
                break;
            case 'contains':
                if (typeof actual === 'string') {
                    if (!actual.toLowerCase().includes(String(expected ?? '').toLowerCase())) {
                        return false;
                    }
                } else if (Array.isArray(actual)) {
                    if (!actual.includes(expected)) {
                        return false;
                    }
                } else {
                    return false;
                }
                break;
            case 'like':
                if (typeof actual !== 'string' || !matchLike(actual, String(expected ?? ''))) {
                    return false;
                }
                break;
            case 'in':
                if (!Array.isArray(expected) || !expected.includes(actual)) {
                    return false;
                }
                break;
            default:
                return false;
        }
    }

    return true;
}
