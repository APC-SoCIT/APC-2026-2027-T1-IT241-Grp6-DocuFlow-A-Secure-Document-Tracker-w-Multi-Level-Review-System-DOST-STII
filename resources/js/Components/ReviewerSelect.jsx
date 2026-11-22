import FieldError from '@/Components/FieldError';
import { ReviewerOption, dropdownProps, optionClassName } from '@/Components/SelectOptions';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/Components/ui/select';

/**
 * Pick a reviewer (name and email) into the useForm() field first_reviewer_id.
 * Used by submit, and by resubmit when the first reviewer is no longer available.
 */
export default function ReviewerSelect({ form, label, reviewers }) {
    const { data, setData, errors } = form;
    const error = errors.first_reviewer_id;

    return (
        <div className="grid gap-2">
            <Label htmlFor="first_reviewer_id">{label}</Label>
            <Select value={data.first_reviewer_id} onValueChange={(value) => setData('first_reviewer_id', value)}>
                <SelectTrigger id="first_reviewer_id" className="w-full" aria-invalid={!!error}>
                    <SelectValue placeholder="Select a reviewer" />
                </SelectTrigger>
                <SelectContent {...dropdownProps}>
                    <SelectGroup>
                        <SelectLabel>{label}</SelectLabel>
                        {reviewers.map((reviewer) => (
                            <SelectItem key={reviewer.id} value={String(reviewer.id)} className={optionClassName}>
                                <ReviewerOption name={reviewer.name} email={reviewer.email} />
                            </SelectItem>
                        ))}
                    </SelectGroup>
                </SelectContent>
            </Select>
            <FieldError message={error} />
        </div>
    );
}

// A note in a soft box, e.g. who the document goes to. `alert` uses the returned rust.
export function ReviewerNote({ children, alert = false }) {
    return (
        <p
            role={alert ? 'alert' : undefined}
            className={
                alert
                    ? 'rounded-lg bg-status-returned-bg px-3.5 py-3 text-[13px] text-status-returned'
                    : 'rounded-lg bg-muted/60 px-3.5 py-3 text-[13px] leading-relaxed'
            }
        >
            {children}
        </p>
    );
}
