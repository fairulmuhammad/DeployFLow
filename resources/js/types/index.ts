export interface User {
    id: string;
    name: string;
    email: string;
    email_verified_at: string | null;
}

export type MemberRole = 'owner' | 'admin' | 'developer' | 'viewer';

export interface OrganizationSummary {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
    created_at?: string | null;
}

export interface OrganizationDetail {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
    created_at: string | null;
}

export interface Member {
    id: string;
    name: string | null;
    email: string | null;
    role: MemberRole;
    is_owner: boolean;
    can_manage?: boolean;
    created_at: string | null;
}

export interface Invitation {
    id: string;
    email: string;
    role: MemberRole;
    invited_by: string;
    expires_at: string | null;
    created_at: string | null;
}

export interface RepositorySummary {
    id: string;
    external_id: number;
    full_name: string;
    default_branch: string;
    is_private: boolean;
    is_archived: boolean;
    github_installation_id: string;
    installation_account_login: string;
    installation_status: string;
    available: boolean;
    failure_code: 'REPOSITORY_UNAVAILABLE' | null;
    unavailable_reason: string | null;
}

export interface ApplicationBuildConfiguration {
    dockerfile_path?: string;
    context?: string;
    container_port?: number;
}

export interface ApplicationRepository {
    id: string;
    full_name: string;
    default_branch: string;
    is_archived: boolean;
    available: boolean;
    failure_code: 'REPOSITORY_UNAVAILABLE' | null;
    unavailable_reason: string | null;
}

export interface ApplicationSummary {
    id: string;
    organization_id: string;
    repository_id: string;
    name: string;
    slug: string;
    description: string | null;
    framework: string | null;
    build_configuration: ApplicationBuildConfiguration;
    health_check_path: string;
    health_check_port: number | null;
    created_by: string;
    created_at: string | null;
    updated_at: string | null;
    archived_at: string | null;
    status: 'active' | 'archived';
    environments_count: number;
    repository: ApplicationRepository | Record<string, never>;
}

export interface EnvironmentSummary {
    id: string;
    organization_id: string;
    application_id: string;
    name: string;
    branch: string;
    is_auto_deploy: boolean;
    status: 'active' | 'disabled';
    is_disabled: boolean;
    deployment_strategy: 'blue_green';
    health_check_path: string | null;
    health_check_port: number | null;
    public_host: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface EnvironmentVariableSummary {
    key: string;
    is_secret: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export type DeploymentStatus =
    | 'queued'
    | 'cloning'
    | 'building'
    | 'pushing'
    | 'deploying'
    | 'health_checking'
    | 'succeeded'
    | 'failed'
    | 'cancelled';

export interface DeploymentActor {
    id: string;
    name: string;
}

export interface DeploymentSummary {
    id: string;
    status: DeploymentStatus;
    commit_sha: string;
    branch: string | null;
    trigger_type: string;
    image_digest: string | null;
    image_uri: string | null;
    environment: {
        id: string;
        name: string;
    };
    actor: DeploymentActor | null;
    failure_code: string | null;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
}

export interface DeploymentDetail {
    id: string;
    status: DeploymentStatus;
    commit_sha: string;
    branch: string | null;
    trigger_type: string;
    image_digest: string | null;
    image_uri: string | null;
    actor: DeploymentActor | null;
    environment: {
        id: string;
        name: string;
        public_host: string | null;
    };
    application: {
        id: string;
        name: string;
        slug: string;
    };
    failure_code: string | null;
    failure_reason: string | null;
    cancellation_requested_at: string | null;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    duration_seconds: number | null;
}

export interface DeploymentStep {
    id: string;
    name: string;
    attempt: number;
    status: string;
    started_at: string | null;
    finished_at: string | null;
    error_code: string | null;
}

export interface DeploymentEvent {
    sequence: number;
    type: string;
    message: string | null;
    metadata: Record<string, unknown> | null;
    created_at: string | null;
}

/** One entry of the `GET /deployments/{id}/logs` list envelope (DF-020/DF-027). */
export interface DeploymentLogChunkSummary {
    sequence: number;
    step: string | null;
    size_bytes: number;
    url: string;
}

export interface DeploymentLogListResponse {
    data: {
        chunks: DeploymentLogChunkSummary[];
        next_cursor: number | null;
    };
    meta?: {
        request_id?: string | null;
        next_cursor?: number | null;
    };
}

/** A log chunk with its proxied content resolved (content proxy: DF-027). */
export interface DeploymentLogChunk {
    sequence: number;
    step: string | null;
    content?: string;
    error?: boolean;
}

export interface DeploymentRelease {
    id: string;
    slot: string;
    status: string;
    image_digest: string | null;
    activated_at: string | null;
    /** Present on the rollback release list (DF-028). */
    deployment_id?: string;
    /** True for the release created by the deployment being viewed. */
    is_current_source?: boolean;
}

/** `202` body of `POST /deployments/{id}/rollback` (DF-028). */
export interface RollbackCreatedDeployment {
    id: string;
    status: 'queued';
    rollback_of_deployment_id: string;
    target_release_id: string | null;
    environment_id: string;
}

/** Notification types emitted by the control plane (DF-029). */
export type NotificationType = 'deployment.failed';

/** Payload carried in a notification's `data` column (DF-029). */
export interface NotificationData {
    deployment_id?: string | null;
    environment_id?: string | null;
    application_id?: string | null;
    status?: string | null;
    failure_code?: string | null;
}

export interface AppNotification {
    id: string;
    type: NotificationType | string;
    data: NotificationData;
    read_at: string | null;
    created_at: string | null;
}

export interface Paginator<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links?: Array<{ url: string | null; label: string; active: boolean }> | null;
}

export interface SharedProps {
    auth: {
        user: User | null;
    };
    status: string | null;
    error: string | null;
    organizations: OrganizationSummary[];
    /** Unread notification count for the layout bell (DF-029); absent/0 when unauthenticated. */
    notificationUnreadCount?: number;
    /** Tenant context on organization-scoped pages; used by the shell for nav and context. */
    organization?: {
        slug?: string;
        name?: string;
    } | null;
    [key: string]: unknown;
}
