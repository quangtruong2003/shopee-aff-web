import { useEffect, useState } from 'react'
import { ArrowLeft, ShieldCheck } from 'lucide-react'
import { Button } from './ui/button'

type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Info = { email_verified: boolean; email: string | null; email_on_file: boolean; bank: { name: string; number: string; verified: boolean } | null; bank_cooldown: string | null; banks: { code: string; name: string }[]; eligibility: { can_withdraw: boolean; available_balance: number; min_amount_vnd: number; fee_vnd: number; is_locked: boolean; has_pending_withdrawal: boolean; needs_verification: boolean } }
type Challenge = { challenge: string; masked_destination: string; expires_at: number; resend_after: number }
type Preview = { confirmation: string; key: string; expires_at: number; amount: number; fee: number; net: number; balance_after: number; bank: string; number: string; email: string }
type Receipt = { id: number; code: string; status: string; amount: number; fee: number; net: number }
type Pending = { key: string; expires_at: number }
type Step = 'overview' | 'email' | 'bank' | 'review' | 'receipt'
const money = (amount: number) => new Intl.NumberFormat('vi-VN').format(amount) + ' đ'
const errorText = (error: unknown) => error instanceof Error ? error.message : 'Không thể kết nối. Vui lòng thử lại.'
const otpValid = (otp: string) => /^[0-9]{6}$/.test(otp)

function Rows({ rows }: { rows: [string, string][] }) {
    return <dl className="mini-details">{rows.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
}
function OtpField({ value, onChange, busy }: { value: string; onChange: (value: string) => void; busy: boolean }) {
    return <label>Mã xác thực email<input autoComplete="one-time-code" inputMode="numeric" maxLength={6} value={value} onChange={event => onChange(event.target.value.replace(/[^0-9]/g, ''))} disabled={busy} placeholder="6 chữ số" /></label>
}

export function PayoutPanel({ api, memberCode, onBack, onRefresh }: { api: Api; memberCode: string; onBack: () => void; onRefresh: () => void }) {
    const storageKey = 'mini-payout-pending-v1:' + memberCode
    const [info, setInfo] = useState<Info>()
    const [step, setStep] = useState<Step>('overview')
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const [email, setEmail] = useState('')
    const [bankCode, setBankCode] = useState('')
    const [number, setNumber] = useState('')
    const [name, setName] = useState('')
    const [remove, setRemove] = useState(false)
    const [confirmed, setConfirmed] = useState(false)
    const [amount, setAmount] = useState('')
    const [otp, setOtp] = useState('')
    const [challenge, setChallenge] = useState<Challenge>()
    const [draft, setDraft] = useState<Preview>()
    const [receipt, setReceipt] = useState<Receipt>()
    const [sent, setSent] = useState<{ masked_destination: string; expires_at: number; resend_after: number }>()
    const [resendAt, setResendAt] = useState(0)
    const [clock, setClock] = useState(Date.now())
    const [pending, setPending] = useState<Pending | null>(() => {
        try {
            const value = JSON.parse(sessionStorage.getItem(storageKey) ?? 'null')
            return typeof value?.key === 'string' && typeof value.expires_at === 'number' ? value : null
        } catch { return null }
    })
    const [checkedMissing, setCheckedMissing] = useState(false)

    useEffect(() => {
        let active = true
        api<Info>('/info').then(value => { if (active) setInfo(value) }).catch(error => { if (active) setError(errorText(error)) })
        return () => { active = false }
    }, [api])
    useEffect(() => {
        const timer = window.setInterval(() => setClock(Date.now()), 1000)
        return () => window.clearInterval(timer)
    }, [])
    const remember = (value: Pending | null) => {
        setPending(value)
        setCheckedMissing(false)
        try {
            if (value) sessionStorage.setItem(storageKey, JSON.stringify(value))
            else sessionStorage.removeItem(storageKey)
        } catch { /* Only the recovery key is stored; no sensitive input. */ }
    }
    const run = async (action: () => Promise<void>) => {
        if (busy) return
        setBusy(true)
        setError('')
        try { await action() } catch (error) { setError(errorText(error)) }
        finally { setBusy(false) }
    }
    const post = <T,>(path: string, body: object) => api<T>(path, { method: 'POST', body: JSON.stringify(body) })
    const refresh = async () => { setInfo(await api<Info>('/info')); onRefresh() }
    const reset = (next: Step = 'overview') => {
        setStep(next); setError(''); setOtp(''); setChallenge(undefined); setDraft(undefined); setSent(undefined); setResendAt(0)
        setNumber(''); setName(''); setBankCode(''); setConfirmed(false); setRemove(false); setEmail('')
    }
    const back = () => { if (busy) return; if (step === 'overview' || pending) onBack(); else reset() }
    const wait = Math.max(0, Math.ceil((resendAt - clock) / 1000))
    const markSent = (value: { resend_after: number }) => { setResendAt(Date.now() + value.resend_after * 1000); setOtp('') }
    const sendLabel = wait ? 'Gửi lại sau ' + wait + ' giây' : 'Gửi mã email'
    const bankData = { bank_code: bankCode, bank_account_number: number, bank_account_name: name, confirmed, remove }
    const bankReady = confirmed && (remove || (!!bankCode && number.trim().length >= 4 && name.trim().length >= 2))
    const amountVnd = Number(amount)
    const eligibility = info?.eligibility
    const canPreview = !!(info?.email_verified && info.bank && !info.bank_cooldown && eligibility?.can_withdraw && Number.isSafeInteger(amountVnd) && amountVnd >= eligibility.min_amount_vnd && amountVnd <= eligibility.available_balance)
    const finish = (value: Receipt) => { setReceipt(value); remember(null); reset('receipt'); onRefresh() }
    const confirmWithdrawal = () => void run(async () => {
        if (!draft) return
        remember({ key: draft.key, expires_at: draft.expires_at })
        try {
            const result = await post<Receipt>('/confirm', { confirmation: draft.confirmation, otp })
            finish(result)
        } catch (e) {
            const status = (e as { status?: number })?.status
            if (status && status < 500) remember(null)
            else setError('Chưa xác định kết quả. Kiểm tra trạng thái lệnh trước khi thử lại.')
            throw e
        }
    })
    const check = () => void run(async () => {
        if (!pending) return
        const result = await api<{ found: boolean } & Receipt>('/status?' + new URLSearchParams({ key: pending.key }))
        if (result.found) finish(result)
        else { setCheckedMissing(true); setError('Chưa tìm thấy lệnh đã ghi nhận. Không gửi một lệnh mới khi kết quả còn chưa rõ.') }
    })

    return <section className="finance-panel" aria-label="Rút tiền và xác minh">
        <Button variant="ghost" disabled={busy} onClick={back}><ArrowLeft size={18} /> {step === 'overview' || pending ? 'Về ví tiền' : 'Quay lại'}</Button>
        {error && <p className="mini-error" role="alert">{error}</p>}
        {pending ? <section className="mini-card"><h2>Kiểm tra kết quả lệnh rút</h2><p>Không tạo lệnh mới cho đến khi xác định trạng thái của lệnh đang gửi.</p><Button disabled={busy} onClick={check}>Kiểm tra trạng thái</Button>{checkedMissing && draft && clock < draft.expires_at * 1000 && <><OtpField value={otp} onChange={setOtp} busy={busy} /><Button variant="outline" disabled={busy || !otpValid(otp)} onClick={confirmWithdrawal}>Gửi lại đúng lệnh này</Button></>}{checkedMissing && clock > (pending.expires_at + 60) * 1000 && <Button variant="outline" disabled={busy} onClick={() => { remember(null); reset(); void run(refresh) }}>Kiểm tra lại từ đầu</Button>}</section>
        : step === 'receipt' && receipt ? <section className="mini-card"><div className="mini-card-heading"><ShieldCheck size={24} /><h2>{receipt.status === 'pending' ? 'Đã tiếp nhận lệnh rút' : 'Trạng thái lệnh rút'}</h2></div><Rows rows={ [['Mã lệnh', receipt.code], ['Trạng thái', receipt.status === 'pending' ? 'Chờ duyệt' : receipt.status === 'paid' ? 'Đã chuyển khoản' : 'Đã từ chối'], ['Số tiền rút', money(receipt.amount)], ['Phí', money(receipt.fee)], ['Số tiền sau phí', money(receipt.net)]] } /><p>Tiền chỉ được xác nhận đã chuyển khoản khi trạng thái thực tế là đã thanh toán.</p><Button onClick={onBack}>Về ví và lịch sử</Button></section>
        : !info ? <section className="mini-card"><p role="status">{error ? 'Không tải được thông tin.' : 'Đang kiểm tra điều kiện rút tiền…'}</p>{error && <Button variant="outline" disabled={busy} onClick={() => void run(refresh)}>Thử lại</Button>}</section>
        : step === 'email' ? <section className="mini-card finance-filters"><h2>Xác minh email</h2><p>Email dùng cho xác thực rút tiền, không yêu cầu tạo mật khẩu. {info.email_on_file ? 'Nhập đúng email đã có trên tài khoản.' : ''}</p>
            <label>Địa chỉ email<input type="email" autoComplete="email" value={email} disabled={busy || !!challenge} onChange={event => setEmail(event.target.value)} /></label>
            {challenge && <><p>Đã gửi mã đến {challenge.masked_destination}. Mã có hiệu lực tối đa 5 phút.</p><OtpField value={otp} onChange={setOtp} busy={busy} /></>}
            <Button variant={challenge ? 'outline' : 'default'} disabled={busy || wait > 0 || !email.includes('@')} onClick={() => void run(async () => { const result = await post<Challenge>('/email/send', { email }); setChallenge(result); markSent(result) })}>{sendLabel}</Button>
            {challenge && <Button disabled={busy || !otpValid(otp) || clock >= challenge.expires_at * 1000} onClick={() => void run(async () => { await post('/email/verify', { email, challenge: challenge.challenge, otp }); reset(); await refresh() })}>Xác minh email</Button>}
        </section>
        : step === 'bank' ? <section className="mini-card finance-filters"><h2>{remove ? 'Xóa ngân hàng đã lưu' : 'Tài khoản nhận tiền'}</h2><p>Chỉ lưu thông tin đã xác nhận. Hệ thống chưa xác minh chủ tài khoản qua ngân hàng.</p>
            {!remove && <><label>Ngân hàng<select value={bankCode} disabled={busy || !!challenge} onChange={event => setBankCode(event.target.value)}><option value="">Chọn ngân hàng</option>{info.banks.map(bank => <option key={bank.code} value={bank.code}>{bank.name}</option>)}</select></label><label>Số tài khoản<input autoComplete="off" value={number} maxLength={40} disabled={busy || !!challenge} onChange={event => setNumber(event.target.value)} /></label><label>Tên chủ tài khoản<input autoComplete="off" maxLength={120} value={name} disabled={busy || !!challenge} onChange={event => setName(event.target.value)} /></label></>}
            <label className="mini-checkbox"><input type="checkbox" checked={confirmed} disabled={busy || !!challenge} onChange={event => setConfirmed(event.target.checked)} /> {remove ? 'Tôi đồng ý xóa tài khoản nhận tiền.' : 'Tôi đã kiểm tra chính xác thông tin ngân hàng.'}</label>
            {challenge && <><p>Đã gửi mã đến {challenge.masked_destination}.</p><OtpField value={otp} onChange={setOtp} busy={busy} /></>}
            <Button variant={challenge ? 'outline' : 'default'} disabled={busy || wait > 0 || !bankReady} onClick={() => void run(async () => { const result = await post<Challenge>('/bank/send', bankData); setChallenge(result); markSent(result) })}>{sendLabel}</Button>
            {challenge && <Button disabled={busy || !otpValid(otp) || clock >= challenge.expires_at * 1000} onClick={() => void run(async () => { await post('/bank/save', { ...bankData, challenge: challenge.challenge, otp }); reset(); await refresh() })}>{remove ? 'Xác nhận xóa' : 'Lưu tài khoản nhận tiền'}</Button>}
        </section>
        : step === 'review' && draft ? <section className="mini-card finance-filters"><h2>Kiểm tra lệnh rút</h2><Rows rows={ [['Số tiền rút', money(draft.amount)], ['Phí rút', money(draft.fee)], ['Thực nhận dự kiến', money(draft.net)], ['Số dư sau khi tạm giữ', money(draft.balance_after)], ['Ngân hàng', draft.bank], ['Số tài khoản', draft.number], ['Email xác thực', draft.email]] } /><p>Kiểm tra thông tin trước khi xác nhận. Mỗi lệnh yêu cầu OTP email riêng.</p>
            {sent && <><p>Đã gửi mã đến {sent.masked_destination}.</p><OtpField value={otp} onChange={setOtp} busy={busy} /></>}
            {clock >= draft.expires_at * 1000 ? <p role="alert">Lệnh đã hết hạn. Quay lại để kiểm tra lại số tiền.</p> : <><Button variant={sent ? 'outline' : 'default'} disabled={busy || wait > 0} onClick={() => void run(async () => { const result = await post<Challenge>('/otp', { confirmation: draft.confirmation }); setSent(result); markSent(result) })}>{sendLabel}</Button><Button disabled={busy || !sent || !otpValid(otp) || clock >= sent.expires_at * 1000} onClick={confirmWithdrawal}>Xác nhận rút tiền</Button></>}
        </section>
        : <>
            <section className="mini-card"><h2>Xác minh và nhận tiền</h2><Rows rows={ [['Email', info.email_verified ? (info.email ?? 'Đã xác minh') : 'Chưa xác minh'], ['Ngân hàng', info.bank ? info.bank.name + ' · ' + info.bank.number : 'Chưa lưu']] } />
                {!info.email_verified ? <Button onClick={() => reset('email')}>Xác minh email</Button> : <><Button variant="outline" onClick={() => reset('bank')}>{info.bank ? 'Đổi ngân hàng' : 'Thêm ngân hàng'}</Button>{info.bank && <Button variant="ghost" onClick={() => { reset('bank'); setRemove(true) }}>Xóa ngân hàng</Button>}</>}
                {info.bank_cooldown && <p>Ngân hàng mới có thể sử dụng từ {info.bank_cooldown}.</p>}
            </section>
            <section className="mini-card finance-filters"><h2>Rút tiền</h2><Rows rows={ [['Khả dụng', money(info.eligibility.available_balance)], ['Tối thiểu', money(info.eligibility.min_amount_vnd)], ['Phí', money(info.eligibility.fee_vnd)]] } />
                {info.eligibility.has_pending_withdrawal ? <p>Đang có lệnh rút chờ duyệt.</p> : info.eligibility.is_locked ? <p>Tài khoản đang tạm khóa rút tiền.</p> : !info.email_verified || !info.bank || info.bank_cooldown ? <p>Hoàn thành xác minh email và ngân hàng trước khi rút.</p> : !info.eligibility.can_withdraw ? <p>Chưa đủ điều kiện rút tiền.</p> : <><label>Số tiền rút (VND)<input inputMode="numeric" value={amount} maxLength={15} disabled={busy} onChange={event => setAmount(event.target.value.replace(/[^0-9]/g, ''))} /></label><div className="finance-fields"><Button variant="outline" disabled={busy} onClick={() => setAmount(String(info.eligibility.min_amount_vnd))}>Tối thiểu</Button><Button variant="outline" disabled={busy} onClick={() => setAmount(String(info.eligibility.available_balance))}>Rút tối đa</Button></div><Button disabled={busy || !canPreview} onClick={() => void run(async () => { setDraft(await post<Preview>('/preview', { amount_vnd: amountVnd })); setStep('review'); setSent(undefined); setOtp(''); setResendAt(0) })}>Kiểm tra lệnh rút</Button></>}
            </section>
        </>}
    </section>
}
