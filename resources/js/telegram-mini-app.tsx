import { useCallback, useEffect, useState } from 'react'
import { MemberOperations, WebMemberOperations } from './member-operations'
import { ShoppingPanel } from './shopping-panel'
import { PayoutPanel } from './payout-panel'
import { AccountMergePanel, AccountSessionsPanel } from './account-merge-panel'
import { OrdersPanel, WalletPanel, FinanceDetailPanel, type FinanceDetail } from './finance-panel'
import { createRoot } from 'react-dom/client'
import { ArrowLeft, ArrowRight, CircleHelp, Compass, House, Link2, RefreshCw, ShieldCheck, ShoppingBag, UserRound, Wallet } from 'lucide-react'
import { Button } from './ui/button'

type Tab = 'home' | 'explore' | 'orders' | 'wallet' | 'profile'
type Account = {
    name: string
    member_code: string
    available_balance: number
    pending_balance: number
    held_balance: number
    email_verified: boolean
    web_linked: boolean
    terms_accepted: boolean
    shopping_bulk_enabled: boolean
    financial_writes_enabled: boolean
    account_merge_enabled: boolean
}
type LegalDocument = { id?: number; title: string; version: string; sections: { title: string; body: string }[] }
type Legal = { terms: LegalDocument; privacy: LegalDocument }
type TelegramApp = {
    initData: string
    colorScheme: 'light' | 'dark'
    ready: () => void
    expand: () => void
    close: () => void
    openLink?: (url: string) => void
    onEvent: (event: string, handler: () => void) => void
    offEvent: (event: string, handler: () => void) => void
    BackButton: { show: () => void; hide: () => void; onClick: (handler: () => void) => void; offClick: (handler: () => void) => void }
}
const telegram = (window as Window & { Telegram?: { WebApp?: TelegramApp } }).Telegram?.WebApp
const navigation = [
    { key: 'home', label: 'Trang chủ', icon: House },
    { key: 'explore', label: 'Khám phá', icon: Compass },
    { key: 'orders', label: 'Đơn hàng', icon: ShoppingBag },
    { key: 'wallet', label: 'Ví', icon: Wallet },
    { key: 'profile', label: 'Cá nhân', icon: UserRound },
] as const
const params = new URLSearchParams(window.location.search)
const launchHash = new URLSearchParams(telegram?.initData ?? '').get('hash') ?? ''
const storeKey = 'telegram-mini-session-v1'
const initialTab = navigation.find(item => item.key === params.get('tab'))?.key ?? 'home'
const money = (amount: number) => new Intl.NumberFormat('vi-VN').format(amount) + ' đ'

class ApiError extends Error {
    constructor(public status: number) { super('Request failed') }
}

async function request<T>(path: string, token?: string, options: RequestInit = {}): Promise<T> {
    const response = await fetch('/api/telegram/mini-app' + path, {
        ...options,
        credentials: 'omit',
        cache: 'no-store',
        headers: { Accept: 'application/json', ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }), ...(token ? { Authorization: 'Bearer ' + token } : {}) },
    })
    if (!response.ok) {
        const error = new ApiError(response.status)
        const data = await response.json().catch(() => null)
        const fieldErrors = data?.errors && typeof data.errors === 'object' ? Object.values(data.errors).flat() : []
        error.message = response.status === 422 ? (typeof fieldErrors[0] === 'string' ? fieldErrors[0] : 'Dữ liệu không hợp lệ.') : [403, 409].includes(response.status) && typeof data?.message === 'string' ? data.message : errorMessage(error)
        throw error
    }
    return response.status === 204 ? undefined as T : await response.json() as T
}

function cachedToken(): string | undefined {
    try {
        const cached = JSON.parse(sessionStorage.getItem(storeKey) ?? 'null')
        if (launchHash && cached?.hash === launchHash && typeof cached.token === 'string') return cached.token
    } catch { /* Storage may be unavailable in an embedded browser. */ }
}

function cacheToken(token?: string) {
    try {
        if (token) sessionStorage.setItem(storeKey, JSON.stringify({ hash: launchHash, token }))
        else sessionStorage.removeItem(storeKey)
    } catch { /* Session remains in memory. */ }
}

function errorMessage(error: unknown) {
    if (error instanceof ApiError) {
        if (error.status === 401 || error.status === 409) return 'Phiên đã hết hạn hoặc đã được sử dụng. Hãy đóng và mở lại ứng dụng từ Telegram.'
        if (error.status === 503) return 'Ứng dụng đang bảo trì. Các lệnh trong chat vẫn có thể sử dụng.'
        if (error.status === 429) return 'Bạn thao tác quá nhanh. Vui lòng thử lại sau.'
    }
    return 'Không kết nối được. Vui lòng kiểm tra mạng và thử lại.'
}

function App({ enabled }: { enabled: boolean }) {
    const [tab, setTab] = useState<Tab>(initialTab)
    const [account, setAccount] = useState<Account | null>(null)
    const [token, setToken] = useState<string>()
    const [loading, setLoading] = useState(enabled && !!telegram?.initData)
    const [error, setError] = useState('')
    const [attempt, setAttempt] = useState(0)
    const [legal, setLegal] = useState<Legal | null>(null)
    const [document, setDocument] = useState<'terms' | 'privacy' | null>(params.get('tab') === 'terms' ? 'terms' : null)
    const [legalError, setLegalError] = useState('')
    const [accepted, setAccepted] = useState(false)
    const [busy, setBusy] = useState(false)
    const [financeRevision, setFinanceRevision] = useState(0)
    const [financeDetail, setFinanceDetail] = useState<FinanceDetail | null>(null)
    const [profilePanel, setProfilePanel] = useState<'merge' | 'sessions' | 'operations' | null>(initialTab === 'profile' && params.get('section') === 'support' ? 'operations' : null)
    const [payoutOpen, setPayoutOpen] = useState(initialTab === 'wallet' && params.get('section') === 'payout')
    const [refreshing, setRefreshing] = useState(false)
    const expireSession = useCallback(() => {
        cacheToken()
        setToken(undefined)
        setAccount(null)
        setFinanceDetail(null)
        setError('Phiên đã hết hạn. Hãy đóng và mở lại ứng dụng từ Telegram.')
    }, [])
    const scopedApi = useCallback(async <T,>(path: string, options?: RequestInit) => {
        try { return await request<T>(path, token, options) }
        catch (error) {
            if (error instanceof ApiError && error.status === 401) expireSession()
            throw error
        }
    }, [token, expireSession])
    const memberApi = useCallback(<T,>(path: string, options?: RequestInit) => scopedApi<T>('/member' + path, options), [scopedApi])
    const payoutApi = useCallback(<T,>(path: string, options?: RequestInit) => scopedApi<T>('/payout' + path, options), [scopedApi])
    const financeApi = useCallback(<T,>(path: string, options?: RequestInit) => scopedApi<T>('/finance' + path, options), [scopedApi])
    const shoppingApi = useCallback(<T,>(path: string, options?: RequestInit) => scopedApi<T>('/shopping' + path, options), [scopedApi])
    const shoppingMode = params.get('section') === 'vouchers' ? 'vouchers' : params.get('section') === 'history' ? 'history' : params.get('section') === 'favorites' ? 'favorites' : params.get('section') === 'deals' ? 'deals' : 'convert'

    useEffect(() => {
        const syncTheme = () => window.document.documentElement.dataset.theme = telegram?.colorScheme ?? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
        syncTheme()
        telegram?.onEvent('themeChanged', syncTheme)
        telegram?.ready()
        telegram?.expand()
        return () => telegram?.offEvent('themeChanged', syncTheme)
    }, [])

    useEffect(() => {
        if (!enabled || !telegram?.initData) return
        let active = true
        const initData = telegram.initData
        const connect = async () => {
            setLoading(true)
            setError('')
            try {
                let currentToken = cachedToken()
                let currentAccount: Account | undefined
                if (currentToken) {
                    try {
                        currentAccount = (await request<{ account: Account }>('/account', currentToken)).account
                    } catch (error) {
                        if (!(error instanceof ApiError) || error.status !== 401) throw error
                        cacheToken()
                        currentToken = undefined
                    }
                }
                if (!currentToken || !currentAccount) {
                    const result = await request<{ token: string; account: Account }>('/session', undefined, { method: 'POST', body: JSON.stringify({ init_data: initData }) })
                    currentToken = result.token
                    currentAccount = result.account
                    cacheToken(currentToken)
                }
                if (active) {
                    setToken(currentToken)
                    setAccount(currentAccount)
                    if (!currentAccount.terms_accepted) setDocument('terms')
                }
            } catch (error) {
                if (active) setError(errorMessage(error))
            } finally {
                if (active) setLoading(false)
            }
        }
        void connect()
        return () => { active = false }
    }, [enabled, attempt])

    useEffect(() => {
        if (!telegram) return
        const back = () => {
            if (document && account?.terms_accepted) setDocument(null)
            else if (profilePanel) setProfilePanel(null)
            else if (payoutOpen) setPayoutOpen(false)
            else if (financeDetail) setFinanceDetail(null)
            else if (!document && tab !== 'home') setTab('home')
            else telegram.close()
        }
        if (document || tab !== 'home') telegram.BackButton.show()
        else telegram.BackButton.hide()
        telegram.BackButton.onClick(back)
        return () => {
            telegram.BackButton.offClick(back)
            telegram.BackButton.hide()
        }
    }, [document, tab, account?.terms_accepted, financeDetail, payoutOpen, profilePanel])

    useEffect(() => {
        if (!document || !token || legal) return
        let active = true
        request<Legal>('/terms', token).then(result => { if (active) setLegal(result) }).catch(error => { if (active) setLegalError(errorMessage(error)) })
        return () => { active = false }
    }, [document, token, legal])

    useEffect(() => {
        if (!token) return
        let active = true
        const controller = new AbortController()
        setRefreshing(true)
        setError('')
        request<{ account: Account }>('/account', token, { signal: controller.signal }).then(result => {
            if (!active) return
            setAccount(result.account)
            if (!result.account.terms_accepted) setDocument('terms')
        }).catch(error => {
            if (!active) return
            if (error instanceof ApiError && error.status === 401) expireSession()
            else setError('Không thể làm mới tài khoản. Dữ liệu hiển thị có thể là lần tải trước.')
        }).finally(() => { if (active) setRefreshing(false) })
        return () => { active = false; controller.abort() }
    }, [token, tab, financeRevision, expireSession])

    useEffect(() => {
        if (!token) return
        const onVisible = () => { if (window.document.visibilityState === 'visible') setFinanceRevision(value => value + 1) }
        window.document.addEventListener('visibilitychange', onVisible)
        return () => window.document.removeEventListener('visibilitychange', onVisible)
    }, [token])

    const switchTab = (next: Tab) => {
        setFinanceDetail(null)
        setPayoutOpen(false)
        setProfilePanel(null)
        setTab(next)
        window.scrollTo({ top: 0, behavior: 'instant' })
    }
    const openPayout = () => { switchTab('wallet'); setPayoutOpen(true) }
    const refresh = () => {
        if (token && !busy && !refreshing) setFinanceRevision(value => value + 1)
    }
    const accept = async () => {
        if (!token || !accepted || !legal?.terms.id || busy) return
        setBusy(true)
        setLegalError('')
        try {
            const result = await request<{ account: Account }>('/terms', token, { method: 'POST', body: JSON.stringify({ document_id: legal.terms.id, accept_terms: true }) })
            setAccount(result.account)
            setDocument(null)
            switchTab('home')
        } catch (error) {
            setLegalError(errorMessage(error))
            if (error instanceof ApiError && error.status === 409) { setLegal(null); setAccepted(false) }
        } finally { setBusy(false) }
    }
    const logout = async () => {
        if (!token || busy) return
        setBusy(true)
        try {
            await request('/session', token, { method: 'DELETE' })
            cacheToken()
            setAccount(null)
            setToken(undefined)
            setError('Đã kết thúc phiên. Hãy mở lại ứng dụng từ Telegram.')
        } catch (error) { setError(errorMessage(error)) }
        finally { setBusy(false) }
    }

    if (!enabled || !telegram?.initData || loading || !account) {
        return <main className="mini-state" aria-live="polite">
            <div className="mini-state-icon">{loading ? <Wallet size={28} /> : <ShieldCheck size={28} />}</div>
            <h1>{loading ? 'Đang mở ứng dụng' : !enabled ? 'Ứng dụng đang bảo trì' : !telegram?.initData ? 'Mở trong Telegram' : 'Không thể mở phiên'}</h1>
            <p>{loading ? 'Đang kết nối với tài khoản của bạn.' : !enabled ? 'Bạn vẫn có thể sử dụng các lệnh trong chat.' : !telegram?.initData ? 'Hãy mở Hoàn tiền Shopee từ nút ứng dụng trong cuộc trò chuyện với bot.' : error}</p>
            {loading && <div className="mini-progress" aria-hidden="true" />}
            {!loading && enabled && telegram?.initData && <Button onClick={() => { setAttempt(value => value + 1) }}>Thử lại</Button>}
            {!loading && telegram?.initData && <Button variant="ghost" onClick={() => telegram.close()}>Đóng ứng dụng</Button>}
        </main>
    }

    if (document) {
        const selected = legal?.[document]
        return <main className="mini-content mini-legal">
            <header className="mini-page-heading">
                {account.terms_accepted && <button className="mini-icon-button" aria-label="Quay lại" onClick={() => setDocument(null)}><ArrowLeft size={22} /></button>}
                <div><h1>{selected?.title ?? (document === 'terms' ? 'Điều khoản sử dụng' : 'Chính sách bảo mật')}</h1>
                    {selected && <p>Phiên bản {selected.version}</p>}</div>
            </header>
            {!account.terms_accepted && <section className="mini-card"><h2>Bắt đầu nhận hoàn tiền</h2><ol className="mini-steps"><li>Gửi link Shopee vào chat.</li><li>Mua qua link được tạo.</li><li>Nhận tiền khi đơn đủ điều kiện.</li></ol></section>}
            <div className="mini-legal-switch"><Button variant={document === 'terms' ? 'default' : 'outline'} onClick={() => setDocument('terms')}>Điều khoản</Button><Button variant={document === 'privacy' ? 'default' : 'outline'} onClick={() => setDocument('privacy')}>Bảo mật</Button></div>
            {legalError && <p role="alert" className="mini-error">{legalError}</p>}
            {!selected && !legalError && <p role="status">Đang tải nội dung…</p>}
            {!selected && legalError && <Button variant="outline" onClick={async () => { if (!token) return; setLegalError(''); try { setLegal(await request<Legal>('/terms', token)) } catch (error) { setLegalError(errorMessage(error)) } }}>Tải lại</Button>}
            {selected?.sections.map((section, index) => <section className="mini-legal-section" key={index}><h2>{section.title}</h2><p>{section.body}</p></section>)}
            {!account.terms_accepted && document === 'terms' && legal?.terms.id && <section className="mini-card">
                <label className="mini-checkbox"><input type="checkbox" checked={accepted} onChange={event => setAccepted(event.target.checked)} /> Tôi đã đọc và đồng ý với điều khoản sử dụng.</label>
                <Button disabled={!accepted || busy} onClick={accept}>{busy ? 'Đang xác nhận…' : 'Đồng ý và bắt đầu'}</Button>
            </section>}
        </main>
    }

    return <div className="mini-shell">
        <main className="mini-content" id="mini-main">
            <header className="mini-page-heading">
                <div><p className="mini-brand">Hoàn tiền Shopee</p><h1>{tab === 'home' ? 'Chào ' + account.name : navigation.find(item => item.key === tab)?.label}</h1></div>
                <button className="mini-icon-button" aria-label="Làm mới dữ liệu" disabled={busy || refreshing} aria-busy={refreshing} onClick={refresh}><RefreshCw size={20} /></button>
            </header>
            {error && <p role="alert" className="mini-error">{error}</p>}
            {tab === 'home' && <section className="mini-card mini-balance">
                <p className="mini-muted">Số dư khả dụng</p><strong>{money(account.available_balance)}</strong>
                <div className="mini-balance-row"><span>Đang chờ duyệt</span><b>{money(account.pending_balance)}</b></div>
                <div className="mini-balance-row"><span>Đang rút</span><b>{money(account.held_balance)}</b></div>
                {tab === 'home' && <Button variant="outline" onClick={() => switchTab('wallet')}>Xem ví tiền <ArrowRight size={16} /></Button>}
            </section>}
            {tab === 'home' && <>
                <section className="mini-card"><div className="mini-card-heading"><Link2 size={22} /><h2>Đổi link hoàn tiền</h2></div><p>Dán link sản phẩm hoặc gửi vào cuộc trò chuyện với bot.</p><Button onClick={() => switchTab('explore')}>Đổi link ngay <ArrowRight size={16} /></Button></section>
                <section className="mini-card"><h2>Cách nhận hoàn tiền</h2><ol className="mini-steps"><li>Gửi link sản phẩm Shopee.</li><li>Mua hàng qua link hoàn tiền.</li><li>Theo dõi đơn và nhận tiền khi đủ điều kiện.</li></ol></section>
            </>}
            <div hidden={tab !== 'explore'}>{token && <ShoppingPanel api={shoppingApi} initialMode={shoppingMode} bulkEnabled={account.shopping_bulk_enabled} openLink={openShoppingLink} />}</div>
            {token && tab === 'orders' && <div hidden={financeDetail !== null}><OrdersPanel api={financeApi} revision={financeRevision} onDetail={detail => { setFinanceDetail(detail); window.scrollTo(0, 0) }} /></div>}
            {token && tab === 'wallet' && <div hidden={financeDetail !== null || (payoutOpen && account.financial_writes_enabled)}><WalletPanel api={financeApi} revision={financeRevision} financialWritesEnabled={account.financial_writes_enabled} onPayout={openPayout} initialHistory={params.get('section') === 'withdrawals' ? 'withdrawals' : 'ledger'} onDetail={detail => { setFinanceDetail(detail); window.scrollTo(0, 0) }} /></div>}
            {token && tab === 'wallet' && payoutOpen && account.financial_writes_enabled && <PayoutPanel api={payoutApi} memberCode={account.member_code} onBack={() => { setPayoutOpen(false); setFinanceRevision(value => value + 1) }} onRefresh={() => setFinanceRevision(value => value + 1)} />}
            {token && financeDetail && (tab === 'orders' || tab === 'wallet') && <FinanceDetailPanel api={financeApi} detail={financeDetail} revision={financeRevision} onBack={() => setFinanceDetail(null)} />}
            {token && tab === 'profile' && profilePanel === 'operations' && <><Button variant="ghost" onClick={() => setProfilePanel(null)}><ArrowLeft size={18} /> Quay lại</Button><MemberOperations api={memberApi} initialMode={params.get('section') === 'support' ? 'support' : 'inbox'} /></>}
            {token && tab === 'profile' && profilePanel === 'merge' && account.account_merge_enabled && <AccountMergePanel api={scopedApi} onBack={() => setProfilePanel(null)} />}
            {token && tab === 'profile' && profilePanel === 'sessions' && <AccountSessionsPanel api={scopedApi} onBack={() => setProfilePanel(null)} onEnd={expireSession} />}
            {tab === 'profile' && !profilePanel && <>
                <section className="mini-card"><h2>Thông tin tài khoản</h2><dl className="mini-details"><div><dt>Mã thành viên</dt><dd>{account.member_code}</dd></div><div><dt>Telegram</dt><dd>Đã kết nối</dd></div><div><dt>Email</dt><dd>{account.email_verified ? 'Đã xác minh' : 'Chưa xác minh'}</dd></div><div><dt>Phương thức web</dt><dd>{account.web_linked ? 'Đã liên kết' : 'Telegram'}</dd></div></dl></section>
                {account.account_merge_enabled && <Button variant="outline" onClick={() => setProfilePanel('merge')}>Hợp nhất tài khoản</Button>}
                <Button variant="outline" onClick={() => setProfilePanel('operations')}>Thông báo và hỗ trợ</Button>
                <Button variant="outline" onClick={() => setProfilePanel('sessions')}>Quản lý phiên ứng dụng</Button>
                {account.financial_writes_enabled && <Button variant="outline" onClick={openPayout}>Xác minh email và ngân hàng</Button>}
                <section className="mini-card mini-actions"><Button variant="ghost" onClick={() => setDocument('terms')}><ShieldCheck size={20} /> Điều khoản sử dụng <ArrowRight size={16} /></Button><Button variant="ghost" onClick={() => setDocument('privacy')}><ShieldCheck size={20} /> Chính sách bảo mật <ArrowRight size={16} /></Button><Button variant="ghost" onClick={() => telegram?.close()}><CircleHelp size={20} /> Hỗ trợ trong chat <ArrowRight size={16} /></Button></section>
                <Button variant="outline" disabled={busy} onClick={logout}>Kết thúc phiên ứng dụng</Button>
            </>}
        </main>
        <nav className="mini-navigation" aria-label="Điều hướng chính">
            {navigation.map(item => <button key={item.key} aria-current={tab === item.key ? 'page' : undefined} onClick={() => switchTab(item.key)}><item.icon size={22} strokeWidth={tab === item.key ? 2.3 : 1.8} aria-hidden="true" /><span>{item.label}</span></button>)}
        </nav>
    </div>
}

function openShoppingLink(url: string) {
    try {
        const parsed = new URL(url)
        if (parsed.protocol !== 'https:') return
        if (telegram?.openLink) telegram.openLink(url)
        else window.open(url, '_blank', 'noopener,noreferrer')
    } catch { /* An invalid URL is never opened. */ }
}

const root = window.document.getElementById('telegram-mini-app')
if (root) createRoot(root).render(<App enabled={root.dataset.enabled === 'true'} />)

const webRoot = window.document.getElementById('web-shopping')
async function webShoppingApi<T>(path: string, options: RequestInit = {}): Promise<T> {
    const response = await fetch('/shopping/data' + path, {
        ...options, cache: 'no-store', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
    })
    if (!response.ok) {
        const data = await response.json().catch(() => null)
        throw new Error(response.status === 422 ? (data?.errors?.input?.[0] ?? 'Dữ liệu không hợp lệ.') : response.status === 403 ? 'Vui lòng chấp thuận điều khoản.' : response.status === 401 || response.status === 419 ? 'Phiên đăng nhập đã hết hạn. Vui lòng tải lại trang.' : 'Không thể tải dữ liệu. Vui lòng thử lại.')
    }
    return await response.json() as T
}
if (webRoot) createRoot(webRoot).render(<ShoppingPanel api={webShoppingApi} bulkEnabled={webRoot.dataset.bulk === 'true'} initialMode={params.get('section') === 'history' ? 'history' : params.get('section') === 'favorites' ? 'favorites' : 'convert'} openLink={openShoppingLink} />)

const operationsRoot = window.document.getElementById('web-member-operations')
if (operationsRoot) createRoot(operationsRoot).render(<WebMemberOperations />)
