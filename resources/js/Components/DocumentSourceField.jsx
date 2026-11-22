import FieldError from '@/Components/FieldError';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Tabs, TabsList, TabsTrigger } from '@/Components/ui/tabs';
import { formatFileSize } from '@/lib/format';
import { cn } from '@/lib/utils';
import { FileIcon, LinkIcon, PlusIcon, UploadIcon, XIcon } from 'lucide-react';
import { useId, useRef, useState } from 'react';

const ACCEPTED_EXTENSIONS = ['pdf', 'docx', 'xlsx'];

function extensionOf(name) {
    return name.includes('.') ? name.split('.').pop().toLowerCase() : '';
}

function megabytes(bytes) {
    return `${Math.round(bytes / 1024 / 1024)} MB`;
}

/**
 * Google Workspace links OR files, never both. Expects the useForm() fields
 * source_type ('link' or 'file'), links (list of strings) and files (list of
 * File). Both lists are kept while switching; onlyChosenSource() sends just
 * the chosen one. Used by submit and resubmit.
 */
export default function DocumentSourceField({ form, label = 'Attachments', googleAccountEmail, limits }) {
    const { data, setData, errors, clearErrors } = form;
    const labelId = useId();

    // Clear the server errors for these fields and everything under them (links.0, files.2...).
    function clear(...fields) {
        const keys = Object.keys(errors).filter((key) => fields.some((f) => key === f || key.startsWith(`${f}.`)));
        if (keys.length) clearErrors(...keys);
    }

    const error = errors.source_type ?? errors.links ?? errors.files;

    return (
        <div role="group" aria-labelledby={labelId} className="grid gap-3">
            <Label id={labelId} asChild>
                <span>{label}</span>
            </Label>

            <Tabs
                value={data.source_type}
                onValueChange={(value) => {
                    clear('source_type', 'links', 'files');
                    setData('source_type', value);
                }}
            >
                <TabsList className="w-full">
                    <TabsTrigger value="link">
                        <LinkIcon aria-hidden="true" />
                        Google Workspace links
                    </TabsTrigger>
                    <TabsTrigger value="file">
                        <UploadIcon aria-hidden="true" />
                        Files
                    </TabsTrigger>
                </TabsList>
            </Tabs>

            {data.source_type === 'link' ? (
                <LinksInput form={form} clear={clear} googleAccountEmail={googleAccountEmail} limits={limits} />
            ) : (
                <FilesInput form={form} clear={clear} limits={limits} />
            )}

            <FieldError message={error} />
        </div>
    );
}

function LinksInput({ form, clear, googleAccountEmail, limits }) {
    const { data, setData, errors, clearErrors } = form;

    function change(index, value) {
        setData('links', data.links.map((link, i) => (i === index ? value : link)));
        if (errors[`links.${index}`]) clearErrors(`links.${index}`);
    }

    function add() {
        const index = data.links.length;
        setData('links', [...data.links, '']);
        setTimeout(() => document.getElementById(`link-${index}`)?.focus(), 0);
    }

    function remove(index) {
        // Row numbers shift, so the per-row server errors no longer line up.
        clear('links');
        setData('links', data.links.filter((_, i) => i !== index));
    }

    return (
        <div className="grid gap-2">
            {data.links.map((link, index) => (
                <div key={index} className="grid gap-1.5">
                    <div className="flex items-center gap-2">
                        <div className="relative min-w-0 flex-1">
                            <LinkIcon
                                aria-hidden="true"
                                className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                            />
                            <Input
                                id={`link-${index}`}
                                type="url"
                                inputMode="url"
                                placeholder="https://docs.google.com/..."
                                value={link}
                                onChange={(e) => change(index, e.target.value)}
                                aria-label={`Google Workspace link ${index + 1}`}
                                aria-invalid={!!errors[`links.${index}`]}
                                className="pl-8"
                            />
                        </div>
                        {data.links.length > 1 && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={`Remove link ${index + 1}`}
                                onClick={() => remove(index)}
                            >
                                <XIcon aria-hidden="true" />
                            </Button>
                        )}
                    </div>
                    <FieldError message={errors[`links.${index}`]} />
                </div>
            ))}

            <div className="flex items-center justify-between gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={add}
                    disabled={data.links.length >= limits.maxLinks}
                >
                    <PlusIcon data-icon="inline-start" aria-hidden="true" />
                    Add another link
                </Button>
                <span className="text-xs text-muted-foreground tabular-nums">
                    {data.links.length} of {limits.maxLinks}
                </span>
            </div>

            <p className="rounded-lg bg-muted/60 px-3.5 py-3 text-[13px] leading-relaxed">
                Before submitting, give the reviewer <strong>Commenter</strong> access and share each file with{' '}
                <strong className="break-words">{googleAccountEmail}</strong> as <strong>Viewer</strong>.
            </p>
        </div>
    );
}

function FilesInput({ form, clear, limits }) {
    const { data, setData, errors } = form;
    const input = useRef(null);
    const [notAdded, setNotAdded] = useState([]);
    const [dragging, setDragging] = useState(false);

    const total = data.files.reduce((sum, file) => sum + file.size, 0);

    // Same limits as the server, so a file that would be rejected is never sent.
    function add(chosen) {
        clear('source_type', 'files');
        const added = [];
        const problems = [];
        let size = total;

        for (const file of chosen) {
            const isListed = [...data.files, ...added].some((f) => f.name === file.name && f.size === file.size);
            if (isListed) {
                problems.push(`${file.name} is already in the list.`);
            } else if (!ACCEPTED_EXTENSIONS.includes(extensionOf(file.name))) {
                problems.push(`${file.name} must be a PDF, DOCX or XLSX file.`);
            } else if (file.size > limits.maxFileBytes) {
                problems.push(`${file.name} must be ${megabytes(limits.maxFileBytes)} or smaller.`);
            } else if (data.files.length + added.length >= limits.maxFiles) {
                problems.push(`${file.name} wasn't added: you can upload up to ${limits.maxFiles} files at a time.`);
            } else if (size + file.size > limits.maxTotalBytes) {
                problems.push(`${file.name} wasn't added: the files must be ${megabytes(limits.maxTotalBytes)} or smaller in total.`);
            } else {
                added.push(file);
                size += file.size;
            }
        }

        setNotAdded(problems);
        if (added.length) setData('files', [...data.files, ...added]);
    }

    function remove(index) {
        // Row numbers shift, so the per-file server errors no longer line up.
        clear('source_type', 'files');
        setNotAdded([]);
        setData('files', data.files.filter((_, i) => i !== index));
    }

    return (
        <div className="grid gap-2">
            <input
                ref={input}
                type="file"
                multiple
                accept=".pdf,.docx,.xlsx"
                onChange={(e) => {
                    add([...e.target.files]);
                    e.target.value = '';
                }}
                className="sr-only"
                tabIndex={-1}
                aria-label="Choose files"
            />

            <button
                type="button"
                onClick={() => input.current?.click()}
                onDragOver={(e) => {
                    e.preventDefault();
                    setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={(e) => {
                    e.preventDefault();
                    setDragging(false);
                    add([...e.dataTransfer.files]);
                }}
                aria-invalid={!!errors.files}
                className={cn(
                    'flex w-full flex-col items-center gap-1 rounded-lg border border-dashed px-4 py-5 text-center text-sm transition-colors hover:border-foreground/30 hover:bg-muted/40 focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none',
                    dragging && 'border-foreground/40 bg-muted/50',
                    errors.files && 'border-destructive',
                )}
            >
                <UploadIcon aria-hidden="true" className="mb-1 size-5 text-muted-foreground" />
                <span className="font-medium">{data.files.length ? 'Add more files' : 'Choose files'} or drag them here</span>
                <span className="text-xs text-muted-foreground">
                    PDF, DOCX or XLSX · up to {megabytes(limits.maxFileBytes)} each, {megabytes(limits.maxTotalBytes)} in total
                </span>
            </button>

            {data.files.length > 0 && (
                <>
                    <ul className="divide-y rounded-lg border">
                        {data.files.map((file, index) => {
                            const fileError = errors[`files.${index}`];
                            return (
                                <li
                                    key={`${file.name}-${file.size}-${file.lastModified}`}
                                    className={cn('flex items-center gap-3 py-2 pr-1.5 pl-3', fileError && 'bg-destructive/5')}
                                >
                                    <FileIcon aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-sm font-medium">{file.name}</span>
                                        <span className="block text-xs text-muted-foreground">{formatFileSize(file.size)}</span>
                                        {fileError && <span className="block text-xs text-destructive">{fileError}</span>}
                                    </span>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-sm"
                                        aria-label={`Remove ${file.name}`}
                                        onClick={() => remove(index)}
                                    >
                                        <XIcon aria-hidden="true" />
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>
                    <p className="text-xs text-muted-foreground tabular-nums">
                        {data.files.length} {data.files.length === 1 ? 'file' : 'files'} · {formatFileSize(total)} of{' '}
                        {megabytes(limits.maxTotalBytes)}
                    </p>
                </>
            )}

            {notAdded.map((message) => (
                <FieldError key={message} message={message} />
            ))}
        </div>
    );
}

// Send only the chosen kind of attachment.
export function onlyChosenSource({ links, files, ...form }) {
    return form.source_type === 'link' ? { ...form, links } : { ...form, files };
}
