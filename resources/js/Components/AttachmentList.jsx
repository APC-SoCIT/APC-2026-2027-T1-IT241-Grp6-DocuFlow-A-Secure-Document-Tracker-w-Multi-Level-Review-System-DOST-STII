import { Badge } from '@/Components/ui/badge';
import { attachmentKind, attachmentName } from '@/lib/attachments';
import { formatFileSize } from '@/lib/format';

/**
 * A submission's links or files as a compact list: each link opens in a new
 * tab, each file downloads.
 */
export default function AttachmentList({ attachments }) {
    if (attachments.length === 0) {
        return <span className="text-muted-foreground">None</span>;
    }

    return (
        <ul className="grid gap-1.5">
            {attachments.map((attachment) => {
                const kind = attachmentKind(attachment);
                const KindIcon = kind.icon;
                const name = attachmentName(attachment, attachments);
                const href = attachment.kind === 'link' ? attachment.url : attachment.download_url;
                const size = attachment.kind === 'file' ? formatFileSize(attachment.size) : null;

                return (
                    <li key={attachment.id} className="flex min-w-0 items-center gap-2">
                        <KindIcon aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
                        {href ? (
                            <a
                                href={href}
                                target={attachment.kind === 'link' ? '_blank' : undefined}
                                rel="noreferrer"
                                title={attachment.kind === 'link' ? attachment.url : `Download ${attachment.name}`}
                                className="min-w-0 truncate underline decoration-muted-foreground/50 underline-offset-4 hover:decoration-foreground"
                            >
                                {name}
                            </a>
                        ) : (
                            <span className="min-w-0 truncate text-muted-foreground">{name} (unavailable)</span>
                        )}
                        {size && <span className="shrink-0 text-xs font-normal text-muted-foreground">{size}</span>}
                        {attachment.not_shared && (
                            <Badge variant="secondary" className="shrink-0 text-muted-foreground">
                                Not shared with DocuFlow
                            </Badge>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
