import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';

/**
 * Global step-up (re-authentication) state. Commands guarded by iam.step-up
 * return a `step_up` error; we ask for the password, confirm it with Fortify,
 * then retry the original command once.
 */
export const stepUp = reactive({ open: false, retry: null, error: null });

export function requireStepUp(retry) {
    stepUp.retry = retry;
    stepUp.error = null;
    stepUp.open = true;
}

/** Send a server command (POST/PATCH) with Inertia, handling step-up transparently. */
export function command(method, url, data = {}, options = {}) {
    return new Promise((resolve) => {
        router[method](url, data, {
            preserveScroll: true,
            ...options,
            onError: (errors) => {
                if (errors.step_up) {
                    requireStepUp(() => command(method, url, data, options).then(resolve));
                    return;
                }
                options.onError?.(errors);
                resolve({ ok: false, errors });
            },
            onSuccess: (page) => {
                options.onSuccess?.(page);
                resolve({ ok: true, page });
            },
        });
    });
}

/** Wrap a useForm submission so a step_up error re-prompts then resubmits. */
export function submitForm(form, method, url, options = {}) {
    form[method](url, {
        preserveScroll: true,
        ...options,
        onError: (errors) => {
            if (errors.step_up) {
                form.clearErrors('step_up');
                requireStepUp(() => submitForm(form, method, url, options));
                return;
            }
            options.onError?.(errors);
        },
    });
}
