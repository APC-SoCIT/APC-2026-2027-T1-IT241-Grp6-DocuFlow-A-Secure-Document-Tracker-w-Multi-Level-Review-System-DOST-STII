import { Button } from '@/Components/ui/button';
import { Loader2Icon } from 'lucide-react';

/**
 * Form submit button that shows what's happening while the request runs,
 * including the upload percentage when a file is being sent.
 */
export default function SubmitButton({ processing, progress, busyLabel, form, disabled = false, children }) {
    const percentage = progress?.percentage;

    return (
        <Button type="submit" form={form} disabled={processing || disabled}>
            {processing && <Loader2Icon className="animate-spin" aria-hidden="true" />}
            {!processing
                ? children
                : percentage !== undefined && percentage < 100
                  ? `Uploading ${percentage}%`
                  : busyLabel}
        </Button>
    );
}
