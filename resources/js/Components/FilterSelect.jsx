import { dropdownProps, optionClassName } from '@/Components/SelectOptions';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';

// shadcn's Select can't hold an empty value, so "any" stands for no filter.
const ANY = 'any';

/**
 * A labelled filter dropdown with an "any" choice first. `options` maps
 * each value to its label.
 */
export default function FilterSelect({ id, label, value, onChange, anyLabel, options }) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id} className="text-xs text-muted-foreground">
                {label}
            </Label>
            <Select value={value ? String(value) : ANY} onValueChange={(next) => onChange(next === ANY ? '' : next)}>
                <SelectTrigger id={id} className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent {...dropdownProps}>
                    <SelectItem value={ANY} className={optionClassName}>
                        {anyLabel}
                    </SelectItem>
                    {Object.entries(options).map(([optionValue, optionLabel]) => (
                        <SelectItem key={optionValue} value={String(optionValue)} className={optionClassName}>
                            {optionLabel}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}
