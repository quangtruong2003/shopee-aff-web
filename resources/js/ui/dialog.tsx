import type { ComponentProps } from 'react'
import * as DialogPrimitive from '@radix-ui/react-dialog'
import { XIcon } from 'lucide-react'
import { Button } from './button'
import { cn } from './cn'

export const Dialog = DialogPrimitive.Root
export const DialogClose = DialogPrimitive.Close

export function DialogContent({ className, children, ...props }: ComponentProps<typeof DialogPrimitive.Content>) {
    return (
        <DialogPrimitive.Portal>
            <DialogPrimitive.Overlay data-slot="dialog-overlay" className="fixed inset-0 z-50 bg-foreground/55" />
            <DialogPrimitive.Content data-slot="dialog-content"
                className={cn('fixed z-50 grid gap-4 rounded-t-lg border border-border bg-background p-5 shadow-xl outline-none sm:rounded-lg sm:p-6', className)}
                {...props}>
                {children}
                <DialogPrimitive.Close asChild>
                    <Button type="button" variant="ghost" size="icon" className="absolute top-2 right-2" aria-label="Đóng hướng dẫn">
                        <XIcon aria-hidden="true" />
                    </Button>
                </DialogPrimitive.Close>
            </DialogPrimitive.Content>
        </DialogPrimitive.Portal>
    )
}

export function DialogTitle({ className, ...props }: ComponentProps<typeof DialogPrimitive.Title>) {
    return <DialogPrimitive.Title data-slot="dialog-title" className={cn('text-xl font-bold', className)} {...props} />
}

export function DialogDescription({ className, ...props }: ComponentProps<typeof DialogPrimitive.Description>) {
    return <DialogPrimitive.Description data-slot="dialog-description" className={cn('text-sm text-muted-foreground', className)} {...props} />
}
