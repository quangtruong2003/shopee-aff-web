import { useEffect, useState, type FormEvent } from 'react'
import { Button } from './ui/button'
import { ArrowLeft } from 'lucide-react'
import { formatVnDateTime, formatVnd } from './lib/vn-format'

type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Member = { member_code: string; available: number; pending: number; orders: number; links: number; withdrawals: number }
type Preview = { source: Member; target: Member; total: { available: number; pending: number }; reasons: string[] }
type Merge = { id: string; status: string; preview: Preview }
type Session = { id: number; current: boolean; created_at: string; expires_at: string }
type WebSession = { hash: string; ip_masked?: string | null; user_agent?: string | null; last_active_at?: string | null }
type SessionsPayload = {
    sessions: Session[]
    web_sessions?: WebSession[]
    connections?: { telegram: boolean; google: boolean }
    can_unlink_telegram?: boolean
    can_unlink_google?: boolean
    email_verified?: boolean
}
type UnlinkChallenge = { challenge: string; masked_destination: string; expires_at: number; resend_after: number }

const reasons: Record<string, string> = {
    identity_conflict: 'Xung đột danh tính',
    credential_conflict: 'Cần kiểm tra thông tin đăng nhập',
    bank_review: 'Cần xác minh ngân hàng',
    restriction_or_policy: 'Cần kiểm tra hạn chế hoặc chính sách',
    terms_required: 'Điều khoản chưa được chấp thuận',
    pending_withdrawal: 'Có lệnh rút đang xử lý',
    open_review: 'Có yêu cầu đang xét duyệt',
    alias_chain: 'Tài khoản có lịch sử hợp nhất',
    active_shopping: 'Có link đang xử lý',
    duplicate_order: 'Đơn hàng có khả năng trùng',
    duplicate_favorite: 'Sản phẩm yêu thích trùng',
    ledger_mismatch: 'Sổ cái cần đối chiếu',
}

export function AccountMergePanel({ api, onBack }: { api: Api; onBack: () => void }) {
    const [code, setCode] = useState('')
    const [fieldError, setFieldError] = useState('')
    const [merge, setMerge] = useState<Merge>()
    const [confirmed, setConfirmed] = useState(false)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')

    const run = async (fn: () => Promise<void>) => {
        if (busy) return
        setBusy(true); setError(''); setFieldError('')
        try { await fn() } catch (e) { setError(e instanceof Error ? e.message : 'Không thể xử lý yêu cầu.') }
        finally { setBusy(false) }
    }
    const post = <T,>(path: string, body: object) => api<T>(path, { method: 'POST', body: JSON.stringify(body) })

    const submitCode = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault()
        if (!/^[a-f0-9]{32}$/.test(code)) {
            setFieldError('Mã hợp nhất gồm đúng 32 ký tự chữ thường (a–f) và số (0–9).')
            return
        }
        void run(async () => {
            setMerge(await post<Merge>('/merge/claim', { merge_code: code }))
            setCode('')
        })
    }

    return <section className="finance-panel" aria-label="Hợp nhất tài khoản">
        <Button type="button" variant="ghost" disabled={busy} onClick={onBack}><ArrowLeft size={18} aria-hidden="true" /> Quay lại</Button>
        {error && <p role="alert" className="mini-error">{error}</p>}
        {!merge ? <form className="mini-card finance-filters" noValidate onSubmit={submitCode}>
            <h2>Hợp nhất với tài khoản website</h2>
            <p>Đăng nhập và xác minh lại trên website, mở mục Tài khoản liên kết để tạo mã hợp nhất. Chỉ nhập mã của tài khoản do bạn sở hữu.</p>
            <label>Mã hợp nhất
                <input
                    value={code}
                    maxLength={32}
                    autoComplete="off"
                    spellCheck={false}
                    disabled={busy}
                    aria-invalid={fieldError ? 'true' : undefined}
                    aria-describedby={fieldError ? 'merge-code-error' : undefined}
                    onChange={event => { setCode(event.target.value.trim().toLowerCase()); setFieldError('') }}
                />
            </label>
            {fieldError && <p id="merge-code-error" className="mini-field-error" role="alert">{fieldError}</p>}
            <Button type="submit" disabled={busy}>Kiểm tra tài khoản</Button>
        </form>
        : <section className="mini-card finance-filters">
            <h2>{merge.status === 'confirmed' ? 'Đã xác nhận từ Telegram' : 'Kiểm tra kết quả hợp nhất'}</h2>
            {([['Tài khoản Telegram', merge.preview.source], ['Tài khoản website giữ lại', merge.preview.target]] as const).map(([label, member]) => <section key={label}>
                <h3>{label} · {member.member_code}</h3>
                <dl className="mini-details">
                    <div><dt>Khả dụng</dt><dd>{formatVnd(member.available)}</dd></div>
                    <div><dt>Chờ duyệt</dt><dd>{formatVnd(member.pending)}</dd></div>
                    <div><dt>Mục đơn hàng</dt><dd>{member.orders}</dd></div>
                    <div><dt>Link đã tạo</dt><dd>{member.links}</dd></div>
                    <div><dt>Lệnh rút</dt><dd>{member.withdrawals}</dd></div>
                </dl>
            </section>)}
            {merge.preview.reasons.length ? <>
                <p>Chưa thể hợp nhất tự động. Các dữ liệu cần xét duyệt:</p>
                <ul>{merge.preview.reasons.map(reason => <li key={reason}>{reasons[reason] ?? 'Cần kiểm tra bổ sung'}</li>)}</ul>
            </> : <p>Dự kiến sau hợp nhất: {formatVnd(merge.preview.total.available)} khả dụng, {formatVnd(merge.preview.total.pending)} chờ duyệt. Link cũ vẫn được ghi nhận.</p>}
            {merge.status === 'claimed' ? <>
                <label className="mini-checkbox"><input type="checkbox" checked={confirmed} disabled={busy} onChange={e => setConfirmed(e.target.checked)} /> Tôi sở hữu cả hai tài khoản và đồng ý với nội dung trên.</label>
                <Button type="button" disabled={busy || !confirmed} onClick={() => void run(async () => setMerge(await post<Merge>('/merge/' + merge.id + '/confirm', { confirmed: true })))}>Xác nhận từ Telegram</Button>
            </> : <p>Quay về website kiểm tra trạng thái và xác nhận lần cuối. Không có thay đổi tài chính cho đến khi hoàn tất.</p>}
            <Button type="button" variant="outline" disabled={busy} onClick={() => void run(async () => { await api('/merge/' + merge.id, { method: 'DELETE' }); setMerge(undefined); setConfirmed(false) })}>Hủy yêu cầu</Button>
        </section>}
    </section>
}

export function AccountSessionsPanel({ api, onBack, onEnd }: { api: Api; onBack: () => void; onEnd: () => void }) {
    const [payload, setPayload] = useState<SessionsPayload>()
    const [error, setError] = useState('')
    const [notice, setNotice] = useState('')
    const [busy, setBusy] = useState(false)
    const [all, setAll] = useState(false)
    const [unlinkProvider, setUnlinkProvider] = useState<'telegram' | 'google' | null>(null)
    const [unlinkChallenge, setUnlinkChallenge] = useState<UnlinkChallenge>()
    const [unlinkOtp, setUnlinkOtp] = useState('')
    const [unlinkConfirmed, setUnlinkConfirmed] = useState(false)
    const [unlinkError, setUnlinkError] = useState('')

    const loadSessions = async () => {
        const result = await api<SessionsPayload>('/sessions')
        setPayload(result)
    }

    useEffect(() => {
        let live = true
        api<SessionsPayload>('/sessions').then(result => { if (live) setPayload(result) }).catch(e => { if (live) setError(e instanceof Error ? e.message : 'Không tải được phiên.') })
        return () => { live = false }
    }, [api])

    const revoke = async (session?: Session) => {
        if (busy) return
        setBusy(true); setError(''); setNotice('')
        try {
            await api(session ? '/sessions/' + session.id : '/sessions', { method: 'DELETE' })
            if (!session || session.current) onEnd()
            else {
                setPayload(prev => prev ? { ...prev, sessions: prev.sessions.filter(item => item.id !== session.id) } : prev)
                setNotice('Đã thu hồi phiên ứng dụng.')
            }
        } catch (e) { setError(e instanceof Error ? e.message : 'Không thu hồi được phiên.') }
        finally { setBusy(false) }
    }

    const revokeWebSession = async (webSession: WebSession) => {
        if (busy) return
        setBusy(true); setError(''); setNotice('')
        try {
            await api('/sessions/web/' + encodeURIComponent(webSession.hash), { method: 'DELETE' })
            setPayload(prev => prev ? { ...prev, web_sessions: (prev.web_sessions ?? []).filter(item => item.hash !== webSession.hash) } : prev)
            setNotice('Đã thu hồi phiên trình duyệt web.')
        } catch (e) { setError(e instanceof Error ? e.message : 'Không thu hồi được phiên web.') }
        finally { setBusy(false) }
    }

    const requestUnlinkOtp = async (provider: 'telegram' | 'google') => {
        if (busy) return
        setBusy(true); setError(''); setNotice(''); setUnlinkError('')
        try {
            const challenge = await api<UnlinkChallenge>('/connections/' + provider + '/otp', { method: 'POST' })
            setUnlinkProvider(provider)
            setUnlinkChallenge(challenge)
            setUnlinkOtp('')
            setUnlinkConfirmed(false)
        } catch (e) { setError(e instanceof Error ? e.message : 'Không gửi được mã xác thực email.') }
        finally { setBusy(false) }
    }

    const submitUnlink = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault()
        if (busy || !unlinkProvider || !unlinkChallenge) return
        if (!unlinkConfirmed) { setUnlinkError('Vui lòng đánh dấu xác nhận hủy liên kết.'); return }
        if (!/^[0-9]{6}$/.test(unlinkOtp)) { setUnlinkError('Nhập đủ 6 chữ số mã xác thực email.'); return }
        setBusy(true); setError(''); setUnlinkError('')
        try {
            const result = await api<{ unlinked: boolean; provider: string; sessions_revoked?: boolean }>('/connections/' + unlinkProvider, {
                method: 'DELETE',
                body: JSON.stringify({ confirmed: true, challenge: unlinkChallenge.challenge, otp: unlinkOtp }),
            })
            if (result.sessions_revoked || unlinkProvider === 'telegram') {
                onEnd()
                return
            }
            setUnlinkProvider(null)
            setUnlinkChallenge(undefined)
            setUnlinkOtp('')
            setUnlinkConfirmed(false)
            setNotice('Đã hủy liên kết ' + (unlinkProvider === 'google' ? 'Google' : 'Telegram') + '.')
            await loadSessions()
        } catch (e) { setUnlinkError(e instanceof Error ? e.message : 'Không thể hủy liên kết.') }
        finally { setBusy(false) }
    }

    const sessions = payload?.sessions
    const webSessions = payload?.web_sessions ?? []
    const canUnlinkTelegram = Boolean(payload?.can_unlink_telegram)
    const canUnlinkGoogle = Boolean(payload?.can_unlink_google)

    return <section className="finance-panel" aria-label="Phiên Mini App">
        <Button type="button" variant="ghost" onClick={onBack}><ArrowLeft size={18} aria-hidden="true" /> Quay lại</Button>
        {notice && <p role="status" className="mini-success">{notice}</p>}
        {error && <p role="alert" className="mini-error">{error}</p>}
        <section className="mini-card">
            <h2>Phiên ứng dụng đang hoạt động</h2>
            <p>Chỉ quản lý phiên Hoàn tiền Shopee, không đăng xuất khỏi ứng dụng Telegram.</p>
            {!sessions && !error && <p role="status">Đang tải…</p>}
            {sessions?.map(session => <div key={session.id} className="finance-list-item">
                <div>
                    <strong>{session.current ? 'Phiên hiện tại' : 'Phiên ứng dụng khác'}</strong>
                    <p>Mở lúc {formatVnDateTime(session.created_at)}</p>
                    <p>Hết hạn {formatVnDateTime(session.expires_at)}</p>
                </div>
                <Button type="button" variant="outline" disabled={busy} onClick={() => void revoke(session)}>Thu hồi</Button>
            </div>)}
        </section>

        {payload && webSessions.length > 0 && <section className="mini-card">
            <h2>Phiên website đang đăng nhập</h2>
            <p>Các trình duyệt đang đăng nhập cùng tài khoản trên website.</p>
            {webSessions.map(ws => <div key={ws.hash} className="finance-list-item">
                <div>
                    <strong>{ws.user_agent ? ws.user_agent.slice(0, 60) : 'Trình duyệt web'}</strong>
                    {ws.ip_masked && <p>IP: {ws.ip_masked}</p>}
                    <p>Hoạt động gần nhất: {formatVnDateTime(ws.last_active_at)}</p>
                </div>
                <Button type="button" variant="outline" disabled={busy} onClick={() => void revokeWebSession(ws)}>Thu hồi</Button>
            </div>)}
        </section>}

        <section className="mini-card">
            <h2>Thu hồi toàn bộ phiên</h2>
            <label className="mini-checkbox"><input type="checkbox" checked={all} onChange={e => setAll(e.target.checked)} /> Kết thúc tất cả phiên ứng dụng và website.</label>
            <Button type="button" variant="destructive" disabled={busy || !all} onClick={() => void revoke()}>Thu hồi tất cả</Button>
        </section>

        {(canUnlinkTelegram || canUnlinkGoogle) && <section className="mini-card finance-filters">
            <h2>Hủy liên kết phương thức đăng nhập</h2>
            <p>Chỉ khả dụng khi tài khoản còn phương thức đăng nhập thay thế và email đã xác minh. Yêu cầu OTP email.</p>
            {!unlinkProvider ? <div className="shopping-actions">
                {canUnlinkGoogle && <Button type="button" variant="outline" disabled={busy} onClick={() => void requestUnlinkOtp('google')}>Hủy liên kết Google</Button>}
                {canUnlinkTelegram && <Button type="button" variant="destructive" disabled={busy} onClick={() => void requestUnlinkOtp('telegram')}>Hủy liên kết Telegram</Button>}
            </div> : <form className="finance-filters" noValidate onSubmit={submitUnlink}>
                <p>Đã gửi mã OTP hủy liên kết {unlinkProvider === 'google' ? 'Google' : 'Telegram'} đến {unlinkChallenge?.masked_destination}.</p>
                <label>Mã xác thực email
                    <input
                        autoComplete="one-time-code"
                        inputMode="numeric"
                        maxLength={6}
                        value={unlinkOtp}
                        disabled={busy}
                        placeholder="6 chữ số"
                        onChange={e => { setUnlinkOtp(e.target.value.replace(/[^0-9]/g, '')); setUnlinkError('') }}
                    />
                </label>
                <label className="mini-checkbox">
                    <input type="checkbox" checked={unlinkConfirmed} disabled={busy} onChange={e => { setUnlinkConfirmed(e.target.checked); setUnlinkError('') }} />
                    Tôi xác nhận hủy liên kết {unlinkProvider === 'google' ? 'Google' : 'Telegram'} khỏi tài khoản này.
                </label>
                {unlinkError && <p className="mini-field-error" role="alert">{unlinkError}</p>}
                <div className="shopping-actions">
                    <Button type="submit" variant="destructive" disabled={busy}>Xác nhận hủy liên kết</Button>
                    <Button type="button" variant="outline" disabled={busy} onClick={() => { setUnlinkProvider(null); setUnlinkChallenge(undefined); setUnlinkError('') }}>Hủy</Button>
                </div>
            </form>}
        </section>}
    </section>
}
