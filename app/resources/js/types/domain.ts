export type Ref = { id: number; name: string };
export type Bar = 'up' | 'down' | 'maintenance' | 'unknown' | null;

export type Preview = {
    id: number;
    format: 'desktop' | 'mobile';
    captured_at: string;
    render_ms: number | null;
    reference: boolean;
    diff_percent: number | null;
    has_diff: boolean;
    image: string;
    thumb: string;
};

/** Ce que Cloudflare protège vraiment : le proxy, site par site. */
export type Protection = {
    level:
        | 'protected'
        | 'partial'
        | 'dns'
        | 'pending'
        | 'unknown'
        | 'idle'
        | 'elsewhere'
        | 'none';
    proxied: number;
    sites: number;
};

export type DomainCard = {
    id: number;
    fqdn: string;
    unicode: string;
    project: Ref | null;
    client: string | null;
    profile: string;
    environment: string;
    tags: string[];
    state: 'active' | 'pending' | 'reserved';
    archived: boolean;
    registrar: string;
    server: string | null;
    service: string | null;
    hosts: number;
    sites: number;
    unmonitored: number;
    health: 'up' | 'down' | 'unknown';
    incident: string | null;
    incidents: number;
    uptime: number | null;
    bars: Bar[];
    ssl_expires_at: string | null;
    mail: string | null;
    protection: Protection;
    services: Record<string, string>;
    expires_at: string | null;
    auto_renew: boolean | null;
    renewal_price: string | number | null;
    currency: string | null;
    preview: Preview | null;
    preview_mobile: Preview | null;
};

export type ServiceKey =
    | 'cloudflare'
    | 'https_strict'
    | 'waf'
    | 'dnssec'
    | 'turnstile'
    | 'search_console'
    | 'monitoring'
    | 'alerts'
    | 'preview';

export type ServiceState = {
    state: string;
    message: string | null;
    checked_at: string | null;
    data: Record<string, unknown> | null;
    has_secret: boolean;
};

export type Platform = 'dokploy' | 'coolify';

export type Host = {
    id: number;
    name: string;
    fqdn: string;
    server: string | null;
    proxied: boolean | null;
    environment: string;
    target: 'none' | 'external' | Platform;
    connection_id: number | null;
    service_type: string | null;
    service_id: string | null;
    service_label: string | null;
    compose_service: string | null;
    port: number | null;
    path: string | null;
    certificate: string | null;
    address: string | null;
    redirect_to: string | null;
    remote_id: string | null;
    preview_enabled: boolean;
    monitor_enabled: boolean;
    monitor_interval: number;
    health_path: string | null;
    preview_interval: number;
    preview_masks: string[] | null;
};

export type DomainDetail = {
    id: number;
    fqdn: string;
    unicode: string;
    state: string;
    environment: string;
    profile: string;
    client: string | null;
    tags: string[] | null;
    notes: string | null;
    project_id: number | null;
    registrar_id: number | null;
    registrar_label: string | null;
    privacy: boolean | null;
    auto_renew: boolean | null;
    expires_at: string | null;
    purchase_price: string | null;
    renewal_price: string | null;
    currency: string | null;
    nameservers: string[] | null;
    services: Partial<Record<ServiceKey, boolean>> | null;
    archived_at: string | null;
    created_at: string;
    dns_provider: string;
    zone_status: string | null;
    zone_synced_at: string | null;
    expected_nameservers: string[];
};

export type OperationRow = {
    id: string;
    title: string;
    status: string;
    created_at: string;
    finished_at?: string | null;
};

export type ActivityRow = {
    id: number;
    summary: string;
    level: 'info' | 'warning' | 'error';
    at: string;
    user: string | null;
};

export type DnsType =
    | 'A'
    | 'AAAA'
    | 'CNAME'
    | 'MX'
    | 'TXT'
    | 'CAA'
    | 'SRV'
    | 'NS';

export type DnsRecord = {
    id?: number;
    type: DnsType;
    name: string;
    content: string;
    ttl: number;
    priority: number | null;
    proxied: boolean;
    comment: string | null;
    origin: string;
    remote_id?: string | null;
};

export type DnsIssue = {
    level: 'error' | 'warning';
    code: string;
    message: string;
    record: string | null;
};

export type DnsChange = {
    op: 'create' | 'update' | 'delete';
    before: DnsRecord | null;
    after: DnsRecord | null;
};

export type ZoneDiff = {
    changes: DnsChange[];
    target_hash: string;
    issues: DnsIssue[];
    blocked: boolean;
    drift: boolean;
    remote: boolean;
};

export type Zone = {
    status: string;
    complete: boolean;
    synced_at: string | null;
    remote: boolean;
    provider: string | null;
    proxy: boolean;
    hash: string | null;
    records: DnsRecord[];
    issues: DnsIssue[];
    versions: {
        id: number;
        reason: string;
        at: string;
        user: string | null;
        count: number;
    }[];
};

export type Incident = {
    id: number;
    domain_id?: number;
    domain?: string;
    kind: string;
    message: string;
    started_at: string;
    resolved_at: string | null;
};

export type MaintenanceWindow = {
    id: number;
    domain_id?: number;
    domain?: string;
    reason: string | null;
    starts_at: string;
    ends_at: string;
};

export type SearchTotals = {
    clicks: number;
    impressions: number;
    ctr: number | null;
    position: number | null;
};

export type SearchRow = SearchTotals & { keys: string[] };

export type SearchData = {
    data: {
        from: string;
        to: string;
        current: SearchTotals;
        previous: SearchTotals;
        queries: SearchRow[];
        pages: SearchRow[];
        series: SearchRow[];
    };
    fetched_at: string;
};

export type MailMessage = {
    id: number;
    mail_domain_id?: number;
    kind: string;
    recipient: string;
    status: string;
    error: string | null;
    created_at: string;
};

export type MailDomainDetail = {
    id: number;
    fqdn: string;
    status: string;
    records: {
        record?: string;
        type: string;
        name: string;
        value: string;
        ttl?: string;
        priority?: number;
        status?: string;
    }[];
    from_address: string | null;
    from_name: string | null;
    checked_at: string | null;
    next_check_at: string | null;
    verify_attempts: number;
    last_error: string | null;
    has_key: boolean;
};

export type SiteState = {
    id: number;
    uptime: number | null;
    status: string | null;
    error: string | null;
    checked_at: string | null;
};

/** Site en ligne, connu d'un serveur ou de la zone, mais pas suivi ici. */
export type UntrackedSite = {
    name: string;
    fqdn: string;
    source: 'route' | 'dns';
    origin: string;
    suggested: boolean;
};

export type DomainPage = {
    tab: string;
    can: { edit: boolean; own: boolean };
    card: DomainCard;
    domain: DomainDetail;
    states: Record<string, ServiceState>;
    hosts: Host[];
    sites: SiteState[] | null;
    untracked: UntrackedSite[];
    operations: OperationRow[];
    projects: Ref[];
    mail: {
        domains: MailDomainDetail[];
        dmarc: {
            state: string;
            message: string | null;
            data: Record<string, unknown> | null;
        } | null;
        reception: { name: string; content: string; priority: number | null }[];
        messages: MailMessage[];
    } | null;
    zone: Zone | null;
    monitoring: {
        hosts: {
            id: number;
            uptime: number | null;
            bars: Bar[];
            latency: { at: string; ms: number }[];
            certificate: string | null;
            last: {
                status: string;
                http_status: number | null;
                latency_ms: number | null;
                error: string | null;
                checked_at: string;
                source: string | null;
            } | null;
        }[];
        incidents: Incident[];
        windows: MaintenanceWindow[];
    } | null;
    seo: Partial<Record<7 | 30 | 90, SearchData>> | null;
    previews:
        | {
              host_id: number;
              fqdn: string;
              enabled: boolean;
              eligible: boolean;
              versions: Preview[];
              failure: {
                  reason: string;
                  format: string;
                  captured_at: string;
              } | null;
          }[]
        | null;
    activity: ActivityRow[] | null;
    env_keys: { key: string; secret: boolean }[] | null;
};
