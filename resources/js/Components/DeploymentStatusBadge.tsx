import { deploymentStatusLabel } from '../lib/deployments';
import StatusBadge from './StatusBadge';

interface DeploymentStatusBadgeProps {
    status: string;
    kind: 'deployment' | 'step' | 'release';
}

/**
 * Status badge for deployment, step, and release states. Deployment labels
 * follow docs/STATE-MACHINES.md (for example `succeeded` is "Deployed"),
 * while step states keep their own labels ("Succeeded"). Text always
 * accompanies color (UI-SPEC §4).
 */
export default function DeploymentStatusBadge({ status, kind }: DeploymentStatusBadgeProps) {
    return <StatusBadge status={status} label={kind === 'deployment' ? deploymentStatusLabel(status) : undefined} />;
}
