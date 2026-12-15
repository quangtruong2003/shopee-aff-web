import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Button } from './ui/button'

type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Mode = 'inbox' | 'preferences' | 'support' | 'privacy'
type Notice = { id: number; kind: string; body: string; read_at: string | null; created_at: string }
type Preferences = { orders: boolean; wallet: boolean; email_fallback: boolean; telegram_blocked: boolean }
type Support = { reference: string; kind: string; status: string; label: string; details: { message: string; order_code?: string; ordered_on?: string; product?: string }; reply: string | null; has_evidence: boolean }
type Privacy = { reference: string; kind: string; status: string }
type Feed<T> = { items: T[]; has_more: boolean }
const tabs: { key: Mode; name: string }[] = [{ key: 'inbox', name: 'Thông báo' }, { key: 'preferences', name: 'Tùy chọn' }, { key: 'support', name: 'Hỗ trợ' }, { key: 'privacy', name: 'Quyền riêng tư' }]

export function MemberOperations({ api, initialMode = 'inbox' }: { api: Api; initialMode?: Mode }) {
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
            form.reset(); setStatus('Đã tiếp nhận yêu cầu. Bạn có thể theo dõi tại đây.'); setPage(1); setRevision(value => value + 1)
        })
    }
    return <section className="finance-panel" aria-label="Thông báo và hỗ trợ">
        <div className="mini-legal-switch flex-wrap" role="group" aria-label="Chọn mục">
            {tabs.map(tab => <Button key={tab.key} variant={mode === tab.key ? 'default' : 'outline'} disabled={busy} aria-pressed={mode === tab.key} onClick={() => { setMode(tab.key); setPage(1); setStatus(''); setError('') }}>{tab.name}</Button>)}
        </div>
        {status && <p role="status" className="mini-muted">{status}</p>}
        {error && <p role="alert" className="mini-error">{error} <Button variant="outline" disabled={busy} onClick={() => setRevision(value => value + 1)}>Tải lại</Button></p>}
        {loading && <p role="status">Đang tải…</p>}
        {!loading && mode === 'inbox' && <section className="mini-card"><h2>Thông báo của bạn</h2>
            {!notices.length && <p>Chưa có thông báo.</p>}
            {notices.map(row => <div key={row.id} className="finance-list-item"><div><p>{row.body}</p><small>{row.created_at}</small></div>{!row.read_at && <Button variant="outline" disabled={busy} onClick={() => void action(async () => { await api('/inbox/' + row.id + '/read', { method: 'PUT' }); setNotices(items => items.map(item => item.id === row.id ? { ...item, read_at: 'read' } : item)) })}>Đã đọc</Button>}</div>)}
        </section>}
        {!loading && mode === 'preferences' && prefs && <section className="mini-card finance-filters"><h2>Tùy chọn thông báo</h2>
            {prefs.telegram_blocked && <p>Bot không gửi được thông báo đến bạn. Mở cuộc trò chuyện và gửi /start để khôi phục.</p>}
            <label className="mini-checkbox"><input type="checkbox" checked={prefs.orders} disabled={busy} onChange={e => setPrefs({ ...prefs, orders: e.target.checked })} /> Đơn hàng được ghi nhận</label>
            <label className="mini-checkbox"><input type="checkbox" checked={prefs.wallet} disabled={busy} onChange={e => setPrefs({ ...prefs, wallet: e.target.checked })} /> Tiền hoàn được cộng ví</label>
            <label className="mini-checkbox"><input type="checkbox" checked={prefs.email_fallback} disabled={busy} onChange={e => setPrefs({ ...prefs, email_fallback: e.target.checked })} /> Nhận email khi Telegram không gửi được (cần email đã xác minh)</label>
            <p>Thông báo rút tiền và bảo mật không thể tắt. Báo giảm giá được bật riêng cho từng sản phẩm. Không có gửi quảng cáo tự động.</p>
            <Button disabled={busy} onClick={() => void action(async () => { setPrefs(await api<Preferences>('/preferences', { method: 'PUT', body: JSON.stringify(prefs) })); setStatus('Đã lưu tùy chọn.') })}>Lưu tùy chọn</Button>
        </section>}
        {mode === 'support' && <section className="mini-card finance-filters"><h2>Gửi yêu cầu hỗ trợ</h2>
            <form className="finance-filters" onSubmit={event => submit(event, 'support')}>
                <label>Loại yêu cầu<select name="kind" value={kind} onChange={e => setKind(e.target.value)}><option value="missing_order">Báo thiếu đơn</option><option value="general">Hỗ trợ chung</option></select></label>
                {kind === 'missing_order' && <><label>Mã đơn Shopee<input name="order_code" maxLength={80} required /></label><label>Ngày đặt hàng<input name="ordered_on" type="date" required /></label><label>Sản phẩm<input name="product" maxLength={200} required /></label></>}
                <label>Nội dung<textarea name="message" required maxLength={2000} rows={4} /></label>
                <label>Ảnh chứng minh (không bắt buộc)<input name="evidence" type="file" accept="image/jpeg,image/png" /></label>
                <p>JPG/PNG tối đa 2 MB. Che thông tin cá nhân không cần thiết; không gửi OTP, mật khẩu, số tài khoản hoặc thẻ. Ảnh không phải căn cứ tự động cộng tiền.</p>
                <Button disabled={busy} type="submit">Gửi yêu cầu</Button>
            </form>
        </section>}
        {!loading && mode === 'support' && <section className="mini-card"><h2>Yêu cầu của bạn</h2>
            {!support.length && <p>Chưa có yêu cầu.</p>}
            {support.map(row => <div className="finance-list-item" key={row.reference}><div><strong>{row.kind === 'missing_order' ? 'Báo thiếu đơn ' + (row.details.order_code ?? '') : 'Hỗ trợ chung'}</strong><p>{row.label}</p><small>{row.reference}</small><p className="break-words">{row.details.message}</p>{row.reply && <p className="break-words">Phản hồi: {row.reply}</p>}{row.has_evidence && <small>Đã gửi ảnh chứng minh</small>}</div></div>)}
        </section>}
        {!loading && mode === 'privacy' && <><section className="mini-card finance-filters"><h2>Yêu cầu về dữ liệu cá nhân</h2>
            <p>Yêu cầu được xét duyệt và xác minh quyền sở hữu trước khi cung cấp hoặc xóa dữ liệu. Các chứng từ bắt buộc vẫn được lưu giữ.</p>
            <form className="finance-filters" onSubmit={event => submit(event, 'privacy')}><label>Loại yêu cầu<select name="kind" value={privacyKind} onChange={e => setPrivacyKind(e.target.value)}>{Object.entries(kinds).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label><label>Nội dung<textarea name="privacy_message" maxLength={3000} rows={4} required /></label><Button disabled={busy} type="submit">Gửi yêu cầu dữ liệu</Button></form>
        </section><section className="mini-card"><h2>Yêu cầu đã gửi</h2>{!privacy.length && <p>Chưa có yêu cầu.</p>}{privacy.map(row => <div key={row.reference}><strong>{kinds[row.kind] ?? row.kind}</strong><p>{({ received: 'Đã tiếp nhận', reviewing: 'Đang xác minh', responded: 'Đã phản hồi', closed: 'Đã đóng' } as Record<string,string>)[row.status] ?? row.status}</p><small>{row.reference}</small></div>)}</section></>}
        {!loading && (mode === 'inbox' || mode === 'support') && (more || page > 1) && <div className="mini-legal-switch"><Button variant="outline" disabled={page === 1 || busy} onClick={() => setPage(value => value - 1)}>Trang trước</Button><span>Trang {page}</span><Button variant="outline" disabled={!more || busy} onClick={() => setPage(value => value + 1)}>Trang sau</Button></div>}
    </section>
}

export function WebMemberOperations() {
    const api = useCallback(async <T,>(path: string, options: RequestInit = {}): Promise<T> => {
        const response = await fetch('/profile/activity/data' + path, { ...options, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }), 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' } })
        if (!response.ok) {
            const data = await response.json().catch(() => null)
            throw new Error(Object.values(data?.errors ?? {}).flat()[0] as string || data?.message || 'Không thể xử lý yêu cầu.')
        }
        return await response.json() as T
    }, [])
    return <MemberOperations api={api} />
}
