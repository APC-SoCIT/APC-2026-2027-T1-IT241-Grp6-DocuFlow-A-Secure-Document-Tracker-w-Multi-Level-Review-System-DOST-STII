import { Badge } from '@/Components/ui/badge';
import { cn } from '@/lib/utils';
import { TriangleAlertIcon } from 'lucide-react';

/**
 * TAT in working days, "(final)" once the document left the reviewer, and
 * a rust "Overdue" marker after more than 5 working days.
 */
export default function Tat({ days, isFinal, isOverdue, className }) {
    if (days === null || days === undefined) {
        return '—';
    }

    return (
        <span className={cn('inline-flex flex-wrap items-center gap-2', className)}>
            <span className={isOverdue ? 'font-medium text-status-returned' : undefined}>
                {days} {days === 1 ? 'working day' : 'working days'}
            </span>
            {isFinal && <span className="text-muted-foreground">(final)</span>}
            {isOverdue && (
                <Badge className="bg-status-returned-bg font-semibold text-status-returned">
                    <TriangleAlertIcon data-icon="inline-start" aria-hidden="true" />
                    Overdue
                </Badge>
            )}
        </span>
    );
}
