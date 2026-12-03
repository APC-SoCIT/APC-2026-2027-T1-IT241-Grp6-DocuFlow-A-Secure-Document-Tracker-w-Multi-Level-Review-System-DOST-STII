import { FileIcon, FileSpreadsheetIcon, FileTextIcon, LinkIcon } from 'lucide-react';

const FILE_KINDS = {
    pdf: { label: 'PDF', icon: FileTextIcon },
    docx: { label: 'Word document', icon: FileTextIcon },
    xlsx: { label: 'Excel spreadsheet', icon: FileSpreadsheetIcon },
};

// What kind of Google file a link points to, from its address.
export function linkKindLabel(url) {
    if (/\/document\//.test(url)) return 'Google Docs';
    if (/\/spreadsheets\//.test(url)) return 'Google Sheets';
    if (/\/presentation\//.test(url)) return 'Google Slides';
    if (/^https:\/\/drive\.google\.com\//.test(url)) return 'Google Drive file';
    return 'Google Workspace link';
}

// Label and icon for an attachment row from the server ({ kind, extension, url }).
export function attachmentKind(attachment) {
    if (attachment.kind === 'link') {
        return { label: linkKindLabel(attachment.url), icon: LinkIcon };
    }
    return FILE_KINDS[attachment.extension] ?? { label: 'Uploaded file', icon: FileIcon };
}

// Short name for lists and tabs: the file name (a link's title in Google), or
// "Google Docs 2" for the second link without one.
export function attachmentName(attachment, attachments) {
    if (attachment.kind !== 'link' || attachment.name) return attachment.name;

    const label = linkKindLabel(attachment.url);
    const sameKind = attachments.filter((a) => a.kind === 'link' && linkKindLabel(a.url) === label);
    return sameKind.length > 1 ? `${label} ${sameKind.indexOf(attachment) + 1}` : label;
}
