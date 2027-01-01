import type { Directive } from 'vue';
import type { User } from '@/types/auth';
import type { FlashToast, OnceSecret } from '@/types/ui';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            demo: boolean;
            timezone: string;
            auth: { user: User };
            workspace: string | null;
            unread: number;
            update: { version: string; ready: boolean } | null;
            source: string;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
        flashDataType: { toast?: FlashToast; once?: OnceSecret };
    }
}

declare module 'vue' {
    interface GlobalDirectives {
        vFocus: Directive<HTMLElement, boolean | undefined>;
    }

    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
