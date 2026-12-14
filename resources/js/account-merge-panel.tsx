import { useEffect, useState } from 'react'
import { Button } from './ui/button'
import { ArrowLeft } from 'lucide-react'

type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Member = { member_code: string; available: number; pending: number; orders: number; links: number; withdrawals: number }
type Preview = { source: Member; target: Member; total: { available: number; pending: number }; reasons: string[] }
type Merge = { id: string; status: string; preview: Preview }
type Session = { id: number; current: boolean; created_at: string; expires_at: string }
const money = (amount: number) => new Intl.NumberFormat('vi-VN').format(amount) + ' đ'
const reasons: Record<string, string> = { identity_conflict: 'Xung đột danh tính', credential_conflict: 'Cần kiểm tra thông tin đăng nhập', bank_review: 'Cần xác minh ngân hàng', restriction_or_policy: 'Cần kiểm tra hạn chế hoặc chính sách', terms_required: 'Điều khoản chưa được chấp thuận', pending_withdrawal: 'Có lệnh rút đang xử lý', open_review: 'Có yêu cầu đang xét duyệt', alias_chain: 'Tài khoản có lịch sử hợp nhất', active_shopping: 'Có link đang xử lý', duplicate_order: 'Đơn hàng có khả năng trùng', duplicate_favorite: 'Sản phẩm yêu thích trùng', ledger_mismatch: 'Sổ cái cần đối chiếu' }

export function AccountMergePanel({ api, onBack }: { api: Api; onBack: () => void }) {
    const [code, setCode] = useState('')
    const [merge, setMerge] = useState<Merge>()
    const [confirmed, setConfirmed] = useState(false)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const run = async (fn: () => Promise<void>) => {
        if (busy) return
        setBusy(true); setError('')
        try { await fn() } catch (e) { setError(e instanceof Error ? e.message : 'Không thể xử lý yêu cầu.') }
        finally { setBusy(false) }
    }
    const post = <T,>(path: string, body: object) => api<T>(path, { method: 'POST', body: JSON.stringify(body) })
    return <section className="finance-panel" aria-label="Hợp nhất tài khoản">
        <Button variant="ghost" disabled={busy} onClick={onBack}><ArrowLeft size={18} /> Quay lại</Button>
        {error && <p role="alert" className="mini-error">{error}</p>}
        {!merge ? <section className="mini-card finance-filters"><h2>Hợp nhất với tài khoản website</h2><p>Đăng nhập và xác minh lại trên website, mở mục Tài khoản liên kết để tạo mã hợp nhất. Chỉ nhập mã của tài khoản do bạn sở hữu.</p><label>Mã hợp nhất<input value={code} maxLength={32} autoComplete="off" spellCheck={false} disabled={busy} onChange={event => setCode(event.target.value.trim().toLowerCase())} /></label><Button disabled={busy || !/^[a-f0-9]{32}$/.test(code)} onClick={() => void run(async () => { setMerge(await post<Merge>('/merge/claim', { merge_code: code })); setCode('') })}>Kiểm tra tài khoản</Button></section>
        : <section className="mini-card finance-filters"><h2>{merge.status === 'confirmed' ? 'Đã xác nhận từ Telegram' : 'Kiểm tra kết quả hợp nhất'}</h2>
            {([['Tài khoản Telegram', merge.preview.source], ['Tài khoản website giữ lại', merge.preview.target]] as const).map(([label, member]) => <section key={label}><h3>{label} · {member.member_code}</h3><dl className="mini-details"><div><dt>Khả dụng</dt><dd>{money(member.available)}</dd></div><div><dt>Chờ duyệt</dt><dd>{money(member.pending)}</dd></div><div><dt>Mục đơn hàng</dt><dd>{member.orders}</dd></div><div><dt>Link đã tạo</dt><dd>{member.links}</dd></div><div><dt>Lệnh rút</dt><dd>{member.withdrawals}</dd></div></dl></section>)}
            {merge.preview.reasons.length ? <><p>Chưa thể hợp nhất tự động. Các dữ liệu cần xét duyệt:</p><ul>{merge.preview.reasons.map(reason => <li key={reason}>{reasons[reason] ?? 'Cần kiểm tra bổ sung'}</li>)}</ul></> : <p>Dự kiến sau hợp nhất: {money(merge.preview.total.available)} khả dụng, {money(merge.preview.total.pending)} chờ duyệt. Link cũ vẫn được ghi nhận.</p>}
            {merge.status === 'claimed' ? <><label className="mini-checkbox"><input type="checkbox" checked={confirmed} disabled={busy} onChange={e => setConfirmed(e.target.checked)} /> Tôi sở hữu cả hai tài khoản và đồng ý với nội dung trên.</label><Button disabled={busy || !confirmed} onClick={() => void run(async () => setMerge(await post<Merge>('/merge/' + merge.id + '/confirm', { confirmed: true })))}>Xác nhận từ Telegram</Button></> : <p>Quay về website kiểm tra trạng thái và xác nhận lần cuối. Không có thay đổi tài chính cho đến khi hoàn tất.</p>}
            <Button variant="outline" disabled={busy} onClick={() => void run(async () => { await api('/merge/' + merge.id, { method: 'DELETE' }); setMerge(undefined); setConfirmed(false) })}>Hủy yêu cầu</Button>
        </section>}
    </section>
}

export function AccountSessionsPanel({ api, onBack, onEnd }: { api: Api; onBack: () => void; onEnd: () => void }) {
    const [sessions, setSessions] = useState<Session[]>()
    const [error, setError] = useState('')
    const [busy, setBusy] = useState(false)
    const [all, setAll] = useState(false)
    useEffect(() => {
        let live = true
        api<{ sessions: Session[] }>('/sessions').then(result => { if (live) setSessions(result.sessions) }).catch(e => { if (live) setError(e.message) })
        return () => { live = false }
    }, [api])
    const revoke = async (session?: Session) => {
        if (busy) return
        setBusy(true); setError('')
        try {
            await api(session ? '/sessions/' + session.id : '/sessions', { method: 'DELETE' })
            if (!session || session.current) onEnd()
            else setSessions(previous => previous?.filter(item => item.id !== session.id))
        } catch (e) { setError(e instanceof Error ? e.message : 'Không thu hồi được phiên.') }
        finally { setBusy(false) }
    }
    return <section className="finance-panel" aria-label="Phiên Mini App"><Button variant="ghost" onClick={onBack}><ArrowLeft size={18} /> Quay lại</Button>
        {error && <p role="alert" className="mini-error">{error}</p>}
        <section className="mini-card"><h2>Phiên ứng dụng đang hoạt động</h2><p>Chỉ quản lý phiên Hoàn tiền Shopee, không đăng xuất khỏi ứng dụng Telegram.</p>
            {!sessions && !error && <p role="status">Đang tải…</p>}
            {sessions?.map(session => <div key={session.id} className="finance-list-item"><div><strong>{session.current ? 'Phiên hiện tại' : 'Phiên ứng dụng khác'}</strong><p>Mở lúc {session.created_at}</p><p>Hết hạn {session.expires_at}</p></div><Button variant="outline" disabled={busy} onClick={() => void revoke(session)}>Thu hồi</Button></div>)}
            <label className="mini-checkbox"><input type="checkbox" checked={all} onChange={e => setAll(e.target.checked)} /> Kết thúc tất cả phiên ứng dụng.</label>
            <Button variant="outline" disabled={busy || !all} onClick={() => void revoke()}>Thu hồi tất cả</Button>
        </section>
    </section>
}
