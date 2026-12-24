import type { ComponentProps } from 'react';

import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A labelled input with its hint and error tied to it for screen readers.
 */
export function FormField({
    id,
    label,
    hint,
    error,
    ...input
}: ComponentProps<typeof Input> & {
    id: string;
    label: string;
    hint?: string;
    error?: string;
}) {
    return (
        <div className="flex flex-col gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                name={id}
                aria-invalid={error !== undefined}
                aria-describedby={
                    [hint && `${id}-hint`, error && `${id}-error`]
                        .filter(Boolean)
                        .join(' ') || undefined
                }
                {...input}
            />
            {hint && (
                <p id={`${id}-hint`} className="text-xs text-muted-foreground">
                    {hint}
                </p>
            )}
            {error && (
                <p
                    id={`${id}-error`}
                    role="alert"
                    className="text-sm text-destructive"
                >
                    {error}
                </p>
            )}
        </div>
    );
}
