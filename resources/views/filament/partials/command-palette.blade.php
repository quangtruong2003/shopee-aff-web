@if (filament()->auth()->check())
    @php
        $commands = [];
        foreach (filament()->getNavigation() as $group) {
            foreach ($group->getItems() as $item) {
                foreach ([$item, ...$item->getChildItems()] as $entry) {
                    if ($entry->getUrl()) {
                        $commands[] = ['label' => (string) $entry->getLabel(), 'group' => (string) ($group->getLabel() ?? 'Tổng quan'), 'url' => $entry->getUrl()];
                    }
                }
            }
        }
    @endphp
    <div class="admin-command" x-data="{
        entries: @js($commands), query: '', selected: 0, recent: [],
        normalize(value) { return value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd') },
        get results() {
            const words = this.normalize(this.query).trim().split(/\s+/).filter(Boolean)
            if (!words.length) {
                return [...this.entries].sort((a, b) => {
                    const rank = url => this.recent.includes(url) ? this.recent.indexOf(url) : 999
                    return rank(a.url) - rank(b.url)
                })
            }
            return this.entries.filter(entry => words.every(word => this.normalize(entry.label + ' ' + entry.group + ' ' + entry.url).includes(word)))
        },
        open() {
            if (this.$refs.dialog.open) return
            this.query = ''; this.selected = 0
            try { const stored = JSON.parse(sessionStorage.getItem('admin-command-recent') || '[]'); this.recent = Array.isArray(stored) ? stored : [] } catch { this.recent = [] }
            this.$refs.dialog.showModal()
            this.$nextTick(() => this.$refs.search.focus())
        },
        close() { if (this.$refs.dialog.open) this.$refs.dialog.close() },
        move(step) {
            const count = this.results.length
            if (!count) return
            this.selected = (this.selected + step + count) % count
            this.$nextTick(() => this.$refs.list.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }))
        },
        visit(entry) {
            if (!entry) return
            try { sessionStorage.setItem('admin-command-recent', JSON.stringify([entry.url, ...this.recent.filter(url => url !== entry.url)].slice(0, 5))) } catch {}
            this.close()
            window.location.assign(entry.url)
        }
    }" x-on:keydown.window="if (($event.ctrlKey || $event.metaKey) && $event.key.toLowerCase() === 'k') { $event.preventDefault(); open() }">
        <button type="button" class="admin-command-trigger" x-on:click="open()" aria-label="Tìm kiếm nhanh" aria-haspopup="dialog">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-command-icon" />
            <span>Tìm kiếm nhanh</span><kbd>Ctrl K</kbd>
        </button>
        <dialog x-ref="dialog" class="admin-command-dialog" aria-label="Tìm kiếm nhanh trong quản trị" x-on:click.self="close()" x-on:close="$root.querySelector('.admin-command-trigger').focus()">
            <div class="admin-command-content">
                <div class="admin-command-search">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="admin-command-icon" />
                    <input x-ref="search" x-model="query" x-on:input="selected = 0" x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)" x-on:keydown.enter.prevent="visit(results[selected])" role="combobox" aria-autocomplete="list" aria-controls="admin-command-results" aria-expanded="true" x-bind:aria-activedescendant="results.length ? 'admin-command-result-' + selected : null" placeholder="Tìm trang, chức năng, cài đặt..." aria-label="Tìm trang, chức năng, cài đặt" autocomplete="off">
                    <button type="button" x-on:click="close()" aria-label="Đóng tìm kiếm"><kbd>Esc</kbd></button>
                </div>
                <div class="admin-command-list" x-ref="list" id="admin-command-results" role="listbox" aria-label="Kết quả tìm kiếm">
                    <div class="admin-command-caption" role="presentation" x-text="query.trim() ? 'Kết quả tìm kiếm' : 'Trang và chức năng'"></div>
                    <template x-for="(entry, index) in results" :key="entry.url">
                        <div class="admin-command-result" role="option" x-bind:id="'admin-command-result-' + index" x-bind:aria-selected="index === selected" x-on:mousemove="selected = index" x-on:click="visit(entry)">
                            <span x-text="entry.label"></span>
                            <small x-text="entry.group"></small>
                            <span aria-hidden="true">↵</span>
                        </div>
                    </template>
                    <p class="admin-command-caption" role="status" x-show="!results.length">Không tìm thấy chức năng phù hợp.</p>
                </div>
                <div class="admin-command-footer"><kbd>↑</kbd><kbd>↓</kbd> Di chuyển <kbd>Enter</kbd> Mở trang <kbd>Esc</kbd> Đóng</div>
            </div>
        </dialog>
    </div>
@endif
