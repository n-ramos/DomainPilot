export type Appearance = 'light' | 'dark' | 'system';
export type ResolvedAppearance = 'light' | 'dark';

export type Tone = 'ok' | 'warn' | 'danger' | 'info' | 'off';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
};

/** Secret montré une seule fois, transmis par la session. */
export type OnceSecret = { title: string; hint: string; value: string };
