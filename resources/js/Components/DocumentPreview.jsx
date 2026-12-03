import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogTitle } from '@/Components/ui/dialog';
import { attachmentKind, attachmentName } from '@/lib/attachments';
import { formatFileSize } from '@/lib/format';
import { cn } from '@/lib/utils';
import { CircleAlertIcon, DownloadIcon, ExternalLinkIcon, HistoryIcon, Maximize2Icon } from 'lucide-react';
import { useState } from 'react';

// "Open in Google Workspace" for a link, "Download" for a file, or nothing for a missing file.
function AttachmentAction({ attachment, variant = 'ghost', size = 'sm', className }) {
    if (attachment.kind === 'link') {
        return (
            <Button variant={variant} size={size} className={className} asChild>
                <a href={attachment.url} target="_blank" rel="noreferrer">
                    <ExternalLinkIcon data-icon="inline-start" aria-hidden="true" />
                    Open in Google Workspace
                </a>
            </Button>
        );
    }

    if (!attachment.download_url) return null;

    return (
        <Button variant={variant} size={size} className={className} asChild>
            <a href={attachment.download_url}>
                <DownloadIcon data-icon="inline-start" aria-hidden="true" />
                Download
            </a>
        </Button>
    );
}

// Shown instead of the document when it can't be embedded here.
function NotPreviewable({ attachment, name }) {
    const kind = attachmentKind(attachment);
    const KindIcon = kind.icon;

    if (attachment.missing) {
        return (
            <div role="alert" className="flex max-w-sm flex-col items-center text-center">
                <CircleAlertIcon aria-hidden="true" className="size-8 text-destructive" />
                <p className="mt-3 font-medium">{name} is unavailable</p>
                <p className="mt-1 text-muted-foreground">The document's details, remarks and history are still available.</p>
            </div>
        );
    }

    return (
        <div className="flex max-w-sm flex-col items-center text-center">
            <span className="flex size-12 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                <KindIcon aria-hidden="true" className="size-6" />
            </span>
            <p className="mt-3 font-medium break-all">{name}</p>
            <p className="mt-0.5 text-xs text-muted-foreground">
                {[kind.label, formatFileSize(attachment.size)].filter(Boolean).join(' · ')}
            </p>
            <p className="mt-3 text-muted-foreground">
                {attachment.kind === 'link'
                    ? "This link can't be previewed here."
                    : "This file can't be previewed here. Download it to read it."}
            </p>
            <AttachmentAction attachment={attachment} variant="outline" size="default" className="mt-4" />
        </div>
    );
}

// Under every Google preview.
function GooglePreviewNote() {
    return (
        <p className="shrink-0 border-t bg-background px-4 py-2 text-xs text-muted-foreground">
            If Google asks you to request access, ask the submitter to share the file with you.
        </p>
    );
}

/**
 * Left-hand preview panel for one submission's links or files. With several
 * attachments, a tab strip picks which one to show. Google links embed via
 * /preview and PDFs in an iframe; Word and Excel files can only be downloaded.
 * `viewing` names an older submission shown instead of the latest one.
 */
export default function DocumentPreview({ attachments, title, viewing = null, onShowLatest }) {
    const [selectedId, setSelectedId] = useState(attachments[0]?.id);
    const [fullView, setFullView] = useState(false);

    const selected = attachments.find((a) => a.id === selectedId) ?? attachments[0];

    if (!selected) {
        return (
            <Card className="h-full min-h-96 items-center justify-center p-8 text-muted-foreground">
                No links or files were attached.
            </Card>
        );
    }

    const name = attachmentName(selected, attachments);
    const canEmbed = Boolean(selected.embed_url);

    return (
        <Card className="h-full min-h-96 gap-0 py-0">
            <div className="flex h-11 shrink-0 items-center gap-2 border-b pr-2 pl-4">
                <span className="text-[13px] font-medium">Preview</span>
                <div className="ml-auto flex items-center gap-0.5">
                    {canEmbed && (
                        <Button variant="ghost" size="sm" onClick={() => setFullView(true)}>
                            <Maximize2Icon data-icon="inline-start" aria-hidden="true" />
                            Full view
                        </Button>
                    )}
                    <AttachmentAction attachment={selected} />
                </div>
            </div>

            {viewing && (
                <div className="flex shrink-0 items-center gap-2 border-b bg-muted/50 py-1.5 pr-2 pl-4 text-[13px]">
                    <HistoryIcon aria-hidden="true" className="size-4 text-muted-foreground" />
                    <span className="min-w-0 flex-1 truncate">
                        Showing the <span className="font-medium">{viewing}</span>, not the latest submission.
                    </span>
                    <Button variant="ghost" size="sm" onClick={onShowLatest}>
                        Show latest
                    </Button>
                </div>
            )}

            {attachments.length > 1 && (
                <div role="tablist" aria-label="Attachments" className="flex shrink-0 gap-1 overflow-x-auto border-b px-2 py-1.5">
                    {attachments.map((attachment) => {
                        const kind = attachmentKind(attachment);
                        const KindIcon = kind.icon;
                        const isSelected = attachment.id === selected.id;
                        return (
                            <button
                                key={attachment.id}
                                type="button"
                                role="tab"
                                aria-selected={isSelected}
                                title={attachment.kind === 'link' ? attachment.url : attachment.name}
                                onClick={() => setSelectedId(attachment.id)}
                                className={cn(
                                    'flex max-w-56 shrink-0 items-center gap-1.5 rounded-md px-2 py-1 text-xs font-medium whitespace-nowrap text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none',
                                    isSelected && 'bg-muted text-foreground',
                                    attachment.missing && 'text-destructive',
                                )}
                            >
                                <KindIcon aria-hidden="true" className="size-3.5 shrink-0" />
                                <span className="truncate">{attachmentName(attachment, attachments)}</span>
                            </button>
                        );
                    })}
                </div>
            )}

            {canEmbed ? (
                <>
                    <div className="min-h-0 flex-1">
                        <iframe
                            key={selected.id}
                            src={selected.embed_url}
                            title={`Preview of ${title}: ${name}`}
                            className="size-full bg-background"
                        />
                    </div>
                    {selected.kind === 'link' && <GooglePreviewNote />}
                </>
            ) : (
                <div className="flex flex-1 items-center justify-center p-8">
                    <NotPreviewable attachment={selected} name={name} />
                </div>
            )}

            {/* Full view: the document fills the screen, like a file viewer. */}
            <Dialog open={fullView} onOpenChange={setFullView}>
                <DialogContent
                    showCloseButton={false}
                    className="top-0 left-0 flex h-svh w-screen max-w-none translate-x-0 translate-y-0 flex-col gap-0 rounded-none p-0 ring-0 sm:max-w-none"
                >
                    <div className="flex h-12 shrink-0 items-center gap-3 bg-foreground px-4 text-background">
                        <div className="flex min-w-0 items-baseline gap-2">
                            <DialogTitle className="truncate text-sm font-semibold">{title}</DialogTitle>
                            <DialogDescription className="hidden truncate text-xs text-background/60 sm:block">
                                {name}
                            </DialogDescription>
                        </div>
                        <div className="ml-auto flex items-center gap-2">
                            <AttachmentAction
                                attachment={selected}
                                className="text-background hover:bg-background/10 hover:text-background"
                            />
                            <DialogClose asChild>
                                <Button variant="secondary" size="sm">
                                    Close
                                </Button>
                            </DialogClose>
                        </div>
                    </div>
                    <div className="min-h-0 flex-1 bg-muted p-0 sm:p-4">
                        <div className="mx-auto size-full max-w-6xl overflow-hidden bg-background sm:rounded-md sm:ring-1 sm:ring-foreground/10">
                            {fullView && (
                                <iframe src={selected.embed_url} title={`${title}: ${name}`} className="size-full bg-background" />
                            )}
                        </div>
                    </div>
                    {selected.kind === 'link' && <GooglePreviewNote />}
                </DialogContent>
            </Dialog>
        </Card>
    );
}
