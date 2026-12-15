import { useEffect, useState } from 'react'
import { ArrowLeft, ChevronRight, ReceiptText } from 'lucide-react'
import { Button } from './ui/button'
import { formatSignedVnd, formatVnDateTime, formatVnd } from './lib/vn-format'

type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Page<T> = { items: T[]; page: number; total: number; has_more: boolean }
type Status = { status: string; label: string }
type Order = { order_id: string; item_count: number; name: string; statuses: Status[]; cashback: number; remaining: number; ordered_at: string | null }
type OrderItem = { id: number; name: string; status: string; status_label: string; order_amount: number; cashback: number; remaining: number; unlocked: number; credited_total: number | null; deducted_total: number | null; ordered_at: string | null; unlocked_at: string | null }
type Orders = Page<Order> & { counts: Record<string, number>; summary: { orders: number; items: number; pending: number; ready: number; net: number; ledger_mismatch: boolean }; last_reconciled_at: string | null }
type Transaction = { id: number; wallet_member: string; type: string; label: string; bucket: string; amount: number; before: number; after: number; is_transfer: boolean; reference: string | null; created_at: string | null }
type Withdrawal = { id: number; code: string; status: string; label: string; amount: number; fee: number; net: number; bank: string; number: string; created_at: string | null; processed_at: string | null }
type Wallet = { balances: { available: number; pending: number; held: number }; bank: { name: string; number: string } | null; last_reconciled_at: string | null }
export type FinanceDetail = { kind: 'order'; code: string } | { kind: 'transaction' | 'withdrawal'; id: number }
type DetailData = { order_id: string; items: OrderItem[]; last_reconciled_at: string | null } | { item: Transaction; entries: Transaction[] } | { item: Withdrawal; refund: number }
type Shared = { api: Api; revision: number; onDetail: (detail: FinanceDetail) => void }

const orderStatuses = [['all', 'Tất cả'], ['pending', 'Chờ đối soát'], ['ready', 'Chờ cộng ví'], ['unlocked', 'Đã cộng ví'], ['cancelled', 'Đã hủy'], ['clawback', 'Thu hồi']]
const ledgerTypes = [['all', 'Tất cả giao dịch'], ['pending_add', 'Ghi nhận tiền hoàn'], ['pending_adjust', 'Điều chỉnh chờ duyệt'], ['unlock_to_available', 'Cộng tiền hoàn khả dụng'], ['clawback_deduct', 'Thu hồi tiền hoàn'], ['withdrawal_hold', 'Tạm giữ lệnh rút'], ['withdrawal_refund', 'Hoàn lại tiền rút'], ['admin_adjust', 'Điều chỉnh số dư'], ['account_merge', 'Chuyển số dư hợp nhất']]
const withdrawalStatuses = [['all', 'Tất cả'], ['pending', 'Chờ duyệt'], ['paid', 'Đã chuyển khoản'], ['rejected', 'Đã từ chối']]
const dateRangeOptions = [['all', 'Tất cả'], ['7', '7 ngày'], ['30', '30 ngày'], ['90', '90 ngày'], ['custom', 'Tùy chọn']]

function useFinance<T>(api: Api, path: string, revision: number) {
    const [state, setState] = useState<{ key: string; data?: T; error?: string }>({ key: '' })
    const [retry, setRetry] = useState(0)
    const key = path + ':' + revision + ':' + retry
    useEffect(() => {
        const controller = new AbortController()
        let active = true
        api<T>(path, { signal: controller.signal }).then(data => {
            if (active) setState({ key, data })
        }).catch(error => {
            if (active && !(error instanceof DOMException && error.name === 'AbortError')) {
                setState({ key, error: error instanceof Error ? error.message : 'Không thể tải dữ liệu.' })
            }
        })
        return () => { active = false; controller.abort() }
    }, [api, path, key])
    return { data: state.key === key ? state.data : undefined, error: state.key === key ? state.error : undefined, retry: () => setRetry(value => value + 1) }
}

function Loading({ error, retry }: { error?: string; retry: () => void }) {
    return error ? <section className="mini-card" role="alert"><h2>Không thể tải dữ liệu</h2><p>{error}</p><Button type="button" variant="outline" onClick={retry}>Thử lại</Button></section>
        : <section className="mini-card finance-skeleton" role="status"><span className="sr-only">Đang tải dữ liệu…</span><div /><div /><div /></section>
}
function Empty({ title, text }: { title: string; text: string }) {
    return <section className="mini-card finance-empty"><ReceiptText size={28} aria-hidden="true" /><h2>{title}</h2><p>{text}</p></section>
}
function Pagination({ data, setPage }: { data: Page<unknown>; setPage: (page: number) => void }) {
    if (data.page <= 1 && !data.has_more) return null
    return <div className="finance-pagination"><Button type="button" variant="outline" disabled={data.page <= 1} onClick={() => setPage(data.page - 1)}>Trang trước</Button><span>Trang {data.page}</span><Button type="button" variant="outline" disabled={!data.has_more} onClick={() => setPage(data.page + 1)}>Trang sau</Button></div>
}
function Select({ label, value, options, onChange }: { label: string; value: string; options: string[][]; onChange: (value: string) => void }) {
    return <label>{label}<select value={value} onChange={event => onChange(event.target.value)}>{options.map(([key, name]) => <option key={key} value={key}>{name}</option>)}</select></label>
}
function CustomDateFields({ from, to, onFrom, onTo }: { from: string; to: string; onFrom: (value: string) => void; onTo: (value: string) => void }) {
    return <div className="finance-date-fields finance-fields-full">
        <label>Từ ngày<input type="date" value={from} onChange={event => onFrom(event.target.value)} /></label>
        <label>Đến ngày<input type="date" value={to} onChange={event => onTo(event.target.value)} /></label>
    </div>
}
function Rows({ rows }: { rows: [string, string][] }) {
    return <dl className="mini-details">{rows.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
}

export function OrdersPanel({ api, revision, onDetail }: Shared) {
    const [status, setStatus] = useState('all')
    const [query, setQuery] = useState('')
    const [search, setSearch] = useState('')
    const [sort, setSort] = useState('new')
    const [range, setRange] = useState('all')
    const [from, setFrom] = useState('')
    const [to, setTo] = useState('')
    const [page, setPage] = useState(1)
    const params = new URLSearchParams({ status, q: search, sort, range, from, to, page: String(page) })
    const { data, error, retry } = useFinance<Orders>(api, '/orders?' + params, revision)
    return <section className="finance-panel">
        {data ? <section className="mini-card"><h2>Hoàn tiền từ đơn hàng</h2><Rows rows={ [['Chờ đối soát', formatVnd(data.summary.pending)], ['Chờ cộng ví', formatVnd(data.summary.ready)], ['Đã cộng ròng theo sổ ví', formatVnd(data.summary.net)], ['Đối soát gần nhất', formatVnDateTime(data.last_reconciled_at)]] } />{data.summary.ledger_mismatch && <p>Thông tin đơn và sổ ví đang có chênh lệch. Số dư ví vẫn theo sổ cái hiện tại.</p>}</section> : <Loading error={error} retry={retry} />}
        <form className="mini-card finance-filters" onSubmit={event => { event.preventDefault(); setPage(1); setSearch(query) }}>
            <label htmlFor="order-search">Tìm mã đơn hoặc sản phẩm</label>
            <div className="shopping-search"><input id="order-search" value={query} maxLength={100} onChange={event => setQuery(event.target.value)} /><Button type="submit" variant="outline">Tìm</Button></div>
            <Select label="Trạng thái đơn" value={status} options={orderStatuses.map(([key, label]) => [key, data ? label + ' (' + (data.counts[key] ?? 0) + ')' : label])} onChange={value => { setStatus(value); setPage(1) }} />
            <div className="finance-fields">
                <Select label="Sắp xếp" value={sort} options={ [['new', 'Mới nhất'], ['old', 'Cũ nhất'], ['high', 'Hoàn tiền cao'], ['low', 'Hoàn tiền thấp']] } onChange={value => { setSort(value); setPage(1) }} />
                <Select label="Thời gian" value={range} options={dateRangeOptions} onChange={value => { setRange(value); setPage(1) }} />
            </div>
            {range === 'custom' && <CustomDateFields from={from} to={to} onFrom={value => { setFrom(value); setPage(1) }} onTo={value => { setTo(value); setPage(1) }} />}
        </form>
        {data && <><p className="mini-muted" role="status">{data.total} đơn phù hợp</p>{data.items.length === 0 ? <Empty title="Không có đơn hàng phù hợp" text="Đổi bộ lọc hoặc đợi kỳ đối soát tiếp theo." /> : data.items.map(order => <button type="button" className="mini-card finance-list-item" key={order.order_id} onClick={() => onDetail({ kind: 'order', code: order.order_id })}><div><p className="finance-code">#{order.order_id}</p><h2>{order.name}{order.item_count > 1 ? ' và ' + (order.item_count - 1) + ' sản phẩm khác' : ''}</h2><p>{order.statuses.length > 1 ? 'Nhiều trạng thái' : order.statuses[0]?.label ?? 'Chưa xác định'} · {formatVnDateTime(order.ordered_at)}</p></div><div className="finance-list-value"><strong>{formatVnd(order.cashback)}</strong><ChevronRight size={16} aria-hidden="true" /></div></button>)}<Pagination data={data} setPage={setPage} /></>}
    </section>
}

export function WalletPanel({ api, revision, onDetail, initialHistory = 'ledger', financialWritesEnabled = false, onPayout }: Shared & { initialHistory?: 'ledger' | 'withdrawals'; financialWritesEnabled?: boolean; onPayout?: () => void }) {
    const [tab, setTab] = useState(initialHistory)
    const [query, setQuery] = useState('')
    const [search, setSearch] = useState('')
    const [type, setType] = useState('all')
    const [bucket, setBucket] = useState('all')
    const [status, setStatus] = useState('all')
    const [range, setRange] = useState('all')
    const [from, setFrom] = useState('')
    const [to, setTo] = useState('')
    const [page, setPage] = useState(1)
    const wallet = useFinance<Wallet>(api, '/wallet', revision)
    const params = new URLSearchParams({ tab, q: search, type, bucket, status, range, from, to, [tab === 'ledger' ? 'ledger_page' : 'withdrawal_page']: String(page) })
    const history = useFinance<Page<Transaction | Withdrawal>>(api, '/ledger?' + params, revision)
    const selectTab = (next: 'ledger' | 'withdrawals') => { setTab(next); setPage(1); setQuery(''); setSearch('') }
    return <section className="finance-panel">
        {wallet.data ? <><section className="mini-card mini-balance"><p className="mini-muted">Số dư khả dụng</p><strong>{formatVnd(wallet.data.balances.available)}</strong><Rows rows={ [['Đang chờ duyệt', formatVnd(wallet.data.balances.pending)], ['Đang rút (đã tạm giữ)', formatVnd(wallet.data.balances.held)], ['Đối soát gần nhất', formatVnDateTime(wallet.data.last_reconciled_at)]] } /></section><section className="mini-card"><h2>Tài khoản nhận tiền</h2>{wallet.data.bank ? <Rows rows={ [['Ngân hàng', wallet.data.bank.name], ['Số tài khoản', wallet.data.bank.number]] } /> : <p>Chưa lưu ngân hàng.</p>}{financialWritesEnabled ? <Button type="button" onClick={onPayout}>Rút tiền và quản lý ngân hàng</Button> : <p>Quản lý ngân hàng và tạo lệnh rút trong Mini App đang tạm tắt. Không gửi thông tin ngân hàng hoặc OTP vào chat.</p>}</section></> : <Loading error={wallet.error} retry={wallet.retry} />}
        <div className="finance-fields"><Button type="button" aria-pressed={tab === 'ledger'} variant={tab === 'ledger' ? 'default' : 'outline'} onClick={() => selectTab('ledger')}>Giao dịch ví</Button><Button type="button" aria-pressed={tab === 'withdrawals'} variant={tab === 'withdrawals' ? 'default' : 'outline'} onClick={() => selectTab('withdrawals')}>Lệnh rút tiền</Button></div>
        <form className="mini-card finance-filters" onSubmit={event => { event.preventDefault(); setSearch(query); setPage(1) }}>
            <label htmlFor="ledger-search">Tìm mã tham chiếu</label>
            <div className="shopping-search"><input id="ledger-search" maxLength={100} value={query} onChange={event => setQuery(event.target.value)} /><Button variant="outline" type="submit">Tìm</Button></div>
            {tab === 'ledger' ? <><Select label="Loại giao dịch" value={type} options={ledgerTypes} onChange={value => { setType(value); setPage(1) }} /><Select label="Ví" value={bucket} options={ [['all', 'Tất cả'], ['available', 'Khả dụng'], ['pending', 'Chờ duyệt']] } onChange={value => { setBucket(value); setPage(1) }} /></> : <Select label="Trạng thái lệnh rút" value={status} options={withdrawalStatuses} onChange={value => { setStatus(value); setPage(1) }} />}
            <Select label="Thời gian" value={range} options={dateRangeOptions} onChange={value => { setRange(value); setPage(1) }} />
            {range === 'custom' && <CustomDateFields from={from} to={to} onFrom={value => { setFrom(value); setPage(1) }} onTo={value => { setTo(value); setPage(1) }} />}
        </form>
        {!history.data ? <Loading error={history.error} retry={history.retry} /> : <><p className="mini-muted" role="status">{history.data.total} kết quả</p>{history.data.items.length === 0 ? <Empty title="Chưa có giao dịch phù hợp" text="Lịch sử được cập nhật từ cùng sổ ví với website." /> : history.data.items.map(item => <button type="button" className="mini-card finance-list-item" key={item.id} onClick={() => onDetail({ kind: 'code' in item ? 'withdrawal' : 'transaction', id: item.id })}><div><h2>{'code' in item ? item.code : item.label}</h2><p>{'code' in item ? item.label : item.is_transfer ? 'Chờ duyệt → Khả dụng' : item.bucket === 'available' ? 'Khả dụng' : 'Chờ duyệt'} · {formatVnDateTime(item.created_at)}</p>{'reference' in item && item.reference && <p>{item.reference}</p>}</div><div className="finance-list-value"><strong>{'code' in item ? formatVnd(item.amount) : formatSignedVnd(item.amount)}</strong><ChevronRight size={16} aria-hidden="true" /></div></button>)}<Pagination data={history.data} setPage={setPage} /></>}
    </section>
}

export function FinanceDetailPanel({ api, detail, revision, onBack }: { api: Api; detail: FinanceDetail; revision: number; onBack: () => void }) {
    const path = detail.kind === 'order' ? '/orders/detail?' + new URLSearchParams({ order_id: detail.code }) : (detail.kind === 'transaction' ? '/ledger/' : '/withdrawals/') + detail.id
    const { data, error, retry } = useFinance<DetailData>(api, path, revision)
    return <section className="finance-panel" aria-label="Chi tiết tài chính">
        <Button type="button" variant="ghost" onClick={onBack}><ArrowLeft size={18} aria-hidden="true" /> Quay lại danh sách</Button>
        {!data ? <Loading error={error} retry={retry} /> : 'order_id' in data ? <>
            <section className="mini-card"><h2>Đơn #{data.order_id}</h2><p>{data.items.length} sản phẩm · Đối soát {formatVnDateTime(data.last_reconciled_at)}</p></section>
            {data.items.map(item => <section className="mini-card" key={item.id}><h2>{item.name}</h2><p>{item.status_label}</p><Rows rows={ [['Giá trị sản phẩm', formatVnd(item.order_amount)], ['Tiền hoàn hiện tại', formatVnd(item.cashback)], ['Còn chờ', formatVnd(item.remaining)], ['Đã cộng ròng theo bản ghi', formatVnd(item.unlocked)], ['Đặt hàng', formatVnDateTime(item.ordered_at)], ['Cộng ví', formatVnDateTime(item.unlocked_at)], ...(item.credited_total !== null ? [['Đã cộng theo sổ ví', formatVnd(item.credited_total)] as [string, string]] : []), ...(item.deducted_total !== null ? [['Thu hồi theo sổ ví', formatSignedVnd(-item.deducted_total)] as [string, string]] : [])] } /></section>)}
        </> : 'entries' in data ? <><section className="mini-card"><h2>{data.item.label}</h2><p>{formatVnDateTime(data.item.created_at)}{data.item.reference ? ' · ' + data.item.reference : ''}</p>{data.item.is_transfer && <p>Hai bút toán của cùng một lần chuyển từ chờ duyệt sang khả dụng, không phải hai khoản thu nhập.</p>}</section>{data.entries.map(entry => <section className="mini-card" key={entry.id}><h2>{entry.bucket === 'available' ? 'Ví khả dụng' : 'Ví chờ duyệt'} · {entry.wallet_member}</h2><Rows rows={ [['Số tiền', formatSignedVnd(entry.amount)], ['Số dư trước', formatVnd(entry.before)], ['Số dư sau', formatVnd(entry.after)]] } /></section>)}</> : <section className="mini-card"><h2>Lệnh {data.item.code}</h2><p>{data.item.label}</p><Rows rows={ [['Số tiền rút', formatVnd(data.item.amount)], ['Phí', formatVnd(data.item.fee)], ['Số tiền sau phí', formatVnd(data.item.net)], ['Ngân hàng', data.item.bank], ['Số tài khoản', data.item.number], ['Ngày tạo', formatVnDateTime(data.item.created_at)], ['Ngày xử lý', formatVnDateTime(data.item.processed_at)], ['Đã hoàn lại theo sổ ví', formatVnd(data.refund)]] } /></section>}
    </section>
}
