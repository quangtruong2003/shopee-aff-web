import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Download } from 'lucide-react'
import { Button } from './ui/button'
import { formatVnDateTime } from './lib/vn-format'

type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Mode = 'inbox' | 'preferences' | 'support' | 'privacy'
type Notice = { id: number; kind: string; body: string; read_at: string | null; created_at: string }
type Preferences = { orders: boolean; wallet: boolean; email_fallback: boolean; telegram_blocked: boolean }
type Support = {
    reference: string
    kind: string
    status: string
    label: string
    details: { message: string; order_code?: string; ordered_on?: string; product?: string; followups?: { message: string; created_at?: string; has_evidence?: boolean }[] }
    reply: string | null
    has_evidence: boolean
    created_at?: string | null
}
type Privacy = { reference: string; kind: string; status: string; created_at?: string | null }
type Feed<T> = { items: T[]; has_more: boolean }

const tabs: { key: Mode; name: string }[] = [
    { key: 'inbox', name: 'Thông báo' },
    { key: 'preferences', name: 'Tùy chọn' },
    { key: 'support', name: 'Hỗ trợ' },
    { key: 'privacy', name: 'Quyền riêng tư' },
]

export function MemberOperations({
    api,
    initialMode = 'inbox',
    exportFile,
}: {
    api: Api
    initialMode?: Mode
    exportFile?: (format: 'json' | 'csv') => Promise<void>
}) {
    const [mode, setMode] = useState<Mode>(initialMode)
    const [notices, setNotices] = useState<Notice[]>([])
    const [support, setSupport] = useState<Support[]>([])
    const [privacy, setPrivacy] = useState<Privacy[]>([])
    const [kinds, setKinds] = useState<Record<string, string>>({})
    const [prefs, setPrefs] = useState<Preferences | null>(null)
    const [kind, setKind] = useState('missing_order')
    const [privacyKind, setPrivacyKind] = useState('access')
    const [page, setPage] = useState(1)
    const [more, setMore] = useState(false)
    const [loading, setLoading] = useState(true)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const [status, setStatus] = useState('')
    const [revision, setRevision] = useState(0)
    const [replyingRef, setReplyingRef] = useState<string | null>(null)

    useEffect(() => {
        let active = true
        const load = async () => {
            setLoading(true); setError(''); setMore(false)
            try {
                if (mode === 'inbox') {
                    const result = await api<Feed<Notice>>('/inbox?page=' + page)
                    if (active) { setNotices(result.items); setMore(result.has_more) }
                } else if (mode === 'support') {
                    const result = await api<Feed<Support>>('/support?page=' + page)
                    if (active) { setSupport(result.items); setMore(result.has_more) }
                } else if (mode === 'preferences') {
                    const result = await api<Preferences>('/preferences')
                    if (active) setPrefs(result)
                } else {
                    const result = await api<{ kinds: Record<string, string>; items: Privacy[] }>('/privacy')
                    if (active) { setPrivacy(result.items); setKinds(result.kinds) }
                }
            } catch (e) { if (active) setError(e instanceof Error ? e.message : 'Không tải được dữ liệu.') }
            finally { if (active) setLoading(false) }
        }
        void load()
        return () => { active = false }
    }, [api, mode, page, revision])

    const action = async (fn: () => Promise<void>) => {
        if (busy) return
        setBusy(true); setError(''); setStatus('')
        try { await fn() } catch (e) { setError(e instanceof Error ? e.message : 'Không thực hiện được yêu cầu.') }
        finally { setBusy(false) }
    }

    const submit = (event: FormEvent<HTMLFormElement>, path: 'support' | 'privacy') => {
        event.preventDefault()
        const form = event.currentTarget
        const data = new FormData(form)
        void action(async () => {
            const body = path === 'support' ? data : JSON.stringify(Object.fromEntries(data.entries()))
            await api('/' + path, { method: 'POST', body })
            form.reset()
            setStatus('Đã tiếp nhận yêu cầu. Bạn có thể theo dõi tại đây.')
            setPage(1)
            setRevision(value => value + 1)
        })
    }

    const submitFollowUp = (event: FormEvent<HTMLFormElement>, reference: string) => {
        event.preventDefault()
        const form = event.currentTarget
        const data = new FormData(form)
        void action(async () => {
            await api('/support/' + encodeURIComponent(reference) + '/reply', { method: 'POST', body: data })
            form.reset()
            setReplyingRef(null)
            setStatus('Đã gửi thông tin bổ sung. CSKH sẽ kiểm tra lại yêu cầu của bạn.')
            setRevision(value => value + 1)
        })
    }

    const handleExport = (format: 'json' | 'csv') => {
        if (!exportFile) return
        void action(async () => {
            await exportFile(format)
            setStatus('Đã tải xuống bản sao dữ liệu (' + format.toUpperCase() + ').')
        })
    }

    return <section className="finance-panel" aria-label="Thông báo và hỗ trợ">
        <div className="mini-legal-switch" role="group" aria-label="Chọn mục">
            {tabs.map(tab => <Button key={tab.key} type="button" variant={mode === tab.key ? 'default' : 'outline'} disabled={busy} aria-pressed={mode === tab.key} onClick={() => { setMode(tab.key); setPage(1); setStatus(''); setError(''); setReplyingRef(null) }}>{tab.name}</Button>)}
        </div>
        {status && <p role="status" className="mini-success">{status}</p>}
        {error && <p role="alert" className="mini-error"><span>{error}</span><Button type="button" variant="outline" disabled={busy} onClick={() => setRevision(value => value + 1)}>Tải lại</Button></p>}
        {loading && <section className="mini-card finance-skeleton" role="status"><span className="sr-only">Đang tải…</span><div /><div /><div /></section>}

        {!loading && mode === 'inbox' && <section className="mini-card">
            <h2>Thông báo của bạn</h2>
            {!notices.length && <p>Chưa có thông báo.</p>}
            {notices.map(row => <div key={row.id} className="finance-list-item">
                <div>
                    <p>{row.body}</p>
                    <small className="mini-muted">{formatVnDateTime(row.created_at)}</small>
                </div>
                {!row.read_at && <Button type="button" variant="outline" disabled={busy} onClick={() => void action(async () => { await api('/inbox/' + row.id + '/read', { method: 'PUT' }); setNotices(items => items.map(item => item.id === row.id ? { ...item, read_at: 'read' } : item)) })}>Đã đọc</Button>}
            </div>)}
        </section>}

        {!loading && mode === 'preferences' && prefs && <section className="mini-card finance-filters">
            <h2>Tùy chọn thông báo</h2>
            {prefs.telegram_blocked && <p className="mini-error" role="alert">Bot không gửi được thông báo đến bạn. Mở cuộc trò chuyện và gửi /start để khôi phục.</p>}
            <label className="mini-checkbox"><input type="checkbox" checked={prefs.orders} disabled={busy} onChange={e => setPrefs({ ...prefs, orders: e.target.checked })} /> Đơn hàng được ghi nhận</label>
            <label className="mini-checkbox"><input type="checkbox" checked={prefs.wallet} disabled={busy} onChange={e => setPrefs({ ...prefs, wallet: e.target.checked })} /> Tiền hoàn được cộng ví</label>
            <label className="mini-checkbox"><input type="checkbox" checked={prefs.email_fallback} disabled={busy} onChange={e => setPrefs({ ...prefs, email_fallback: e.target.checked })} /> Nhận email khi Telegram không gửi được (cần email đã xác minh)</label>
            <p>Thông báo rút tiền và bảo mật không thể tắt. Báo giảm giá được bật riêng cho từng sản phẩm. Không có gửi quảng cáo tự động.</p>
            <Button type="button" disabled={busy} onClick={() => void action(async () => { setPrefs(await api<Preferences>('/preferences', { method: 'PUT', body: JSON.stringify(prefs) })); setStatus('Đã lưu tùy chọn.') })}>Lưu tùy chọn</Button>
        </section>}

        {mode === 'support' && <section className="mini-card">
            <h2>Gửi yêu cầu hỗ trợ</h2>
            <form className="finance-filters" onSubmit={event => submit(event, 'support')}>
                <label>Loại yêu cầu<select name="kind" value={kind} onChange={e => setKind(e.target.value)}><option value="missing_order">Báo thiếu đơn</option><option value="general">Hỗ trợ chung</option></select></label>
                {kind === 'missing_order' && <>
                    <label>Mã đơn Shopee<input name="order_code" maxLength={80} required /></label>
                    <label>Ngày đặt hàng<input name="ordered_on" type="date" required /></label>
                    <label>Sản phẩm<input name="product" maxLength={200} required /></label>
                </>}
                <label>Nội dung<textarea name="message" required maxLength={2000} rows={4} /></label>
                <label>Ảnh chứng minh (không bắt buộc)<input name="evidence" type="file" accept="image/jpeg,image/png" /></label>
                <p>JPG/PNG tối đa 2 MB. Che thông tin cá nhân không cần thiết; không gửi OTP, mật khẩu, số tài khoản hoặc thẻ. Ảnh không phải căn cứ tự động cộng tiền.</p>
                <Button disabled={busy} type="submit">Gửi yêu cầu</Button>
            </form>
        </section>}

        {!loading && mode === 'support' && <section className="mini-card">
            <h2>Yêu cầu của bạn</h2>
            {!support.length && <p>Chưa có yêu cầu.</p>}
            {support.map(row => <div className="mini-list-row" key={row.reference}>
                <strong>{row.kind === 'missing_order' ? 'Báo thiếu đơn ' + (row.details.order_code ?? '') : 'Hỗ trợ chung'}</strong>
                <p>{row.label}{row.created_at ? ' · ' + formatVnDateTime(row.created_at) : ''}</p>
                <small className="mini-muted">{row.reference}</small>
                <p className="break-words">{row.details.message}</p>
                {row.reply && <p className="break-words"><strong>Phản hồi CSKH:</strong> {row.reply}</p>}
                {row.details.followups?.map((fu, idx) => <p key={idx} className="break-words"><strong>Bổ sung của bạn:</strong> {fu.message}{fu.created_at ? ' (' + formatVnDateTime(fu.created_at) + ')' : ''}</p>)}
                {row.has_evidence && <small className="mini-muted">Đã gửi ảnh chứng minh</small>}
                {row.status === 'needs_info' && (replyingRef === row.reference ? <form className="finance-filters" onSubmit={event => submitFollowUp(event, row.reference)}>
                    <label>Nội dung bổ sung<textarea name="message" required maxLength={2000} rows={3} placeholder="Cung cấp thêm thông tin theo yêu cầu CSKH…" /></label>
                    <label>Ảnh chứng minh bổ sung (không bắt buộc)<input name="evidence" type="file" accept="image/jpeg,image/png" /></label>
                    <div className="shopping-actions">
                        <Button type="submit" disabled={busy}>Gửi bổ sung</Button>
                        <Button type="button" variant="outline" disabled={busy} onClick={() => setReplyingRef(null)}>Hủy</Button>
                    </div>
                </form> : <div><Button type="button" variant="outline" disabled={busy} onClick={() => setReplyingRef(row.reference)}>Bổ sung thông tin</Button></div>)}
            </div>)}
        </section>}

        {!loading && mode === 'privacy' && <>
            {exportFile && <section className="mini-card">
                <h2>Tải bản sao dữ liệu cá nhân</h2>
                <p>Xuất dữ liệu tài khoản, đơn hàng và lịch sử sổ ví của bạn (không bao gồm mật khẩu hoặc mã bảo mật).</p>
                <div className="shopping-actions">
                    <Button type="button" variant="outline" disabled={busy} onClick={() => handleExport('json')}><Download size={16} aria-hidden="true" /> Tải JSON</Button>
                    <Button type="button" variant="outline" disabled={busy} onClick={() => handleExport('csv')}><Download size={16} aria-hidden="true" /> Tải CSV</Button>
                </div>
            </section>}
            <section className="mini-card">
                <h2>Yêu cầu về dữ liệu cá nhân</h2>
                <p>Yêu cầu được xét duyệt và xác minh quyền sở hữu trước khi cung cấp hoặc xóa dữ liệu. Các chứng từ bắt buộc vẫn được lưu giữ.</p>
                <form className="finance-filters" onSubmit={event => submit(event, 'privacy')}>
                    <label>Loại yêu cầu<select name="kind" value={privacyKind} onChange={e => setPrivacyKind(e.target.value)}>{Object.entries(kinds).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
                    <label>Nội dung<textarea name="privacy_message" maxLength={3000} rows={4} required /></label>
                    <Button disabled={busy} type="submit">Gửi yêu cầu dữ liệu</Button>
                </form>
            </section>
            <section className="mini-card">
                <h2>Yêu cầu đã gửi</h2>
                {!privacy.length && <p>Chưa có yêu cầu.</p>}
                {privacy.map(row => <div className="mini-list-row" key={row.reference}>
                    <strong>{kinds[row.kind] ?? row.kind}</strong>
                    <p>{({ received: 'Đã tiếp nhận', reviewing: 'Đang xác minh', responded: 'Đã phản hồi', closed: 'Đã đóng' } as Record<string, string>)[row.status] ?? row.status}{row.created_at ? ' · ' + formatVnDateTime(row.created_at) : ''}</p>
                    <small className="mini-muted">{row.reference}</small>
                </div>)}
            </section>
        </>}

        {!loading && (mode === 'inbox' || mode === 'support') && (more || page > 1) && <div className="finance-pagination">
            <Button type="button" variant="outline" disabled={page === 1 || busy} onClick={() => setPage(value => value - 1)}>Trang trước</Button>
            <span>Trang {page}</span>
            <Button type="button" variant="outline" disabled={!more || busy} onClick={() => setPage(value => value + 1)}>Trang sau</Button>
        </div>}
    </section>
}

export function triggerBlobDownload(blob: Blob, filename: string) {
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export function WebMemberOperations() {
    const api = useCallback(async <T,>(path: string, options: RequestInit = {}): Promise<T> => {
        const response = await fetch('/profile/activity/data' + path, {
            ...options,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
                'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
            },
        })
        if (!response.ok) {
            const data = await response.json().catch(() => null)
            throw new Error(Object.values(data?.errors ?? {}).flat()[0] as string || data?.message || 'Không thể xử lý yêu cầu.')
        }
        return await response.json() as T
    }, [])

    const exportFile = useCallback(async (format: 'json' | 'csv') => {
        const response = await fetch('/profile/activity/data/privacy/export/' + format, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: format === 'json' ? 'application/json' : 'text/csv' },
        })
        if (!response.ok) throw new Error('Không thể xuất dữ liệu lúc này. Vui lòng thử lại sau.')
        triggerBlobDownload(await response.blob(), `du-lieu-ca-nhan.${format}`)
    }, [])

    return <MemberOperations api={api} exportFile={exportFile} />
}
