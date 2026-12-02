import { Badge } from '@/Components/ui/badge';
import { cn } from '@/lib/utils';
import { BanIcon, CircleCheckIcon, ClockIcon, Undo2Icon } from 'lucide-react';

// Labels use the use case documents' exact wording. Colors (app.css custom
// section) and icons keep pending, returned, approved and cancelled easy to
// tell apart.
const PENDING = { className: 'bg-status-pending-bg text-status-pending', icon: ClockIcon };

const STATUSES = {
    'Pending Level 1 Review': { label: 'Pending Level 1 Review', ...PENDING },
    'Pending Level 2 Review': { label: 'Pending Level 2 Review', ...PENDING },
    'Pending Level 3 Review': { label: 'Pending Level 3 Review', ...PENDING },
    'Returned to Source': {
        label: 'Returned to Source',
        className: 'bg-status-returned-bg text-status-returned',
        icon: Undo2Icon,
    },
    'Approved - Complete': {
        label: 'Approved - Complete',
        className: 'bg-status-approved-bg text-status-approved',
        icon: CircleCheckIcon,
    },
    // Neutral gray: withdrawn by the submitter, not a review outcome.
    'Cancelled by Source': {
        label: 'Cancelled by Source',
        className: 'bg-status-cancelled-bg text-status-cancelled',
        icon: BanIcon,
    },
};

export default function StatusBadge({ status, className }) {
    const config = STATUSES[status];

    if (!config) {
        return (
            <Badge variant="secondary" className={className}>
                {status}
            </Badge>
        );
    }

    const Icon = config.icon;

    return (
        <Badge className={cn('font-semibold', config.className, className)}>
            <Icon data-icon="inline-start" aria-hidden="true" />
            {config.label}
        </Badge>
    );
}
