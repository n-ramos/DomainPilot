import type { NotificationRow } from './notification';

export type User = {
    id: number;
    name: string;
    email: string;
    owner: boolean;
    preferences: {
        view?: 'grid' | 'table';
        filters?: Record<string, string>;
        notifications?: Partial<
            Record<NotificationRow['kind'], { push?: boolean; mail?: boolean }>
        >;
    };
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};
