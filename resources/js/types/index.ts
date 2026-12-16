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

export interface SharedProps {
    auth: {
        user: User | null;
    };
    status: string | null;
    error: string | null;
    organizations: OrganizationSummary[];
    [key: string]: unknown;
}
