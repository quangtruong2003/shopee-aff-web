{{-- Native horizontal table; show the affordance only when there is an actual overflow. --}}
<div class="admin-table-pan" x-cloak x-show="wide" x-data="{
    wide: false, atStart: true, atEnd: false, frame: 0,
    init() {
        this.onScroll = () => this.update()
        this.onKey = (e) => {
            if (e.target !== this.region || (e.key !== 'Home' && e.key !== 'End')) return
            e.preventDefault()
            this.pan(e.key === 'End')
        }
        this.resize = new ResizeObserver(() => this.update())
        this.changes = new MutationObserver(() => {
            if (this.frame) return
            this.frame = requestAnimationFrame(() => { this.frame = 0; this.bind() })
        })
        const root = this.$el.closest('.fi-ta-main')
        if (root) this.changes.observe(root, { childList: true, subtree: true })
        this.$nextTick(() => this.bind())
    },
    bind() {
        const region = this.$el.closest('.fi-ta-main')?.querySelector('.fi-ta-content-ctn')
        const table = region?.querySelector('table')
        if (region !== this.region || table !== this.table) {
            this.release()
            this.region = region
            this.table = table
            if (region && table) {
                this.resize.observe(region); this.resize.observe(table)
                region.addEventListener('scroll', this.onScroll, { passive: true })
                region.addEventListener('keydown', this.onKey)
            }
        }
        this.update()
    },
    update() {
        const r = this.region
        this.wide = Boolean(r && this.table && r.clientWidth && r.scrollWidth > r.clientWidth + 2)
        this.atStart = !r || r.scrollLeft <= 1
        this.atEnd = !r || r.scrollLeft >= r.scrollWidth - r.clientWidth - 1
        if (this.wide && !r.hasAttribute('tabindex')) {
            r.setAttribute('tabindex', '0')
            r.setAttribute('role', 'region')
            r.setAttribute('aria-label', 'Bảng cuộn ngang. Dùng phím mũi tên, Home hoặc End để xem các cột.')
            r.dataset.adminPan = 'true'
        } else if (!this.wide) this.releaseLabel()
    },
    pan(end) { if (this.region) this.region.scrollLeft = end ? this.region.scrollWidth : 0 },
    releaseLabel() {
        if (!this.region?.dataset.adminPan) return
        for (const name of ['tabindex', 'role', 'aria-label', 'data-admin-pan']) this.region.removeAttribute(name)
    },
    release() {
        this.releaseLabel()
        this.resize?.disconnect()
        this.region?.removeEventListener('scroll', this.onScroll)
        this.region?.removeEventListener('keydown', this.onKey)
    },
    destroy() { this.changes?.disconnect(); cancelAnimationFrame(this.frame); this.release() }
}">
    <span>Còn cột ngoài khung nhìn</span>
    <button type="button" x-on:click="pan(false)" x-bind:disabled="atStart">← Cột đầu</button>
    <button type="button" x-on:click="pan(true)" x-bind:disabled="atEnd">Cột cuối / thao tác →</button>
</div>
