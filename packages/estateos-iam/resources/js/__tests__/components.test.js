import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { preferences: { timezone: 'Asia/Dhaka' } } } }),
    router: { get: vi.fn(), post: vi.fn(), on: vi.fn(() => () => {}) },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    Head: { template: '<span />' },
}));

import ConfirmDialog from '../Components/ConfirmDialog.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import EmptyState from '../Components/EmptyState.vue';
import UserForm from '../Components/UserForm.vue';
import Deferred from '../Pages/IAM/Deferred.vue';
import { dateTime, initials, humanize } from '../lib/format.js';

const teleport = { global: { stubs: { teleport: true } } };

describe('ConfirmDialog', () => {
    it('keeps confirm disabled until a required reason of 3+ characters is typed', async () => {
        const w = mount(ConfirmDialog, { props: { open: true, title: 'Lock user', confirmLabel: 'Lock' }, ...teleport });
        const confirm = () => w.findAll('button').find((b) => b.text() === 'Lock');
        expect(confirm().element.disabled).toBe(true);
        await w.find('textarea').setValue('ok');
        expect(confirm().element.disabled).toBe(true);
        await w.find('textarea').setValue('policy breach');
        expect(confirm().element.disabled).toBe(false);
        await confirm().trigger('click');
        expect(w.emitted('confirm')[0][0]).toEqual({ reason: 'policy breach' });
    });

    it('shows server errors and allows no-reason confirmations', async () => {
        const w = mount(ConfirmDialog, { props: { open: true, title: 'Resend', confirmLabel: 'Send', reason: 'none', errors: { status: 'Not allowed' } }, ...teleport });
        expect(w.find('textarea').exists()).toBe(false);
        expect(w.text()).toContain('Not allowed');
    });
});

describe('StatusBadge / EmptyState', () => {
    it('renders a readable status label', () => {
        expect(mount(StatusBadge, { props: { status: 'locked' } }).text().toLowerCase()).toContain('locked');
    });

    it('renders its default icon without crashing (functional-component default)', () => {
        const w = mount(EmptyState, { props: { title: 'No users' } });
        expect(w.text()).toContain('No users');
        expect(w.find('svg').exists()).toBe(true);
    });
});

describe('UserForm', () => {
    const options = { roles: [{ id: 1, name: 'Viewer' }], types: [{ value: 'general', label: 'General' }], scope: { nodes: [], types: [], organization: { type: 'organization', id: 1, name: 'Entire organization' } }, managers: [], departments: [], timezones: ['UTC'], locales: [] };
    const makeForm = () => reactive({ name: '', email: '', user_type: 'general', roles: [{ role_id: '', scope: [], expires_at: '' }], starts_at: '2026-12-18', expires_at: '', errors: {}, isDirty: false, processing: false });

    it('blocks moving past Basic Information until name and email are valid', async () => {
        const form = makeForm();
        const w = mount(UserForm, { props: { form, options, mode: 'create' } });
        await w.findAll('button').find((b) => b.text() === 'Next').trigger('click');
        expect(w.text()).toContain('Full name is required.');
        expect(w.text()).toContain('A valid email is required.');
        form.name = 'Jane Doe';
        form.email = 'jane@example.test';
        await w.findAll('button').find((b) => b.text() === 'Next').trigger('click'); // now on Access & Role
        await w.findAll('button').find((b) => b.text() === 'Next').trigger('click'); // no role selected
        expect(w.text()).toContain('Assign at least one role.');
    });

    it('in edit mode the email is read-only and roles are managed elsewhere', () => {
        const form = makeForm();
        const w = mount(UserForm, { props: { form, options, mode: 'edit', membershipId: 5, original: {} } });
        expect(w.find('#email').attributes('disabled')).toBeDefined();
        expect(w.text()).toContain('managed on the');
    });

    it('rejects an expiry before the effective date', async () => {
        const form = makeForm();
        Object.assign(form, { name: 'Jane', email: 'jane@example.test', expires_at: '2026-12-01', roles: [{ role_id: 1, scope: [{ type: 'organization', id: 1 }], expires_at: '' }] });
        const w = mount(UserForm, { props: { form, options, mode: 'create' } });
        const next = () => w.findAll('button').find((b) => b.text() === 'Next').trigger('click');
        await next(); await next(); await next(); await next();
        expect(w.text()).toContain('Expiry must be after the effective date.');
    });
});

describe('Deferred page', () => {
    it('states the feature is unavailable and offers no actions', () => {
        const w = mount(Deferred, { props: { deferred: { reason: 'Approval workflows (P1).' }, page: { title: 'Approval Inbox', priority: 'P1', actions: {} } } });
        expect(w.text()).toContain('not available in this build');
        expect(w.text()).toContain('Approval workflows (P1).');
        expect(w.findAll('button').length).toBe(0);
    });
});

describe('format helpers', () => {
    it('formats UTC timestamps in the user timezone', () => {
        expect(dateTime('2026-12-17T18:30:00Z')).toContain('18 Dec 2026'); // 00:30 next day in Dhaka (UTC+6)
        expect(dateTime(null)).toBe('—');
    });
    it('builds initials and labels', () => {
        expect(initials('Tanveer Ahmed')).toBe('TA');
        expect(humanize('user.created')).toBe('User Created');
    });
});
