import { useRef, useState } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { animate } from 'motion/mini'
import { Button } from './ui/button'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogTitle } from './ui/dialog'

type Step = { title: string; description: string }
let root: Root | undefined
let presentation = 0

function CashbackGuide({ steps, trigger }: { steps: Step[]; trigger: HTMLElement }) {
    const [open, setOpen] = useState(true)
    const panel = useRef<HTMLDivElement>(null)

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent className="guide-dialog" ref={panel}
                onOpenAutoFocus={() => {
                    if (panel.current && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        animate(panel.current, { opacity: [0, 1], transform: ['translateY(12px)', 'translateY(0)'] }, { duration: .18, ease: 'easeOut' })
                    }
                }}
                onCloseAutoFocus={(event) => {
                    event.preventDefault()
                    trigger.focus({ preventScroll: true })
                }}>
                <div className="grid gap-1 pr-11">
                    <DialogTitle>Cách nhận hoàn tiền</DialogTitle>
                    <DialogDescription>Mua qua link vừa tạo để Shopee ghi nhận nguồn giới thiệu.</DialogDescription>
                </div>
                <ol className="guide-steps">
                    {steps.map((step, index) => (
                        <li key={step.title}>
                            <span className="step-index" aria-hidden="true">{index + 1}</span>
                            <div><h3>{step.title}</h3><p>{step.description}</p></div>
                        </li>
                    ))}
                </ol>
                <DialogClose asChild><Button type="button" className="justify-self-end">Đã hiểu</Button></DialogClose>
            </DialogContent>
        </Dialog>
    )
}

export function openCashbackGuide(trigger: HTMLElement) {
    const steps = Array.from(document.querySelectorAll('.how-to-steps li'), (item) => ({
        title: item.querySelector('h3')?.textContent?.trim() || '',
        description: item.querySelector('p')?.textContent?.trim() || '',
    }))

    if (!root) {
        const host = document.createElement('div')
        document.body.appendChild(host)
        root = createRoot(host)
    }

    root.render(<CashbackGuide key={++presentation} steps={steps} trigger={trigger} />)
}
