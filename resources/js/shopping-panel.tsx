import { useEffect, useRef, useState, type MutableRefObject } from 'react'
import { Copy, ExternalLink, Heart, Link2, Search, TrendingDown, X } from 'lucide-react'
import { Button } from './ui/button'
import { formatVnDate, formatVnDateTime, formatVnd } from './lib/vn-format'

type Product = { id?: number; input: string; item_id: string; product_name: string; product_image?: string | null; product_price_vnd?: number | null; product_rating?: number | null; product_sales?: number | null; estimated_cashback_vnd?: number | null; affiliate_link?: string; source?: string; created_at?: string; data_warning?: string | null; metadata_source?: string; price_alert_enabled?: boolean; country?: string }
type Voucher = { id: string; title: string; description: string; code: string; status: string; stale: boolean; ends_at?: number | null }
type PricePoint = { date: string; price_vnd: number }
type Feed<T> = { items: T[]; has_more: boolean; stale?: boolean; available?: boolean; price_alert_delivery_enabled?: boolean }
type Api = <T>(path: string, options?: RequestInit) => Promise<T>
type Mode = 'convert' | 'deals' | 'vouchers' | 'favorites' | 'history'
type BatchItem = { input: string; status: 'waiting' | 'loading' | 'success' | 'error'; result?: Product; error?: string }

const tabs: { key: Mode; label: string }[] = [
    { key: 'convert', label: 'Đổi link' },
    { key: 'deals', label: 'Săn deal' },
    { key: 'vouchers', label: 'Voucher' },
    { key: 'favorites', label: 'Yêu thích' },
    { key: 'history', label: 'Lịch sử' },
]
const message = (error: unknown) => error instanceof Error ? error.message : 'Không thể tải dữ liệu. Vui lòng thử lại.'

export function ShoppingPanel({
    api,
    initialMode = 'convert',
    bulkEnabled,
    openLink,
    onDetailOpenChange,
    closeDetailRef,
}: {
    api: Api
    initialMode?: Mode
    bulkEnabled: boolean
    openLink: (url: string) => void
    onDetailOpenChange?: (open: boolean) => void
    closeDetailRef?: MutableRefObject<(() => void) | null>
}) {
    const [mode, setMode] = useState<Mode>(initialMode)
    const [input, setInput] = useState('')
    const [bulk, setBulk] = useState(false)
    const [batch, setBatch] = useState<BatchItem[]>([])
    const [busy, setBusy] = useState(false)
    const [query, setQuery] = useState('')
    const [search, setSearch] = useState('')
    const [source, setSource] = useState('')
    const [from, setFrom] = useState('')
    const [to, setTo] = useState('')
    const [page, setPage] = useState(1)
    const [feed, setFeed] = useState<Feed<Product | Voucher> | null>(null)
    const [loading, setLoading] = useState(false)
    const [error, setError] = useState('')
    const [notice, setNotice] = useState('')
    const [revision, setRevision] = useState(0)
    const [detail, setDetail] = useState<{ product: Product; kind: 'price' | 'vouchers' } | null>(null)
    const [points, setPoints] = useState<PricePoint[] | null>(null)
    const [offers, setOffers] = useState<Voucher[] | null>(null)
    const [detailError, setDetailError] = useState('')
    const [days, setDays] = useState(90)
    const convertAbortRef = useRef<AbortController | null>(null)
    const detailHeadingRef = useRef<HTMLHeadingElement | null>(null)
    const detailSectionRef = useRef<HTMLElement | null>(null)

    useEffect(() => {
        onDetailOpenChange?.(detail !== null)
    }, [detail, onDetailOpenChange])

    useEffect(() => {
        if (!closeDetailRef) return
        closeDetailRef.current = () => setDetail(null)
        return () => { closeDetailRef.current = null }
    }, [closeDetailRef])

    useEffect(() => {
        if (!detail) return
        detailSectionRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })
        detailHeadingRef.current?.focus({ preventScroll: true })
    }, [detail])

    useEffect(() => {
        return () => { convertAbortRef.current?.abort() }
    }, [])

    useEffect(() => {
        if (mode === 'convert') return
        let active = true
        const controller = new AbortController()
        const params = new URLSearchParams({ page: String(page), q: search })
        if (mode === 'history') {
            if (source) params.set('source', source)
            if (from) params.set('from', from)
            if (to) params.set('to', to)
        }
        setLoading(true); setError(''); setFeed(null)
        api<Feed<Product | Voucher>>('/' + mode + '?' + params, { signal: controller.signal }).then(result => {
            if (active) setFeed(result)
        }).catch(err => {
            if (active && !(err instanceof DOMException && err.name === 'AbortError')) setError(message(err))
        }).finally(() => { if (active) setLoading(false) })
        return () => { active = false; controller.abort() }
    }, [api, mode, search, source, from, to, page, revision])

    useEffect(() => {
        if (!detail) return
        let active = true
        const controller = new AbortController()
        setPoints(null); setOffers(null); setDetailError('')
        if (detail.kind === 'price') {
            api<{ points: PricePoint[] }>('/price/' + detail.product.item_id + '?days=' + days, { signal: controller.signal })
                .then(result => { if (active) setPoints(result.points) })
                .catch(err => { if (active && !(err instanceof DOMException && err.name === 'AbortError')) setDetailError(message(err)) })
        } else {
            api<Feed<Voucher>>('/vouchers', { signal: controller.signal })
                .then(result => { if (active) setOffers(result.items) })
                .catch(err => { if (active && !(err instanceof DOMException && err.name === 'AbortError')) setDetailError(message(err)) })
        }
        return () => { active = false; controller.abort() }
    }, [api, detail, days])

    const changeMode = (next: Mode) => {
        setMode(next); setQuery(''); setSearch(''); setPage(1); setError(''); setNotice(''); setDetail(null); setFeed(null)
    }

    const cancelConvert = () => {
        convertAbortRef.current?.abort()
        convertAbortRef.current = null
        setBatch(previous => previous.map(item => item.status === 'loading' || item.status === 'waiting' ? { ...item, status: 'error', error: 'Đã hủy theo yêu cầu.' } : item))
        setBusy(false)
        setNotice('Đã hủy quá trình đổi link.')
    }

    const convert = async (inputs: string[], retry = false, forceSingle = false, retryIndex?: number) => {
        if (busy) return
        if (!inputs.length || inputs.length > 10 || inputs.some(value => !value || value.length > 2048)) {
            setError('Nhập từ 1 đến 10 link, tối đa 2048 ký tự mỗi dòng.')
            return
        }
        setBusy(true); setError(''); setNotice('')
        const isBulk = !forceSingle && (bulk || inputs.length > 1 || (retry && batch.length > 1))
        const initial: BatchItem[] = retry
            ? batch.map((item, index) => item.status === 'error' && (retryIndex === undefined || retryIndex === index) ? { input: item.input, status: 'waiting' } : item)
            : inputs.map(value => ({ input: value, status: 'waiting' }))
        const targetIndexes = initial.map((item, index) => item.status === 'waiting' ? index : -1).filter(index => index >= 0)
        setBatch(initial.map((item, index) => targetIndexes.includes(index) ? { ...item, status: 'loading' } : item))

        const controller = new AbortController()
        convertAbortRef.current = controller
        try {
            if (isBulk) {
                const payloadInputs = targetIndexes.map(index => initial[index].input)
                const response = await api<{ items: { ok: boolean; result?: Product; error?: string }[] }>('/bulk', {
                    method: 'POST',
                    body: JSON.stringify({ inputs: payloadInputs }),
                    signal: controller.signal,
                })
                setBatch(previous => {
                    const next = [...previous]
                    targetIndexes.forEach((batchIdx, pos) => {
                        const row = response.items[pos]
                        if (row?.ok && row.result) {
                            next[batchIdx] = { input: next[batchIdx].input, status: 'success', result: row.result }
                        } else {
                            next[batchIdx] = { input: next[batchIdx].input, status: 'error', error: row?.error || 'Không đổi được link.' }
                        }
                    })
                    return next
                })
            } else {
                const targetIdx = targetIndexes[0] ?? 0
                const result = await api<Product>('/convert', {
                    method: 'POST',
                    body: JSON.stringify({ input: initial[targetIdx].input }),
                    signal: controller.signal,
                })
                setBatch(previous => previous.map((item, idx) => idx === targetIdx ? { ...item, status: 'success', result } : item))
            }
        } catch (err) {
            if (!(err instanceof DOMException && err.name === 'AbortError')) {
                const errText = message(err)
                setBatch(previous => previous.map((item, idx) => targetIndexes.includes(idx) ? { ...item, status: 'error', error: errText } : item))
            }
        } finally {
            if (convertAbortRef.current === controller) convertAbortRef.current = null
            setBusy(false)
        }
    }

    const copy = async (value: string) => {
        try { await navigator.clipboard.writeText(value); setNotice('Đã sao chép.') }
        catch { setNotice('Không thể sao chép tự động. Hãy chọn và sao chép nội dung hiển thị.') }
    }
    const favorite = async (product: Product, remove = false) => {
        if (!product.id || busy) return
        setBusy(true); setNotice('')
        try {
            await api('/favorites/' + product.id, { method: remove ? 'DELETE' : 'PUT' })
            setNotice(remove ? 'Đã bỏ yêu thích.' : 'Đã lưu sản phẩm yêu thích.')
            if (remove) setRevision(value => value + 1)
        } catch (err) { setNotice(message(err)) } finally { setBusy(false) }
    }
    const toggleAlert = async (product: Product, enabled: boolean) => {
        if (!product.id || busy) return
        setBusy(true); setNotice('')
        try {
            await api('/favorites/' + product.id + '/price-alert', { method: 'PUT', body: JSON.stringify({ enabled }) })
            setFeed(previous => previous ? { ...previous, items: previous.items.map(item => 'item_id' in item && item.id === product.id ? { ...item, price_alert_enabled: enabled } : item) } : previous)
            setNotice(enabled ? 'Đã lưu tùy chọn báo giảm giá.' : 'Đã tắt báo giảm giá.')
        } catch (err) { setNotice(message(err)) } finally { setBusy(false) }
    }

    const card = (product: Product) => <article className="mini-card shopping-product" key={product.id ?? product.item_id}>
        <div className="shopping-product-info">
            <div className="shopping-thumb">{product.product_image ? <img src={product.product_image} alt="" loading="lazy" onError={event => { event.currentTarget.hidden = true }} /> : <Link2 size={24} aria-hidden="true" />}</div>
            <div>
                <h2>{product.product_name}</h2>
                <p>{product.product_price_vnd != null ? formatVnd(product.product_price_vnd) : 'Chưa có giá'}</p>
                {product.estimated_cashback_vnd != null && <p className="shopping-cashback">Hoàn dự kiến {formatVnd(product.estimated_cashback_vnd)}</p>}
                {product.product_rating != null && <p>Đánh giá {product.product_rating}/5{product.product_sales != null ? ' · Đã bán ' + product.product_sales.toLocaleString('vi-VN') : ''}</p>}
                {product.created_at && <p>{product.source === 'tg' ? 'Telegram' : 'Web'} · {formatVnDateTime(product.created_at)}</p>}
            </div>
        </div>
        {product.data_warning && <p>{product.data_warning}</p>}
        {product.affiliate_link ? <>
            <Button type="button" onClick={() => openLink(product.affiliate_link!)}>Mở Shopee mua ngay <ExternalLink size={16} aria-hidden="true" /></Button>
            <div className="shopping-actions">
                <Button type="button" variant="outline" onClick={() => copy(product.affiliate_link!)}><Copy size={16} aria-hidden="true" /> Sao chép</Button>
                <Button type="button" variant="outline" disabled={busy} onClick={() => favorite(product, mode === 'favorites')}><Heart size={16} aria-hidden="true" /> {mode === 'favorites' ? 'Bỏ lưu' : 'Yêu thích'}</Button>
            </div>
            <details><summary>Hiện link hoàn tiền</summary><textarea readOnly value={product.affiliate_link} rows={2} aria-label="Link hoàn tiền" /></details>
            <p>Hoàn tiền phụ thuộc đơn hàng đủ điều kiện và kết quả đối soát.</p>
        </> : <Button type="button" disabled={busy} onClick={() => { changeMode('convert'); setBulk(false); setInput(product.input); void convert([product.input], false, true) }}>Tạo link hoàn tiền</Button>}
        <div className="shopping-actions">
            <Button type="button" variant="outline" onClick={() => { setDays(90); setDetail({ product, kind: 'price' }) }}><TrendingDown size={16} aria-hidden="true" /> Lịch sử giá</Button>
            <Button type="button" variant="outline" onClick={() => setDetail({ product, kind: 'vouchers' })}>Xem voucher</Button>
        </div>
        {mode === 'favorites' && <>
            <Button type="button" variant="ghost" disabled={busy} onClick={() => { changeMode('convert'); setInput(product.input); setBulk(false); void convert([product.input], false, true) }}>Tạo link mới</Button>
            {product.country === 'vn' && <>
                <label className="mini-checkbox"><input type="checkbox" checked={!!product.price_alert_enabled} disabled={busy} onChange={event => void toggleAlert(product, event.target.checked)} /> Báo qua Telegram khi giá giảm</label>
                {feed?.price_alert_delivery_enabled === false && <p>Tùy chọn được lưu; dịch vụ gửi báo giá đang tạm tắt.</p>}
            </>}
        </>}
    </article>

    const voucherCard = (voucher: Voucher) => <article className="mini-card" key={voucher.id}>
        <h2>{voucher.title}</h2>
        <p>{voucher.description}</p>
        <p>{voucher.stale ? 'Dữ liệu lưu gần đây · cần kiểm tra lại' : voucher.status === 'active' ? 'Trong thời gian công bố' : voucher.status === 'upcoming' ? 'Sắp bắt đầu' : 'Chưa xác minh hiệu lực'}</p>
        {voucher.ends_at != null && <p>Hạn công bố: {formatVnDateTime(voucher.ends_at)}</p>}
        {voucher.code && <div className="shopping-actions"><code>{voucher.code}</code><Button type="button" variant="outline" onClick={() => copy(voucher.code)}><Copy size={16} aria-hidden="true" /> Sao chép</Button></div>}
        <p>Kiểm tra điều kiện và khả năng áp dụng trong Shopee.</p>
    </article>

    const chart = points && points.length > 0 ? (() => {
        const values = points.map(point => point.price_vnd)
        const min = Math.min(...values)
        const max = Math.max(...values)
        const flat = max === min
        const coords = values.map((value, i) => {
            const x = values.length === 1 ? 160 : (i / (values.length - 1)) * 280 + 20
            const y = flat ? 62 : 108 - ((value - min) / (max - min)) * 84
            return { x: Number(x.toFixed(1)), y: Number(y.toFixed(1)), value, date: points[i].date }
        })
        const polyPoints = coords.map(pt => `${pt.x},${pt.y}`).join(' ')
        const label = values.length === 1
            ? `Biểu đồ biến động giá: 1 mốc ghi nhận ${formatVnd(min)} ngày ${formatVnDate(points[0].date)}`
            : `Biểu đồ biến động giá: ${points.length} mốc, thấp nhất ${formatVnd(min)}, cao nhất ${formatVnd(max)}`
        return <>
            <p>Thấp nhất {formatVnd(min)} · Cao nhất {formatVnd(max)}{points.length === 1 ? ' · Mới có 1 mốc ghi nhận' : ''}</p>
            <svg viewBox="0 0 320 130" role="img" aria-label={label}>
                <line x1="20" y1="24" x2="300" y2="24" stroke="var(--border)" strokeDasharray="3 3" strokeWidth="1" />
                <line x1="20" y1="66" x2="300" y2="66" stroke="var(--border)" strokeDasharray="3 3" strokeWidth="1" />
                <line x1="20" y1="108" x2="300" y2="108" stroke="var(--border)" strokeWidth="1" />
                {coords.length >= 2 && <polyline points={polyPoints} stroke="currentColor" strokeWidth="2.2" fill="none" strokeLinejoin="round" strokeLinecap="round" />}
                {coords.map((pt, index) => <circle key={index} cx={pt.x} cy={pt.y} r={coords.length === 1 ? 5.5 : 3.5} fill="currentColor" />)}
            </svg>
            <p>Giá gần nhất: {formatVnd(values[values.length - 1])} · {formatVnDate(points[points.length - 1].date)}</p>
            <details><summary>Các mốc giá ({points.length})</summary>{points.slice().reverse().map((point, index) => <p key={index}>{formatVnDate(point.date)} · {formatVnd(point.price_vnd)}</p>)}</details>
        </>
    })() : null

    return <section className="shopping-panel">
        <div className="shopping-tabs" aria-label="Chức năng mua sắm">
            {tabs.map(tab => <Button key={tab.key} type="button" variant={mode === tab.key ? 'default' : 'ghost'} disabled={busy} aria-pressed={mode === tab.key} onClick={() => changeMode(tab.key)}>{tab.label}</Button>)}
        </div>
        {notice && <p role="status" className="mini-card">{notice}</p>}
        {detail && <section ref={detailSectionRef} className="mini-card shopping-detail" aria-label={detail.kind === 'price' ? 'Chi tiết lịch sử giá' : 'Voucher tham khảo'}>
            <div className="shopping-actions">
                <h2 ref={detailHeadingRef} tabIndex={-1}>{detail.kind === 'price' ? 'Lịch sử giá' : 'Voucher tham khảo'}</h2>
                <Button type="button" variant="ghost" onClick={() => setDetail(null)}><X size={16} aria-hidden="true" /> Đóng</Button>
            </div>
            <p>{detail.product.product_name}</p>
            {detail.kind === 'price' ? <>
                <label>Khoảng thời gian <select value={days} onChange={event => setDays(Number(event.target.value))}>{[30, 90, 180, 365].map(day => <option key={day} value={day}>{day} ngày</option>)}</select></label>
                {chart}
                {points?.length === 0 && <p>Chưa có lịch sử giá.</p>}
                {points === null && !detailError && <p role="status">Đang tải lịch sử giá…</p>}
            </> : <>
                <p>Danh sách ưu đãi chung; chưa xác minh áp dụng riêng cho sản phẩm này.</p>
                {offers?.map(voucherCard)}
                {offers?.length === 0 && <p>Chưa có voucher phù hợp để tham khảo.</p>}
                {offers === null && !detailError && <p role="status">Đang tải voucher…</p>}
            </>}
            {detailError && <p role="alert" className="mini-error">{detailError}</p>}
        </section>}
        {mode === 'convert' ? <>
            <form className="mini-card" noValidate onSubmit={event => {
                event.preventDefault()
                const lines = bulk ? input.split(/\r?\n/).map(value => value.trim()).filter(Boolean) : [input.trim()].filter(Boolean)
                if (!lines.length) { setError('Vui lòng dán ít nhất 1 link sản phẩm Shopee.'); return }
                void convert(lines)
            }}>
                <h2>Đổi link hoàn tiền</h2>
                {bulkEnabled && <label className="mini-checkbox"><input type="checkbox" checked={bulk} disabled={busy} onChange={event => setBulk(event.target.checked)} /> Đổi nhiều link (tối đa 10)</label>}
                <label htmlFor="shopping-input">{bulk ? 'Mỗi link trên một dòng' : 'Dán link hoặc nội dung chia sẻ Shopee'}</label>
                <textarea id="shopping-input" value={input} rows={bulk ? 5 : 3} maxLength={bulk ? 20500 : 2048} disabled={busy} onChange={event => { setInput(event.target.value); if (error) setError('') }} required placeholder="https://shopee.vn/..." />
                <div className="shopping-actions">
                    <Button type="submit" disabled={busy}>{busy ? 'Đang đổi link…' : 'Tạo link hoàn tiền'}</Button>
                    {busy && <Button type="button" variant="outline" onClick={cancelConvert}>Hủy</Button>}
                </div>
            </form>
            {batch.length > 0 && <>
                <p role="status">Đã xử lý {batch.filter(item => item.status === 'success' || item.status === 'error').length}/{batch.length} link</p>
                {batch.map((item, i) => <div key={i}>
                    {item.result ? card(item.result) : <section className="mini-card">
                        <h2>Link {i + 1}</h2>
                        <p>{item.status === 'error' ? item.error : item.status === 'loading' ? 'Đang xử lý…' : 'Đang chờ'}</p>
                        {item.status === 'error' && <Button type="button" variant="outline" disabled={busy} onClick={() => void convert([item.input], true, false, i)}>Thử lại link này</Button>}
                    </section>}
                </div>)}
                {!busy && batch.some(item => item.status === 'error') && <Button type="button" variant="outline" onClick={() => void convert(batch.filter(item => item.status === 'error').map(item => item.input), true)}>Thử lại link lỗi</Button>}
            </>}
        </> : <>
            {mode !== 'favorites' && <form className="mini-card" onSubmit={event => { event.preventDefault(); setPage(1); setSearch(query); setRevision(value => value + 1) }}>
                <label htmlFor="shopping-search">Tìm {mode === 'history' ? 'tên hoặc mã sản phẩm' : mode === 'deals' ? 'sản phẩm' : 'mã voucher'}</label>
                <div className="shopping-search"><input id="shopping-search" value={query} maxLength={120} onChange={event => setQuery(event.target.value)} /><Button type="submit" variant="outline"><Search size={16} aria-hidden="true" /> Tìm</Button></div>
                {mode === 'history' && <>
                    <label>Nguồn <select value={source} onChange={event => { setSource(event.target.value); setPage(1) }}><option value="">Tất cả</option><option value="web">Web</option><option value="tg">Telegram</option></select></label>
                    <div className="finance-date-fields">
                        <label>Từ ngày<input type="date" value={from} onChange={event => { setFrom(event.target.value); setPage(1) }} /></label>
                        <label>Đến ngày<input type="date" value={to} onChange={event => { setTo(event.target.value); setPage(1) }} /></label>
                    </div>
                </>}
            </form>}
            {loading && <section className="mini-card" role="status">Đang tải dữ liệu…</section>}
            {feed?.stale && <p className="mini-muted">Dữ liệu lưu gần đây; giá và ưu đãi có thể đã thay đổi.</p>}
            {feed && feed.items.length === 0 && <section className="mini-card"><h2>{feed.available === false ? 'Chưa có nguồn voucher' : 'Chưa có dữ liệu'}</h2><p>{mode === 'favorites' ? 'Lưu sản phẩm từ kết quả đổi link hoặc lịch sử.' : 'Thử tìm từ khóa khác hoặc quay lại sau.'}</p></section>}
            {feed?.items.map(item => 'title' in item ? voucherCard(item) : card(item))}
            {!loading && feed && (page > 1 || feed.has_more) && <div className="finance-pagination">
                <Button type="button" variant="outline" disabled={page <= 1 || loading} onClick={() => setPage(value => value - 1)}>Trang trước</Button>
                <span>Trang {page}</span>
                <Button type="button" variant="outline" disabled={!feed.has_more || loading} onClick={() => setPage(value => value + 1)}>Trang sau</Button>
            </div>}
        </>}
        {error && <section className="mini-error" role="alert"><span>{error}</span>{mode !== 'convert' && <Button type="button" variant="ghost" onClick={() => setRevision(value => value + 1)}>Thử lại</Button>}</section>}
    </section>
}
