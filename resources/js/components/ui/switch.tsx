import * as React from 'react';
import { cn } from '@/lib/utils';

type SwitchSize = 'default' | 'lg';
type SwitchVariant = 'default' | 'emerald';

export type SwitchProps = Omit<
    React.ComponentProps<'button'>,
    'onChange' | 'role'
> & {
    checked?: boolean;
    defaultChecked?: boolean;
    onCheckedChange?: (checked: boolean) => void;
    size?: SwitchSize;
    variant?: SwitchVariant;
};

function Switch({
    className,
    checked,
    defaultChecked = false,
    onCheckedChange,
    disabled = false,
    size = 'default',
    variant = 'default',
    onClick,
    ...props
}: SwitchProps) {
    const [uncontrolledChecked, setUncontrolledChecked] =
        React.useState(defaultChecked);
    const isControlled = checked !== undefined;
    const isChecked = isControlled ? checked : uncontrolledChecked;

    const handleClick = (event: React.MouseEvent<HTMLButtonElement>) => {
        onClick?.(event);
        if (event.defaultPrevented || disabled) {
            return;
        }
        const nextChecked = !isChecked;
        if (!isControlled) {
            setUncontrolledChecked(nextChecked);
        }
        onCheckedChange?.(nextChecked);
    };

    const trackSizeClasses =
        size === 'lg' ? 'h-7 w-12 p-0.5' : 'h-5 w-9 p-0.5';

    const thumbSizeClasses =
        size === 'lg'
            ? 'size-6 data-[state=checked]:translate-x-5 data-[state=unchecked]:translate-x-0'
            : 'size-4 data-[state=checked]:translate-x-4 data-[state=unchecked]:translate-x-0';

    const trackVariantClasses =
        variant === 'emerald'
            ? 'data-[state=checked]:bg-emerald-600 dark:data-[state=checked]:bg-emerald-500 data-[state=unchecked]:bg-muted-foreground/25 dark:data-[state=unchecked]:bg-muted-foreground/30'
            : 'data-[state=checked]:bg-primary data-[state=unchecked]:bg-input dark:data-[state=unchecked]:bg-input/80';

    const thumbVariantClasses =
        variant === 'emerald'
            ? 'bg-white'
            : 'bg-background dark:data-[state=unchecked]:bg-foreground dark:data-[state=checked]:bg-primary-foreground';

    return (
        <button
            type="button"
            role="switch"
            aria-checked={isChecked}
            data-slot="switch"
            data-state={isChecked ? 'checked' : 'unchecked'}
            disabled={disabled}
            onClick={handleClick}
            className={cn(
                'peer inline-flex shrink-0 cursor-pointer items-center rounded-full border border-transparent shadow-xs transition-colors duration-200 outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50',
                trackSizeClasses,
                trackVariantClasses,
                className,
            )}
            {...props}
        >
            <span
                data-slot="switch-thumb"
                data-state={isChecked ? 'checked' : 'unchecked'}
                className={cn(
                    'pointer-events-none block rounded-full shadow-sm ring-0 transition-transform duration-200 ease-out',
                    thumbSizeClasses,
                    thumbVariantClasses,
                )}
            />
        </button>
    );
}

export { Switch };
