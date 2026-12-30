import type { Auth } from '@/types/auth';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(
            pattern: string,
            options?: { eager?: boolean },
        ) => Record<string, T>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            locale: 'en' | 'de';
            translations: Record<string, string>;
            audience: 'guest' | 'friend' | 'operator';
            /** The id of the signed-in account, sent with every answer. */
            accountId: number | null;
            /** When the server looked, in seconds, and how long an idle sign-in lasts. */
            accountAt: number;
            sessionSeconds: number | null;
            version: string;
            ui: { collapsed: Record<string, boolean>; themeDefault?: string };
            [key: string]: unknown;
        };
    }
}
