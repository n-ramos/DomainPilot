import { createInertiaApp } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlash } from '@/lib/flash';
import { initializeFocus } from '@/lib/focus';

const appName = 'DomainPilot';

void createInertiaApp({
    title: (title) => (title ? `${title} · ${appName}` : appName),
    layout: (name) => {
        if (name === 'Error') {
            return null;
        }

        if (name.startsWith('auth/')) {
            return AuthLayout;
        }

        return name.startsWith('settings/')
            ? [AppLayout, SettingsLayout]
            : AppLayout;
    },
    withApp: (app) => {
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value !== false) {
                    el.focus();
                }
            },
        });
    },
    progress: { color: '#12936f' },
});

initializeTheme();
initializeFlash();
initializeFocus();
