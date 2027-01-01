<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Activity,
    ChartNoAxesCombined,
    ChevronsUpDown,
    Download,
    Globe,
    HardDrive,
    History,
    LayoutDashboard,
    LogOut,
    Mail,
    Network,
    Orbit,
    Server,
    Settings,
    Settings2,
    ShieldCheck,
} from '@lucide/vue';
import { computed } from 'vue';
import { version } from '../../../package.json';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useNotifications } from '@/composables/useNotifications';
import { installUpdate } from '@/lib/update';
import { dashboard, logout } from '@/routes';
import { index as connections } from '@/routes/connections';
import { index as domains } from '@/routes/domains';
import { index as journal } from '@/routes/journal';
import { index as mail } from '@/routes/mail';
import { index as monitoring } from '@/routes/monitoring';
import { edit as profile } from '@/routes/profile';
import { index as search } from '@/routes/search';
import { index as security } from '@/routes/security';
import { index as servers } from '@/routes/servers';
import { index as storage } from '@/routes/storage';
import { show as update } from '@/routes/update';
import { index as zones } from '@/routes/zones';

const page = usePage();
const { disable } = useNotifications();
const user = computed(() => page.props.auth.user);
const { isMobile, setOpenMobile } = useSidebar();
const { currentUrl } = useCurrentUrl();

const groups = computed(() => [
    {
        label: 'Pilotage',
        items: [
            {
                title: 'Vue d’ensemble',
                href: dashboard(),
                icon: LayoutDashboard,
            },
            { title: 'Domaines', href: domains(), icon: Globe },
            { title: 'Zones DNS', href: zones(), icon: Network },
            ...(user.value.owner
                ? [
                      { title: 'Serveurs', href: servers(), icon: Server },
                      { title: 'Stockage', href: storage(), icon: HardDrive },
                  ]
                : []),
        ],
    },
    {
        label: 'Services',
        items: [
            { title: 'Messagerie', href: mail(), icon: Mail },
            { title: 'Sécurité', href: security(), icon: ShieldCheck },
            {
                title: 'Search Console',
                href: search(),
                icon: ChartNoAxesCombined,
            },
            { title: 'Monitoring', href: monitoring(), icon: Activity },
        ],
    },
    {
        label: 'Espace',
        items: [
            { title: 'Journal', href: journal(), icon: History },
            ...(user.value.owner
                ? [
                      {
                          title: 'Connexions',
                          href: connections(),
                          icon: Settings2,
                      },
                  ]
                : []),
        ],
    },
]);

/** Installe après confirmation, ou montre pourquoi l'installation ne se lance pas d'ici. */
function openUpdate() {
    const notice = page.props.update;
    setOpenMobile(false);

    if (notice?.ready) {
        void installUpdate(notice.version, `la version ${notice.version}`);
    } else {
        router.visit(update().url);
    }
}

const onZone = computed(() => page.url.includes('onglet=zone'));

function active(url: string): boolean {
    if (url === '/') {
        return currentUrl.value === '/';
    }

    // La zone d'un domaine est rangée sous « Zones DNS », comme dans le menu.
    if (onZone.value && currentUrl.value.startsWith('/domaines/')) {
        return url === '/zones-dns';
    }

    return currentUrl.value.startsWith(url);
}

/** Un appareil déconnecté ne doit plus afficher d'alertes. L'échec de la coupure n'empêche pas de sortir. */
async function leave() {
    await disable().catch(() => {});
    router.flushAll();
    router.post(logout().url);
}

const initials = computed(() =>
    user.value.name
        .split(/\s+/)
        .filter(Boolean)
        .map((w) => w[0])
        .filter((_, i, a) => i === 0 || i === a.length - 1)
        .join('')
        .toUpperCase(),
);
</script>

<template>
    <Sidebar collapsible="icon">
        <SidebarHeader
            class="px-3.5 pt-5 pb-3 group-data-[collapsible=icon]:px-3"
        >
            <Link
                :href="dashboard()"
                class="flex items-center gap-2.5 rounded-lg text-lg font-bold tracking-[-0.04em] text-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring"
                @click="setOpenMobile(false)"
            >
                <span
                    class="grid size-8.5 shrink-0 place-items-center rounded-lg bg-primary text-white"
                    ><Orbit class="size-5.5" stroke-width="1.75"
                /></span>
                <span class="group-data-[collapsible=icon]:sr-only"
                    >DomainPilot</span
                >
            </Link>
        </SidebarHeader>

        <SidebarContent class="gap-0 px-1.5">
            <nav aria-label="Navigation principale">
                <SidebarGroup v-for="g in groups" :key="g.label" class="py-1.5">
                    <SidebarGroupLabel
                        class="text-[11px] font-semibold tracking-[0.05em] uppercase max-sm:text-[12px]"
                        >{{ g.label }}</SidebarGroupLabel
                    >
                    <SidebarMenu>
                        <SidebarMenuItem
                            v-for="item in g.items"
                            :key="item.title"
                        >
                            <SidebarMenuButton
                                as-child
                                :is-active="active(item.href.url)"
                                :tooltip="item.title"
                                class="h-9.5 gap-2.5 px-3 text-[13px] font-medium group-data-[collapsible=icon]:mx-auto group-data-[collapsible=icon]:size-9! data-[active=true]:font-semibold pointer-coarse:h-11 [&>svg]:size-4.5"
                            >
                                <Link
                                    :href="item.href"
                                    :aria-current="
                                        active(item.href.url)
                                            ? 'page'
                                            : undefined
                                    "
                                    @click="setOpenMobile(false)"
                                >
                                    <component
                                        :is="item.icon"
                                        stroke-width="1.75"
                                    />
                                    <span>{{ item.title }}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroup>
            </nav>
        </SidebarContent>

        <SidebarFooter
            class="border-t p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]"
        >
            <SidebarMenu>
                <SidebarMenuItem>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <SidebarMenuButton
                                size="lg"
                                class="gap-2.5 px-1.5"
                                data-test="menu-compte"
                            >
                                <span
                                    class="grid size-8.5 shrink-0 place-items-center rounded-lg bg-mint text-[13px] font-semibold text-brand"
                                    >{{ initials }}</span
                                >
                                <span
                                    class="grid min-w-0 flex-1 text-left leading-tight"
                                >
                                    <span
                                        class="truncate text-[13px] font-semibold text-foreground"
                                        >{{ user.name }}</span
                                    >
                                    <span
                                        class="truncate text-xs text-muted-foreground"
                                        >{{
                                            user.owner
                                                ? 'Administrateur'
                                                : 'Membre'
                                        }}</span
                                    >
                                </span>
                                <ChevronsUpDown class="ml-auto" />
                            </SidebarMenuButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            class="min-w-56"
                            :side="isMobile ? 'top' : 'right'"
                            align="end"
                        >
                            <DropdownMenuLabel
                                class="truncate font-normal text-muted-foreground"
                                >{{ user.email }}</DropdownMenuLabel
                            >
                            <DropdownMenuSeparator />
                            <DropdownMenuItem as-child>
                                <Link
                                    :href="profile()"
                                    class="w-full"
                                    @click="setOpenMobile(false)"
                                    ><Settings />Paramètres</Link
                                >
                            </DropdownMenuItem>
                            <DropdownMenuItem as-child>
                                <button
                                    type="button"
                                    class="w-full"
                                    data-test="deconnexion"
                                    @click="leave"
                                >
                                    <LogOut />Se déconnecter
                                </button>
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </SidebarMenuItem>
            </SidebarMenu>
            <SidebarMenu v-if="page.props.update">
                <SidebarMenuItem>
                    <SidebarMenuButton
                        :tooltip="`Mettre à jour vers ${page.props.update.version}`"
                        class="border border-brand/40 font-semibold text-brand hover:text-brand pointer-coarse:h-11"
                        @click="openUpdate"
                    >
                        <Download />
                        <span>Mettre à jour</span>
                        <span
                            class="ml-auto text-xs font-medium tabular-nums"
                            >{{ page.props.update.version }}</span
                        >
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <p
                class="px-1.5 text-[11px] text-muted-foreground tabular-nums group-data-[collapsible=icon]:hidden max-sm:text-[12px]"
            >
                Version {{ version }} ·
                <!-- AGPL : le code de la version servie se propose à ses utilisateurs. -->
                <a
                    :href="page.props.source"
                    target="_blank"
                    rel="noreferrer"
                    class="rounded-sm underline underline-offset-2 outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    >Code source</a
                >
            </p>
        </SidebarFooter>
    </Sidebar>
</template>
