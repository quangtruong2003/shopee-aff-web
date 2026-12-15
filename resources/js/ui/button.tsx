import type { ComponentProps } from 'react'
import { Slot } from '@radix-ui/react-slot'
import { cva, type VariantProps } from 'class-variance-authority'
import { cn } from './cn'

const buttonVariants = cva(
    'inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-md text-sm font-semibold transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50',
    {
        variants: {
            variant: {
                default: 'bg-primary text-primary-foreground hover:bg-primary-hover',
                outline: 'border border-input bg-background text-foreground hover:bg-accent hover:text-accent-foreground',
                ghost: 'text-foreground hover:bg-accent hover:text-accent-foreground',
                destructive: 'border border-destructive bg-background text-destructive hover:bg-accent',
            },
            size: {
                default: 'px-4',
                icon: 'size-11 px-0 [&_svg]:size-5',
            },
        },
        defaultVariants: { variant: 'default', size: 'default' },
    },
)

type ButtonProps = ComponentProps<'button'> & VariantProps<typeof buttonVariants> & {
    asChild?: boolean
}

export function Button({ className, variant, size, asChild = false, ...props }: ButtonProps) {
    const Component = asChild ? Slot : 'button'

    return <Component data-slot="button" data-variant={variant} data-size={size}
        className={cn(buttonVariants({ variant, size, className }))} {...props} />
}
