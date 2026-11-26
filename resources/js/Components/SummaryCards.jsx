import { Card } from '@/Components/ui/card';
import { cn } from '@/lib/utils';
import {
    BanIcon,
    ChevronsRightIcon,
    CircleCheckIcon,
    CircleDotIcon,
    ClipboardCheckIcon,
    ClockIcon,
    FileTextIcon,
    FilesIcon,
    HourglassIcon,
    RefreshCwIcon,
    TimerIcon,
    TriangleAlertIcon,
    Undo2Icon,
} from 'lucide-react';

const PENDING = { icon: ClockIcon, tone: 'bg-status-pending-bg text-status-pending' };
const RETURNED = { icon: Undo2Icon, tone: 'bg-status-returned-bg text-status-returned' };
const APPROVED = { icon: CircleCheckIcon, tone: 'bg-status-approved-bg text-status-approved' };
const NEUTRAL = 'bg-muted text-muted-foreground';

// Icon and icon color per summary item (the key comes from the server). The
// status colors stay on the icon; the numbers are always plain ink.
const LOOK = {
    submitted: { icon: FileTextIcon, tone: NEUTRAL },
    total: { icon: FilesIcon, tone: NEUTRAL },
    type: { icon: FileTextIcon, tone: NEUTRAL },
    resubmissions: { icon: RefreshCwIcon, tone: NEUTRAL },
    reviewed: { icon: ClipboardCheckIcon, tone: NEUTRAL },
    forwarded: { icon: ChevronsRightIcon, tone: NEUTRAL },
    endorsed: { icon: ChevronsRightIcon, tone: NEUTRAL },
    tat: { icon: TimerIcon, tone: NEUTRAL },
    new: { icon: CircleDotIcon, tone: NEUTRAL },
    ongoing: { icon: HourglassIcon, tone: NEUTRAL },
    pending: PENDING,
    returned: RETURNED,
    approved: APPROVED,
    overdue: { icon: TriangleAlertIcon, tone: RETURNED.tone },
    'status:pending_l1_review': PENDING,
    'status:pending_l2_review': PENDING,
    'status:pending_l3_review': PENDING,
    'status:returned_to_source': RETURNED,
    'status:approved_complete': APPROVED,
    'status:cancelled_by_source': { icon: BanIcon, tone: NEUTRAL },
};

function format(value) {
    if (value === null || value === undefined) return '—';
    return Number.isInteger(value) ? value.toLocaleString('en-PH') : value.toLocaleString('en-PH', { maximumFractionDigits: 1 });
}

function Tile({ item }) {
    const look = LOOK[item.key] ?? { icon: FileTextIcon, tone: NEUTRAL };
    const Icon = look.icon;
    const empty = item.value === null || item.value === undefined;

    return (
        <Card className="gap-0 px-4 py-3.5">
            <div className="flex items-start justify-between gap-2">
                <span className="text-[13px] leading-snug text-muted-foreground">{item.label}</span>
                <span className={cn('flex size-6 shrink-0 items-center justify-center rounded-md', look.tone)}>
                    <Icon aria-hidden="true" className="size-3.5" />
                </span>
            </div>
            {/* Pinned to the bottom, so numbers line up whether the label takes one line or two. */}
            <p className="mt-auto flex items-baseline gap-1.5 pt-1.5">
                <span className="text-2xl font-semibold tracking-tight">{format(item.value)}</span>
                {item.unit && !empty && <span className="text-xs text-muted-foreground">{item.unit}</span>}
            </p>
        </Card>
    );
}

/**
 * Summary numbers as tiles: a label, a number, and an icon. Groups come
 * from the server: [{ title, items: [{ key, label, value, unit }] }].
 */
export default function SummaryCards({ groups }) {
    if (!groups?.length) return null;

    return (
        <div className="space-y-4">
            {groups.map((group, index) => (
                <section key={group.title ?? index} aria-label={group.title ?? 'Summary'} className="space-y-2">
                    {group.title && <h2 className="text-xs font-medium text-muted-foreground">{group.title}</h2>}
                    {/* More than six tiles: two even rows of four instead of a lone tile on a second row. */}
                    <div
                        className={cn(
                            'grid gap-3',
                            group.items.length > 6
                                ? 'grid-cols-2 lg:grid-cols-4'
                                : 'grid-cols-[repeat(auto-fill,minmax(10rem,1fr))]',
                        )}
                    >
                        {group.items.map((item) => (
                            <Tile key={`${item.key}-${item.label}`} item={item} />
                        ))}
                    </div>
                </section>
            ))}
        </div>
    );
}
