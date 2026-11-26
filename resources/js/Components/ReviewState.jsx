import { Badge } from '@/Components/ui/badge';
import { cn } from '@/lib/utils';

// Story #27: New = assigned, not opened yet; Ongoing = opened, no action yet.
// Light tints (app.css custom section) with a small dot, as they have no icon.
const STATES = {
    new: { label: 'New', className: 'bg-review-new-bg text-review-new' },
    ongoing: { label: 'Ongoing', className: 'bg-review-ongoing-bg text-review-ongoing' },
};

export default function ReviewState({ state, className }) {
    const config = STATES[state];
    if (!config) {
        return null;
    }

    return (
        <Badge className={cn('font-medium', config.className, className)}>
            <span aria-hidden="true" className="size-1.5 shrink-0 rounded-full bg-current" />
            {config.label}
        </Badge>
    );
}
