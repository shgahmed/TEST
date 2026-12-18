import { usePage } from '@inertiajs/vue3';

function tz() {
    return usePage().props.auth?.preferences?.timezone || 'Asia/Dhaka';
}

/** Format an ISO/UTC timestamp in the user's timezone (stored UTC, displayed local). */
export function dateTime(value, opts = {}) {
    if (!value) return '—';
    const d = new Date(typeof value === 'string' && !value.includes('T') && !value.endsWith('Z') ? value.replace(' ', 'T') + 'Z' : value);
    if (isNaN(d)) return '—';
    return new Intl.DateTimeFormat('en-GB', { timeZone: tz(), day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', ...opts }).format(d);
}

export function date(value) {
    if (!value) return '—';
    return dateTime(value, { hour: undefined, minute: undefined });
}

export function relative(value) {
    if (!value) return 'Never';
    const d = new Date(typeof value === 'string' && !value.includes('T') && !value.endsWith('Z') ? value.replace(' ', 'T') + 'Z' : value);
    const s = Math.round((Date.now() - d.getTime()) / 1000);
    if (s < 60) return 'Just now';
    if (s < 3600) return `${Math.floor(s / 60)} min ago`;
    if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
    if (s < 86400 * 7) return `${Math.floor(s / 86400)} d ago`;
    return date(value);
}

export const typeLabels = {
    super_admin: 'Super Admin',
    admin: 'Admin',
    general: 'General',
    read_only: 'Read-only',
    external: 'External',
};

export function initials(name = '') {
    const parts = name.trim().split(/\s+/);
    return ((parts[0]?.[0] || '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

export function uuid() {
    return crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2);
}

export function humanize(key = '') {
    return key.replace(/[._-]+/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}
