@if (filament()->auth()->check())
    @php
        $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();

        // A cache capability optimizes presentation only. Authentication and
        // all page authorization above and below this hook remain unchanged.
        $skeletonVersion = hash('sha256', implode(':', [
            hash_file('sha256', resource_path('views/filament/partials/admin-skeleton.blade.php')),
            hash_file('sha256', app_path('Filament/Support/AdminLoadingRegion.php')),
            hash_file('sha256', app_path('Filament/Support/AdminLoadingRegionRegistry.php')),
            \Illuminate\Support\Facades\Vite::manifestHash() ?? 'hot',
        ]));
        $skeletonCapability = (string) request()->header('X-Admin-Skeleton-Capability', '');
        $reuseSkeleton = request()->isMethod('GET')
            && request()->header('X-Livewire-Navigate') === '1'
            && preg_match('/\A([a-f0-9]{64}):([a-f0-9]{32})\z/', $skeletonCapability, $capabilityParts) === 1
            && hash_equals($skeletonVersion, $capabilityParts[1]);
        $skeletonInstance = $reuseSkeleton ? $capabilityParts[2] : bin2hex(random_bytes(16));
        $loadingRegionRegistry = \App\Filament\Support\AdminLoadingRegionRegistry::encoded();
    @endphp

    <template id="admin-loading-region-registry">{!! json_encode($loadingRegionRegistry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) !!}</template>

    {{-- Only neutral navigation feedback and recovery are persisted by version. --}}
    <template id="admin-spa-skeleton-templates" data-admin-skeleton-version="{{ $skeletonVersion }}" data-admin-skeleton-instance="{{ $skeletonInstance }}" data-admin-native-sort-label="{{ __('filament-tables::table.sorting.fields.column.label') }}" x-persist="admin-skeleton-{{ $skeletonInstance }}">
        @unless ($reuseSkeleton)
        {{-- A single live status in the actual content landmark. --}}
        <div data-archetype="status" class="admin-skel-status fi-sr-only" role="status" aria-live="polite" aria-atomic="true">Đang tải nội dung trang…</div>

        <div data-archetype="error" class="admin-skel-recovery" role="alert" tabindex="-1">
            <span class="admin-skel-recovery__badge" data-admin-skel-error-badge>Kết nối bị gián đoạn</span>
            <h2 class="admin-skel-recovery__title" data-admin-skel-error-title>Không thể tải trang</h2>
            <p class="admin-skel-recovery__body" data-admin-skel-error-detail>
                Trang quản trị phản hồi quá lâu hoặc kết nối mạng tạm thời gián đoạn. Vui lòng thử lại hoặc tải lại toàn bộ trang.
            </p>
            <div class="admin-skel-recovery__actions">
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-retry>
                    Thử lại
                </button>
                <button type="button" class="admin-skel-recovery__btn admin-skel-recovery__btn--primary" data-admin-skel-login hidden>
                    Đăng nhập lại
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-reload>
                    Tải lại trang
                </button>
                <button type="button" class="admin-skel-recovery__btn" data-admin-skel-dismiss>
                    Đóng
                </button>
            </div>
        </div>
        @endunless
    </template>

    @unless ($reuseSkeleton)
    <script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        (() => {
            const initialTemplate = document.getElementById('admin-spa-skeleton-templates');
            const controllerVersion = initialTemplate?.dataset.adminSkeletonVersion;
            const expectedArchetypes = initialTemplate?.content?.children.length || 0;
            const reloadForNewController = () => {
                if (!window.__shopeeAdminSkeletonReloading) {
                    window.__shopeeAdminSkeletonReloading = true;
                    window.location.reload();
                }
            };
            if (window.__shopeeAdminSkeletonBound) {
                // A running controller belongs to one build. Refresh a full
                // document rather than mixing new markup with old listeners.
                if (controllerVersion && window.__shopeeAdminSkeleton?.version !== controllerVersion) {
                    // Wait for the native swap to finish loading page modules before reloading.
                    document.addEventListener('livewire:navigated', reloadForNewController, { once: true });
                    return;
                }
                window.__shopeeAdminSkeleton?.attachTables?.();
                return;
            }
            window.__shopeeAdminSkeletonBound = true;

            const DELAY_MS = 150;
            const TABLE_DELAY_MS = 150;
            const LONG_LOAD_MS = 5000;
            const TIMEOUT_MS = 15000;
            const PORTAL_ID = 'admin-navigation-status';
            const SETTINGS_PANE_LOADING_SLOT = '[data-admin-settings-pane-loading-slot]';

            const makeAbortError = (message = 'Admin SPA navigation aborted') => {
                try {
                    return new DOMException(message, 'AbortError');
                } catch {
                    const err = new Error(message);
                    err.name = 'AbortError';
                    return err;
                }
            };

            const isAbortError = (error) => Boolean(error && error.name === 'AbortError');

            const normalizePath = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const clean = parsed.pathname.replace(/\/+$/, '');
                    return clean === '' ? '/' : clean;
                } catch {
                    return '/admin';
                }
            };

            const normalizeUri = (rawUrl) => {
                try {
                    const parsed = new URL(rawUrl, window.location.origin);
                    const cleanPath = parsed.pathname.replace(/\/+$/, '') || '/';
                    return cleanPath + parsed.search;
                } catch {
                    return '/admin';
                }
            };

            const readLoadingRegion = (raw) => {
                if (typeof raw !== 'string' || raw.length > 32000 || !/^[A-Za-z0-9+/]+={0,2}$/.test(raw)) return null;
                let region;
                try {
                    region = JSON.parse(atob(raw));
                } catch {
                    return null;
                }
                if (region?.v !== 2) return null;
                if (region.kind === 'overview') {
                    const keys = ['v', 'kind', 'workRows', 'plots', 'serviceRows', 'balanceRows', 'quickLinks'];
                    return Object.keys(region).length === keys.length
                        && keys.every(key => Object.prototype.hasOwnProperty.call(region, key))
                        && Number.isInteger(region.workRows) && region.workRows >= 1 && region.workRows <= 10
                        && Number.isInteger(region.plots) && region.plots >= 1 && region.plots <= 4
                        && Number.isInteger(region.serviceRows) && region.serviceRows >= 1 && region.serviceRows <= 10
                        && Number.isInteger(region.balanceRows) && region.balanceRows >= 1 && region.balanceRows <= 6
                        && Number.isInteger(region.quickLinks) && region.quickLinks >= 1 && region.quickLinks <= 10
                        ? region : null;
                }
                const isLayoutText = (value, max = 70) => typeof value === 'string' && value.length >= 1
                    && Array.from(value).length <= max && !/[\u0000-\u001f\u007f<>]/u.test(value);
                const optionalLayoutText = (value, max) => value === null || isLayoutText(value, max);
                const validHelperLines = value => value === null || (value && typeof value === 'object'
                    && !Array.isArray(value) && Object.keys(value).length === 2
                    && [value.desktop, value.mobile].every(count => Number.isInteger(count) && count >= 1 && count <= 4));
                const validControlSlots = (slots, low = 0, high = 16) => Array.isArray(slots)
                    && slots.length >= low && slots.length <= high
                    && slots.every(width => ['short', 'medium', 'long', 'control', 'button'].includes(width));
                const tablePreferences = @js(\App\Filament\Support\AdminLoadingRegion::tablePreferenceColumns());
                if (region.kind === 'table') {
                    if (!Array.isArray(region.columns) || !region.columns.length || region.columns.length > 32
                        || !(region.preferencesKey === null || Object.prototype.hasOwnProperty.call(tablePreferences, region.preferencesKey))
                        || ![null, 'finance'].includes(region.densityFamily)
                        || !validControlSlots(region.tabs) || !validControlSlots(region.toolbar)
                        || !Array.isArray(region.tabLabels)
                        || (region.tabLabels.length !== 0 && region.tabLabels.length !== region.tabs.length)
                        || !region.tabLabels.every(label => isLayoutText(label))
                        || !Array.isArray(region.tabBadges)
                        || (region.tabBadges.length !== 0 && region.tabBadges.length !== region.tabs.length)
                        || !region.tabBadges.every(badge => typeof badge === 'boolean')
                        || typeof region.afterActions !== 'boolean'
                        || !region.columns.every(column => ['short', 'medium', 'long'].includes(column?.width)
                            && ['start', 'end'].includes(column?.align)
                            && (column.minRem === null || [6.5, 8.6, 9, 9.5, 10.2, 10.5].includes(column.minRem))
                            && optionalLayoutText(column.label, 96)
                            && typeof column.sortable === 'boolean'
                            && ['text', 'badge', 'copy', 'lines', 'icon', 'image', 'toggle'].includes(column.variant)
                            && (column.preferenceKey === null || (tablePreferences[region.preferencesKey] ?? []).includes(column.preferenceKey))
                            && typeof column.hiddenByDefault === 'boolean'
                            && (!column.hiddenByDefault || column.preferenceKey !== null))) return null;
                    return region;
                }
                if (region.kind === 'settings') {
                    if (typeof region.status !== 'boolean'
                        || (region.headerActionLabel !== null && !isLayoutText(region.headerActionLabel))
                        || !Array.isArray(region.sections) || !region.sections.length || region.sections.length > 16
                        || !region.sections.every(section => Number.isInteger(section?.columns)
                            && section.columns >= 1 && section.columns <= 4
                            && (section.collapsed === undefined || section.collapsed === true)
                            && optionalLayoutText(section.heading, 96)
                            && optionalLayoutText(section.description, 280)
                            && Array.isArray(section.fields)
                            && (section.collapsed ? section.fields.length === 0 : section.fields.length >= 1)
                            && section.fields.length <= 32 && section.fields.every(field =>
                                ['input', 'textarea', 'toggle', 'select', 'help', 'controls', 'repeater', 'fieldset'].includes(field?.kind)
                                && Number.isInteger(field.span) && field.span >= 1 && field.span <= section.columns
                                && optionalLayoutText(field.label, 96)
                                && validHelperLines(field.helperLines)
                                && (field.rows === null || (field.kind === 'textarea' && Number.isInteger(field.rows)
                                    && field.rows >= 1 && field.rows <= 24))
                                && (field.kind === 'fieldset'
                                    ? Number.isInteger(field.fieldsetColumns) && field.fieldsetColumns >= 1 && field.fieldsetColumns <= 7
                                        && Number.isInteger(field.fieldsetCount) && field.fieldsetCount >= 1 && field.fieldsetCount <= 12
                                        && (field.fieldsetDefaultColumns === undefined
                                            || (Number.isInteger(field.fieldsetDefaultColumns)
                                                && field.fieldsetDefaultColumns >= 1 && field.fieldsetDefaultColumns <= 7))
                                    : field.fieldsetColumns === undefined && field.fieldsetCount === undefined
                                        && field.fieldsetDefaultColumns === undefined)
                                && (field.kind === 'controls' ? field.label === null && field.helperLines === null
                                    && validControlSlots(field.controlWidths, 1, 6)
                                    && optionalLayoutText(field.controlTitle, 96)
                                    && (field.controlLabels === null || (Array.isArray(field.controlLabels)
                                        && field.controlLabels.length === field.controlWidths.length
                                        && field.controlLabels.every(label => isLayoutText(label))))
                                    && ((field.controlSize ?? null) === null || ['xs', 'sm', 'md'].includes(field.controlSize))
                                    && ((field.controlKeylines ?? null) === null || (Array.isArray(field.controlKeylines)
                                        && field.controlKeylines.length === field.controlWidths.length
                                        && field.controlKeylines.every(keyline => typeof keyline === 'boolean')))
                                    : field.controlWidths === null && field.controlTitle === null
                                        && field.controlLabels === null && (field.controlSize ?? null) === null
                                        && (field.controlKeylines ?? null) === null)
                                && ((field.afterControl ?? null) === null || (field.kind === 'input'
                                    && !Array.isArray(field.afterControl) && typeof field.afterControl === 'object'
                                    && Object.keys(field.afterControl).length === 3
                                    && ['xs', 'sm', 'md'].includes(field.afterControl.size)
                                    && isLayoutText(field.afterControl.label, 96)
                                    && typeof field.afterControl.keyline === 'boolean'))))) return null;
                    return region;
                }
                if (region.kind === 'schema') {
                    const purpose = region.purpose;
                    const exactKeys = (value, names) => value !== null && typeof value === 'object'
                        && !Array.isArray(value) && Object.keys(value).length === names.length
                        && names.every(name => Object.prototype.hasOwnProperty.call(value, name));
                    const points = ['default', 'sm', 'md', 'lg', 'xl', '2xl'];
                    const validTracks = (tracks, span) => {
                        if (Array.isArray(tracks)) return span && tracks.length === 0;
                        if (!tracks || typeof tracks !== 'object') return false;
                        const names = Object.keys(tracks);
                        if (!names.length || names.length > points.length || (!span && !names.includes('default'))) return false;
                        return names.every(key => points.includes(key)
                            && ((span && tracks[key] === 'full')
                                || (Number.isInteger(tracks[key]) && tracks[key] >= 1 && tracks[key] <= 12)));
                    };
                    const text = (value, max, helper = false) => typeof value === 'string'
                        && value.length >= 1 && Array.from(value).length <= max
                        && !/[\u0000-\u001f\u007f<>]/u.test(helper ? value.replaceAll('u<id>', 'uid') : value);
                    const rootVariants = ['schema-root', 'affiliate-edit-root', 'member-edit-root'];
                    const editOnlyVariants = [
                        'affiliate-edit-root', 'affiliate-edit-section',
                        'member-edit-root', 'member-wallet-section', 'member-bank-section', 'member-identity-section',
                    ];
                    const sectionVariants = [
                        null, 'affiliate-edit-section', 'collapsed-section', 'compact-section',
                        'member-wallet-section', 'member-bank-section', 'member-identity-section',
                    ];
                    let remaining = 96;
                    const validNode = (node, depth = 0) => {
                        if (!node || typeof node !== 'object' || Array.isArray(node) || --remaining < 0 || depth > 6) return false;
                        const kind = node.kind;
                        if (!Object.prototype.hasOwnProperty.call(node, 'variant') || !validTracks(node.span, true)) return false;
                        const variant = node.variant;
                        if (depth === 0) {
                            if (kind !== 'grid' || !rootVariants.includes(variant)
                                || !Array.isArray(node.span) || node.span.length !== 0) return false;
                        } else if (rootVariants.includes(variant)) return false;
                        if (editOnlyVariants.includes(variant) && purpose !== 'edit') return false;
                        if (variant === 'collapsed-section' && !['create', 'detail'].includes(purpose)) return false;

                        if (kind === 'field') {
                            return purpose !== 'detail'
                                && exactKeys(node, ['kind','type','label','helper','rows','span','variant'])
                                && variant === null && ['input','toggle','select','textarea','datetime','repeater'].includes(node.type)
                                && text(node.label, 96) && (node.helper === null || text(node.helper, 280, true))
                                && (node.rows === null || (node.type === 'textarea' && Number.isInteger(node.rows)
                                    && node.rows >= 1 && node.rows <= 24));
                        }
                        if (kind === 'entry') {
                            return ['detail', 'edit'].includes(purpose)
                                && exactKeys(node, ['kind','type','label','span','variant'])
                                && variant === null && ['text','copy','badge','icon','panel'].includes(node.type)
                                && (node.label === null ? node.type === 'panel' : text(node.label, 96));
                        }
                        if (kind === 'grid') {
                            if (!exactKeys(node, ['kind','columns','span','variant','children'])
                                || ![null, ...rootVariants].includes(variant)) return false;
                        } else if (kind === 'section') {
                            if (!exactKeys(node, ['kind','heading','description','columns','span','variant','children'])
                                || !sectionVariants.includes(variant)
                                || !text(node.heading,96) || (node.description !== null && !text(node.description,280))) return false;
                        } else return false;

                        if (!validTracks(node.columns,false) || !Array.isArray(node.children) || node.children.length > 32) return false;
                        if (variant === 'collapsed-section') return node.children.length === 0;
                        return node.children.length > 0 && node.children.every(child => validNode(child,depth+1));
                    };
                    if (!exactKeys(region, ['v','kind','purpose','nodes']) || !['create','edit','detail'].includes(purpose)
                        || !Array.isArray(region.nodes) || region.nodes.length !== 1 || !validNode(region.nodes[0])) return null;
                    return region;
                }
                return null;
            };

            const loadingRegionRegistry = (() => {
                const node = document.getElementById('admin-loading-region-registry');
                if (! node?.content) return {};
                try {
                    const parsed = JSON.parse(node.content.textContent || '{}');
                    return parsed && typeof parsed === 'object' && ! Array.isArray(parsed) ? parsed : {};
                } catch {
                    return {};
                }
            })();

            const loadingRegionForLink = (targetUrl) => {
                if (!safeAdminUrl(targetUrl)) return null;
                const uri = normalizeUri(targetUrl);
                for (const owner of document.querySelectorAll('[data-admin-loading-region], [data-admin-loading-region-ref]')) {
                    const link = owner.matches('a[href]') ? owner : owner.querySelector(':scope > a[href]');
                    if (!link || !safeAdminUrl(link.href) || normalizeUri(link.href) !== uri) continue;
                    const encoded = owner.dataset.adminLoadingRegion
                        || loadingRegionRegistry[owner.dataset.adminLoadingRegionRef || '']
                        || '';
                    const region = readLoadingRegion(encoded);
                    if (region) return region;
                }
                const fallback = loadingRegionRegistry[normalizePath(targetUrl)] || '';
                return readLoadingRegion(fallback);
            };

            const visibleLoadingRegion = (region, targetUrl) => {
                if (region.kind !== 'table' || !region.preferencesKey) return region;
                const keys = region.columns.flatMap(column => column.preferenceKey === null ? [] : [column.preferenceKey]);
                const saved = window.__ADMIN_PREFS_RUNTIME?.getTableColumnVisibility?.(targetUrl, region.preferencesKey, keys) ?? {};
                return {
                    ...region,
                    columns: region.columns.filter(column => column.preferenceKey === null
                        || (Object.hasOwn(saved, column.preferenceKey) ? saved[column.preferenceKey] === true : !column.hiddenByDefault)),
                };
            };

            const resolveRoute = (targetUrl, currentUrl = window.location.href) => {
                const settingsPath = path => path === '/admin/manage-settings' || path.startsWith('/admin/manage-settings/');
                return {
                    scope: settingsPath(normalizePath(targetUrl)) && settingsPath(normalizePath(currentUrl))
                        ? 'settings-pane' : 'main',
                    loadingRegion: loadingRegionForLink(targetUrl),
                };
            };

            const loadingPart = (tag, className) => {
                const node = document.createElement(tag);
                if (className) node.className = className;
                return node;
            };

            const loadingBar = (variant = 'medium') =>
                loadingPart('span', 'admin-shimmer admin-loading-bar admin-loading-bar--' + variant);

            const intrinsicLoadingLabel = (text, variant = 'medium') => {
                const label = loadingPart('span', 'admin-loading-layout-label');
                const measure = loadingPart('span', 'admin-loading-layout-measure');
                measure.textContent = text;
                label.append(measure, loadingBar(variant));
                return label;
            };

            const renderSettingsControlSlot = (label, width, size, keyline = false) => {
                const slot = loadingPart('span', 'fi-btn admin-loading-settings-command');
                if (size) slot.classList.add('fi-size-' + size);
                if (keyline) slot.dataset.adminLoadingKeyline = '';
                // Filament's native xs/sm buttons use a small icon.
                const icon = loadingPart('span', 'fi-icon admin-loading-action-icon');
                if (size === 'xs' || size === 'sm') icon.classList.add('fi-size-sm');
                slot.append(icon, intrinsicLoadingLabel(label, width));
                return slot;
            };

            const applyLoadingTrack = (cell, column) => {
                cell.dataset.adminLoadingTrack = column.width;
                cell.dataset.adminLoadingAlign = column.align;
                cell.dataset.adminLoadingVariant = column.variant;
                if (column.align === 'end') cell.classList.add('fi-align-end');
                if (column.minRem !== null) cell.dataset.adminLoadingMinTrack = String(column.minRem);
            };

            const renderStackedSortSlots = (region) => {
                const headRow = loadingPart('tr', 'fi-ta-table-stacked-header-row');
                const cell = loadingPart('td', 'fi-ta-table-stacked-header-cell');
                cell.colSpan = region.columns.length + Number(region.afterActions);
                const sorting = loadingPart('div', 'fi-ta-table-stacked-sorting');
                const slot = loadingPart('span', 'admin-loading-sort-slot');
                const frame = loadingPart('span', 'fi-input-wrp admin-loading-sort-frame');
                const prefix = loadingPart('span', 'fi-input-wrp-prefix');
                const sortLabel = document.getElementById('admin-spa-skeleton-templates')?.dataset.adminNativeSortLabel;
                const prefixLabel = loadingPart('span', 'fi-input-wrp-label');
                prefixLabel.append(intrinsicLoadingLabel(sortLabel || ' ', 'short'));
                prefix.append(prefixLabel);
                const content = loadingPart('span', 'fi-input-wrp-content-ctn');
                const value = loadingPart('span', 'fi-select-input admin-loading-sort-value');
                value.append(loadingBar('medium'));
                content.append(value);
                frame.append(prefix, content);
                slot.append(frame);
                sorting.append(slot);
                cell.append(sorting);
                headRow.append(cell);
                return headRow;
            };

            const setLoadingGrid = (grid, columns, defaultColumns = 1) => {
                grid.style.setProperty('--cols-default', 'repeat(' + defaultColumns + ', minmax(0, 1fr))');
                grid.style.setProperty('--cols-lg', 'repeat(' + columns + ', minmax(0, 1fr))');
            };

            // Pure renderer draft: consumes only validated AdminRegionNode payloads.
            // All DOM elements below are presentational, inert and non-interactive.
            const resourceSchemaBreakpoints = ['default', 'sm', 'md', 'lg', 'xl', '2xl'];

            const resourceGridTracks = (grid, columns) => {
                for (const point of resourceSchemaBreakpoints) {
                    if (!Object.prototype.hasOwnProperty.call(columns, point)) continue;
                    const count = columns[point];
                    if (point !== 'default') grid.classList.add(point + ':fi-grid-cols');
                    else if (count > 1) grid.classList.add('fi-grid-cols');
                    grid.style.setProperty('--cols-' + point, 'repeat(' + count + ', minmax(0, 1fr))');
                }
            };

            const resourceNodeSpan = (column, span) => {
                for (const point of resourceSchemaBreakpoints) {
                    if (!Object.prototype.hasOwnProperty.call(span, point)) continue;
                    const amount = span[point];
                    if (point !== 'default') column.classList.add(point + ':fi-grid-col-span');
                    column.style.setProperty('--col-span-' + point, amount === 'full' ? '1 / -1' : 'span ' + amount + ' / span ' + amount);
                }
            };

            const nativeResourceField = node => {
                const field = loadingPart('div', 'fi-fo-field admin-loading-resource-field');
                field.dataset.adminLoadingField = node.type;
                const labelColumn = loadingPart('div', 'fi-fo-field-label-col');
                const labelContainer = loadingPart('div', 'fi-fo-field-label-ctn');
                const label = loadingPart('span', 'fi-fo-field-label');
                const labelContent = loadingPart('span', 'fi-fo-field-label-content');
                labelContent.append(intrinsicLoadingLabel(node.label, 'medium'));
                label.append(labelContent);
                labelContainer.append(label);
                labelColumn.append(labelContainer);
                field.append(labelColumn);
                const content = loadingPart('div', 'fi-fo-field-content-col');
                const fieldContainer = loadingPart('div', 'fi-fo-field-content-ctn');
                const fieldContent = loadingPart('div', 'fi-fo-field-content');
                if (node.type === 'toggle') {
                    const toggle = loadingPart('span', 'fi-toggle admin-loading-settings-toggle admin-loading-native-toggle-slot');
                    toggle.append(loadingBar('short'));
                    fieldContent.append(toggle);
                } else if (node.type === 'repeater') {
                    const repeater = loadingPart('div', 'admin-loading-repeater');
                    repeater.append(loadingBar('medium'));
                    fieldContent.append(repeater);
                } else {
                    const wrapper = loadingPart('div', 'fi-input-wrp admin-loading-settings-control');
                    if (node.type === 'input' || node.type === 'datetime') wrapper.classList.add('fi-fo-text-input');
                    if (node.type === 'select') wrapper.classList.add('fi-fo-select');
                    const inputContent = loadingPart('div', 'fi-input-wrp-content-ctn');
                    const input = loadingPart('span', 'fi-input admin-loading-native-input-slot');
                    if (node.type === 'textarea') {
                        wrapper.style.setProperty('--admin-loading-textarea-rows', String(node.rows ?? 3));
                    }
                    input.append(loadingBar('field'));
                    inputContent.append(input);
                    wrapper.append(inputContent);
                    fieldContent.append(wrapper);
                }
                fieldContainer.append(fieldContent);
                content.append(fieldContainer);
                if (node.helper) {
                    const helper = loadingPart('div', 'fi-sc fi-inline fi-sc-has-gap fi-sc-dense admin-loading-settings-helper admin-loading-resource-helper');
                    const wrapper = loadingPart('div');
                    const component = loadingPart('div', 'fi-sc-component');
                    component.append(intrinsicLoadingLabel(node.helper, 'long'));
                    wrapper.append(component);
                    helper.append(wrapper);
                    content.append(helper);
                }
                field.append(content);
                return field;
            };

            const nativeResourceEntry = node => {
                const entry = loadingPart('div', 'fi-in-entry admin-loading-resource-entry');
                entry.dataset.adminLoadingEntry = node.type;
                if (node.label !== null) {
                    const labelColumn = loadingPart('div', 'fi-in-entry-label-col');
                    const labelContainer = loadingPart('div', 'fi-in-entry-label-ctn');
                    const label = loadingPart('span', 'fi-in-entry-label');
                    label.append(intrinsicLoadingLabel(node.label, 'medium'));
                    labelContainer.append(label);
                    labelColumn.append(labelContainer);
                    entry.append(labelColumn);
                }
                const contentColumn = loadingPart('div', 'fi-in-entry-content-col');
                const container = loadingPart('div', 'fi-in-entry-content-ctn');
                const content = loadingPart('div', 'fi-in-entry-content');
                if (node.type === 'panel') {
                    const panel = loadingPart('div', 'admin-loading-entry-panel');
                    panel.append(loadingBar('long'), loadingBar('medium'));
                    content.append(panel);
                } else {
                    const value = loadingPart('div', 'fi-in-text');
                    const item = loadingPart('span', 'fi-in-text-item fi-size-sm');
                    if (node.type === 'badge') {
                        value.classList.add('fi-in-text-has-badges');
                        const badge = loadingPart('span','fi-badge');
                        badge.append(loadingBar('short'));
                        item.append(badge);
                    } else if (node.type === 'icon') {
                        item.append(loadingPart('span', 'fi-icon fi-size-sm admin-shimmer admin-loading-entry-icon'));
                    } else if (node.type === 'copy') {
                        const line = loadingPart('span', 'admin-loading-entry-copy-line');
                        line.append(loadingBar('long'), loadingPart('span', 'fi-icon fi-size-sm admin-shimmer admin-loading-entry-icon'));
                        item.append(line);
                    } else {
                        item.append(loadingBar('medium'));
                    }
                    value.append(item);
                    content.append(value);
                }
                container.append(content);
                contentColumn.append(container);
                entry.append(contentColumn);
                return entry;
            };

            const renderResourceSchemaGrid = (node, isSectionContent = false) => {
                const grid = loadingPart('div', (isSectionContent ? 'fi-section-content ' : '') + 'fi-sc fi-sc-has-gap fi-grid');
                resourceGridTracks(grid, node.columns);
                if (node.variant === 'affiliate-edit-root') grid.classList.add('admin-affiliate-edit-grid');
                if (node.variant === 'member-edit-root') grid.classList.add('admin-member-context-grid');
                for (const child of node.children) {
                    const column = loadingPart('div', 'fi-grid-col');
                    resourceNodeSpan(column, child.span);
                    const holder = loadingPart('div', 'fi-sc-component');

                    if (child.kind === 'grid') {
                        const nativeGridWrapper = loadingPart('div');
                        nativeGridWrapper.append(renderResourceSchemaGrid(child));
                        holder.append(nativeGridWrapper);
                    } else if (child.kind === 'section') {
                        const sectionWrapper = loadingPart('div', 'fi-sc-section');
                        if (child.variant === 'affiliate-edit-section') sectionWrapper.classList.add('admin-affiliate-edit-section');
                        if (child.variant === 'member-wallet-section') sectionWrapper.classList.add('admin-member-wallet-summary');
                        if (child.variant === 'member-bank-section') sectionWrapper.classList.add('admin-member-bank-summary');
                        if (child.variant === 'member-identity-section') sectionWrapper.classList.add('admin-member-identity');
                        const section = loadingPart('section', 'fi-section fi-section-has-header admin-loading-field-section');
                        if (['compact-section', 'member-wallet-section', 'member-bank-section', 'member-identity-section'].includes(child.variant)) {
                            section.classList.add('fi-compact');
                        }
                        const header = loadingPart('div', 'fi-section-header admin-loading-field-header');
                        const headerContent = loadingPart('div', 'fi-section-header-content fi-section-header-content-has-heading');
                        const textContainer = loadingPart('div', 'fi-section-header-text-ctn');
                        const heading = loadingPart('h2', 'fi-section-header-heading');
                        heading.append(intrinsicLoadingLabel(child.heading, 'long'));
                        textContainer.append(heading);
                        if (child.description) {
                            const description = loadingPart('p', 'fi-section-header-description');
                            description.append(intrinsicLoadingLabel(child.description, 'long'));
                            textContainer.append(description);
                        }
                        headerContent.append(textContainer);
                        header.append(headerContent);
                        section.append(header);
                        if (child.variant === 'collapsed-section') {
                            section.classList.add('fi-collapsible', 'fi-collapsed');
                            header.append(loadingPart('span', 'fi-section-collapse-btn fi-icon fi-size-sm admin-shimmer admin-loading-entry-icon'));
                        } else {
                            const contents = loadingPart('div', 'fi-section-content-ctn');
                            contents.append(renderResourceSchemaGrid(child, true));
                            section.append(contents);
                        }
                        sectionWrapper.append(section);
                        holder.append(sectionWrapper);
                    } else if (child.kind === 'field') {
                        holder.append(nativeResourceField(child));
                    } else {
                        holder.append(nativeResourceEntry(child));
                    }
                    column.append(holder);
                    grid.append(column);
                }
                return grid;
            };

            const renderResourceSchemaRegion = (region, includePageChrome = false, includeBack = false) => {
                const outer = loadingPart('div', 'admin-loading-shape admin-loading-resource-route');
                outer.setAttribute('aria-hidden', 'true');
                outer.inert = true;
                const schema = renderResourceSchemaGrid(region.nodes[0]);
                schema.dataset.adminLoadingShape = 'schema';
                schema.dataset.adminLoadingSchemaPurpose = region.purpose;
                if (!includePageChrome) {
                    outer.append(schema);
                    return outer;
                }
                if (includeBack) {
                    const back = loadingPart('div', 'admin-back-slot');
                    const slot = loadingPart('span', 'admin-back-link');
                    slot.append(loadingBar('short'));
                    back.append(slot);
                    outer.append(back);
                }
                const shell = loadingPart('div', 'fi-page-header-main-ctn');
                const header = loadingPart('div', 'fi-header admin-loading-table-heading');
                const headingGroup = loadingPart('div');
                const heading = loadingPart('div', 'fi-header-heading');
                // The record title/subheading will be supplied by the authorized result.
                heading.append(intrinsicLoadingLabel(' ', 'long'));
                headingGroup.append(heading);
                header.append(headingGroup);
                const main = loadingPart('div','fi-page-main');
                const content = loadingPart('div','fi-page-content');
                content.append(schema);
                main.append(content);
                shell.append(header,main);
                outer.append(shell);
                return outer;
            };

            const renderOverviewRegion = (region) => {
                const root = loadingPart('div', 'admin-loading-shape admin-skel-overview');
                root.dataset.adminLoadingShape = 'overview';
                root.setAttribute('aria-hidden', 'true');
                root.inert = true;
                const overview = loadingPart('div', 'admin-overview');
                const cols = loadingPart('div', 'admin-ov-cols');
                const main = loadingPart('div', 'admin-ov-main');

                const head = loadingPart('div', 'admin-page-head admin-ov-head');
                const headMain = loadingPart('div', 'admin-page-head__main');
                const title = loadingPart('h1', 'admin-page-title');
                title.append(intrinsicLoadingLabel('Tổng quan vận hành', 'long'));
                const meta = loadingPart('div', 'admin-page-meta admin-ov-meta');
                const metaLabel = loadingPart('span', 'admin-loading-layout-label admin-loading-overview-meta');
                metaLabel.append(loadingBar('medium'));
                const refresh = loadingPart('span', 'admin-ico-btn admin-refresh-btn admin-loading-overview-refresh');
                refresh.append(loadingPart('span', 'admin-shimmer admin-loading-overview-refresh-mark'));
                meta.append(metaLabel, refresh);
                headMain.append(title, meta);
                head.append(headMain);

                const notice = loadingPart('div', 'admin-notice admin-skel-notice-slot');
                notice.append(
                    loadingPart('span', 'admin-shimmer admin-loading-overview-notice-icon'),
                    loadingPart('span', 'admin-shimmer admin-loading-bar admin-loading-bar--long'),
                    loadingPart('span', 'admin-shimmer admin-loading-bar admin-loading-bar--short admin-loading-overview-notice-link'),
                );

                const work = loadingPart('section', 'admin-work-section');
                const workHead = loadingPart('div', 'admin-sectionhead between');
                const workTitle = loadingPart('h2');
                workTitle.append(intrinsicLoadingLabel('Việc cần xử lý', 'medium'));
                const workJump = loadingPart('span', 'admin-jump admin-jump--inline');
                workJump.append(loadingBar('short'));
                workHead.append(workTitle, workJump);

                const tasks = loadingPart('div', 'admin-sheet admin-tasks');
                const taskHead = loadingPart('div', 'admin-task admin-task--hdr');
                taskHead.append(
                    intrinsicLoadingLabel('Công việc', 'medium'),
                    intrinsicLoadingLabel('Số lượng', 'short'),
                    intrinsicLoadingLabel('Chi tiết', 'medium'),
                    loadingPart('span'),
                );
                tasks.append(taskHead);
                const subjectWidths = ['long', 'medium', 'long', 'medium', 'long', 'medium', 'long'];
                for (let index = 0; index < region.workRows; index += 1) {
                    const row = loadingPart('div', 'admin-task admin-loading-overview-task');
                    const subject = loadingPart('span', 'admin-task__subject');
                    subject.append(
                        loadingPart('span', 'admin-task__icon admin-shimmer admin-loading-overview-icon'),
                        loadingBar(subjectWidths[index % subjectWidths.length]),
                    );
                    const quantity = loadingPart('span', 'admin-task__quantity');
                    quantity.append(loadingBar(index % 2 === 0 ? 'short' : 'medium'));
                    const detail = loadingPart('span', 'admin-task__detail');
                    detail.append(loadingBar(index === 0 ? 'medium' : 'long'));
                    const arrow = loadingPart('span', 'admin-task__arr admin-shimmer admin-loading-overview-chevron');
                    row.append(subject, quantity, detail, arrow);
                    tasks.append(row);
                }
                const more = loadingPart('div', 'admin-morelist');
                const moreLine = loadingPart('div', 'admin-skel-disclosure');
                moreLine.append(
                    loadingPart('span', 'admin-shimmer admin-loading-overview-more-chevron'),
                    loadingBar('medium'),
                );
                more.append(moreLine);
                tasks.append(more);
                work.append(workHead, tasks);

                const report = loadingPart('section', 'admin-report');
                const reportBar = loadingPart('div', 'admin-reportbar');
                const reportTitle = loadingPart('h2');
                reportTitle.append(intrinsicLoadingLabel('Hoạt động', 'medium'));
                const segment = loadingPart('div', 'admin-segment admin-period-segment admin-loading-overview-segment');
                for (let index = 0; index < 4; index += 1) {
                    const button = loadingPart('span', 'admin-seg-btn');
                    button.append(loadingBar(index === 2 ? 'medium' : 'short'));
                    segment.append(button);
                }
                reportBar.append(reportTitle, segment);
                const reportDates = loadingPart('div', 'admin-report__dates between muted small');
                reportDates.append(loadingBar('medium'), loadingBar('short'));

                const body = loadingPart('div', 'admin-report__body');
                for (let index = 0; index < region.plots; index += 1) {
                    const plotBox = loadingPart('div', 'admin-sheet admin-plotbox');
                    const metric = loadingPart('div', 'admin-plotbox__metric');
                    const metricLabel = loadingPart('div', 'admin-small admin-mid');
                    metricLabel.append(loadingBar('short'));
                    const metricValue = loadingPart('div', 'admin-metric');
                    metricValue.append(loadingBar('medium'));
                    metric.append(metricLabel, metricValue);
                    const plot = loadingPart('div', 'admin-plot admin-loading-overview-plot');
                    plot.append(loadingPart('span', 'admin-shimmer admin-loading-overview-chart'));
                    plotBox.append(metric, plot);
                    body.append(plotBox);
                }
                const profit = loadingPart('div', 'admin-sheet admin-profitbox between');
                const profitMain = loadingPart('div');
                const profitLabel = loadingPart('span', 'admin-small admin-mid');
                profitLabel.append(loadingBar('short'));
                const profitValue = loadingPart('div', 'admin-metric');
                profitValue.append(loadingBar('medium'));
                profitMain.append(profitLabel, profitValue);
                const profitJump = loadingPart('span', 'admin-jump admin-jump--inline');
                profitJump.append(loadingBar('short'));
                profit.append(profitMain, profitJump);
                body.append(profit);
                report.append(reportBar, reportDates, body);

                main.append(head, notice, work, report);

                const rail = loadingPart('aside', 'admin-rail');
                const addRailSection = (heading, width = 'medium') => {
                    const section = loadingPart('section');
                    const titleNode = loadingPart('h2');
                    titleNode.append(intrinsicLoadingLabel(heading, width));
                    section.append(titleNode);
                    rail.append(section);
                    return section;
                };

                const services = addRailSection('Trạng thái dịch vụ', 'medium');
                for (let index = 0; index < region.serviceRows; index += 1) {
                    const stat = loadingPart('div', 'admin-rail-stat');
                    stat.append(loadingBar(index % 2 === 0 ? 'short' : 'medium'), loadingBar(index === 0 ? 'short' : 'medium'));
                    services.append(stat);
                }
                const statusInfo = loadingPart('div', 'admin-statusinfo');
                statusInfo.append(loadingBar('long'));
                services.append(statusInfo);
                const serviceLinkWrap = loadingPart('div', 'admin-space');
                const serviceLink = loadingPart('span', 'admin-jump');
                serviceLink.append(loadingBar('medium'));
                serviceLinkWrap.append(serviceLink);
                services.append(serviceLinkWrap);

                const balances = addRailSection('Số dư ví thành viên', 'medium');
                for (let index = 0; index < region.balanceRows; index += 1) {
                    const stat = loadingPart('div', 'admin-rail-stat');
                    stat.append(loadingBar('short'), loadingBar('medium'));
                    balances.append(stat);
                }
                const balanceLinkWrap = loadingPart('div', 'admin-space');
                const balanceLink = loadingPart('span', 'admin-jump admin-jump--inline');
                balanceLink.append(loadingBar('medium'));
                balanceLinkWrap.append(balanceLink);
                balances.append(balanceLinkWrap);

                const quick = addRailSection('Truy cập nhanh', 'short');
                for (let index = 0; index < region.quickLinks; index += 1) {
                    const item = loadingPart('div', 'admin-jump admin-jump--quick');
                    item.append(
                        loadingPart('span', 'admin-jump__lead admin-shimmer'),
                        loadingBar(index % 2 === 0 ? 'long' : 'medium'),
                        loadingPart('span', 'admin-jump__tail admin-shimmer'),
                    );
                    quick.append(item);
                }

                const privacy = addRailSection('Thời hạn phản hồi', 'medium');
                const privacyText = loadingPart('p', 'admin-small admin-mid');
                privacyText.append(loadingBar('long'));
                privacy.append(privacyText);
                const privacyLinkWrap = loadingPart('div', 'admin-space');
                const privacyLink = loadingPart('span', 'admin-jump admin-jump--inline');
                privacyLink.append(loadingBar('medium'));
                privacyLinkWrap.append(privacyLink);
                privacy.append(privacyLinkWrap);

                cols.append(main, rail);
                overview.append(cols);
                root.append(overview);
                return root;
            };

            const renderLoadingRegion = (region, includeTableControls = false, includeTableHead = includeTableControls, includeBack = false) => {
                if (region.kind === 'overview') return renderOverviewRegion(region);
                if (region.kind === 'schema') return renderResourceSchemaRegion(region, includeTableControls, includeBack);
                const root = loadingPart('div', 'admin-loading-shape');
                root.dataset.adminLoadingShape = region.kind;
                root.setAttribute('aria-hidden', 'true');
                root.inert = true;

                if (region.kind === 'table') {
                    if (region.densityFamily === 'finance') {
                        root.classList.add('admin-loading-shape--finance-table');
                    }
                    let dataHost = root;
                    if (includeTableControls) {
                        root.classList.add('admin-loading-table-route');
                        if (includeBack) {
                            const back = loadingPart('div', 'admin-back-slot');
                            const link = loadingPart('span', 'admin-back-link');
                            link.append(intrinsicLoadingLabel('Quay lại', 'short'));
                            back.append(link);
                            root.append(back);
                        }
                        const shell = loadingPart('div', 'fi-page-header-main-ctn');
                        const header = loadingPart('div', 'fi-header admin-loading-table-heading');
                        const headingGroup = loadingPart('div');
                        const heading = loadingPart('div', 'fi-header-heading');
                        heading.append(intrinsicLoadingLabel(' ', 'long'));
                        headingGroup.append(heading);
                        header.append(headingGroup);
                        const main = loadingPart('div', 'fi-page-main');
                        const content = loadingPart('div', 'fi-page-content');
                        const grid = loadingPart('div', 'fi-grid fi-sc');
                        if (region.tabs.length) {
                            const tabsColumn = loadingPart('div', 'fi-grid-col');
                            const tabs = loadingPart('div', 'fi-tabs admin-loading-table-tabs');
                            region.tabs.forEach((width, index) => {
                                const tab = loadingPart('span', 'fi-tabs-item');
                                const label = loadingPart('span', 'fi-tabs-item-label');
                                label.append(region.tabLabels[index]
                                    ? intrinsicLoadingLabel(region.tabLabels[index], width) : loadingBar(width));
                                tab.append(label);
                                // Badge contents and availability depend on the destination.
                                // At most one anonymous capacity slot, never a badge count.
                                if (region.tabBadges[index]) {
                                    const badge = loadingPart('span', 'fi-badge admin-loading-tab-badge');
                                    badge.append(loadingBar('short'));
                                    tab.append(badge);
                                }
                                tabs.append(tab);
                            });
                            tabsColumn.append(tabs);
                            grid.append(tabsColumn);
                        }
                        const tableColumn = loadingPart('div', 'fi-grid-col');
                        const schemaWrapper = loadingPart('div', 'fi-sc-component');
                        const tableRoot = loadingPart('div', 'fi-ta');
                        const tableContainer = loadingPart('div', 'fi-ta-ctn');
                        const tableMain = loadingPart('div', 'fi-ta-main');
                        if (region.toolbar.length) {
                            const toolbar = loadingPart('div', 'fi-ta-header-toolbar admin-loading-table-toolbar');
                            const controls = loadingPart('div');
                            region.toolbar.forEach((width, index) => {
                                const slot = loadingPart('span', index === 0
                                    ? 'fi-ta-search-field' : 'fi-btn admin-loading-toolbar-action');
                                slot.append(intrinsicLoadingLabel(' ', width));
                                controls.append(slot);
                            });
                            toolbar.append(controls);
                            tableMain.append(toolbar);
                        }
                        dataHost = loadingPart('div', 'fi-ta-content-ctn');
                        tableMain.append(dataHost);
                        tableContainer.append(tableMain);
                        tableRoot.append(tableContainer);
                        schemaWrapper.append(tableRoot);
                        tableColumn.append(schemaWrapper);
                        grid.append(tableColumn);
                        content.append(grid);
                        main.append(content);
                        shell.append(header, main);
                        root.append(shell);
                    }

                    const table = loadingPart('table', 'fi-ta-table fi-ta-table-stacked-on-mobile admin-loading-table');
                    const head = loadingPart('thead');
                    const labels = loadingPart('tr');
                    const body = loadingPart('tbody', 'fi-ta-records');
                    const rows = Array.from({ length: 3 }, () => loadingPart('tr', 'fi-ta-row'));
                    for (const column of region.columns) {
                        const header = loadingPart('th', 'fi-ta-header-cell admin-loading-table-cell');
                        applyLoadingTrack(header, column);
                        const label = intrinsicLoadingLabel(column.label ?? ' ', column.width);
                        if (column.sortable) {
                            const sorting = loadingPart('span', 'fi-ta-header-cell-sort-btn');
                            sorting.append(label, loadingPart('span', 'fi-icon admin-loading-sort-icon'));
                            header.append(sorting);
                        } else {
                            header.append(label);
                        }
                        labels.append(header);
                        for (const row of rows) {
                            const cell = loadingPart('td', 'fi-ta-cell admin-loading-table-cell');
                            applyLoadingTrack(cell, column);
                            const mobileLabel = loadingPart('span', 'fi-ta-cell-label admin-loading-table-mobile-label');
                            mobileLabel.append(intrinsicLoadingLabel(column.label ?? ' ', 'medium'));
                            const content = loadingPart('div', 'fi-ta-cell-content admin-loading-cell-value');
                            if (column.variant === 'image') {
                                content.append(loadingPart('span', 'admin-shimmer admin-loading-thumb'));
                            } else if (column.variant === 'icon') {
                                content.append(loadingPart('span', 'fi-icon fi-size-sm admin-shimmer admin-loading-entry-icon'));
                            } else if (column.variant === 'toggle') {
                                const toggle = loadingPart('span', 'fi-toggle admin-loading-settings-toggle');
                                toggle.append(loadingBar('short'));
                                content.append(toggle);
                            } else {
                                const value = loadingPart('div', 'fi-ta-text');
                                const item = loadingPart('span', 'fi-ta-text-item');
                                if (column.variant === 'copy') item.classList.add('admin-loading-copy-envelope');
                                if (column.variant === 'badge') item.classList.add('fi-badge');
                                item.append(loadingBar(column.width));
                                value.append(item);
                                if (column.variant === 'lines') {
                                    const secondary = loadingPart('span', 'fi-ta-text-item-description');
                                    secondary.append(loadingBar('long'));
                                    value.append(secondary);
                                }
                                content.append(value);
                            }
                            cell.append(mobileLabel, content);
                            row.append(cell);
                        }
                    }
                    if (region.afterActions) {
                        labels.append(loadingPart('th', 'fi-ta-actions-header-cell fi-ta-empty-header-cell'));
                        for (const row of rows) {
                            const cell = loadingPart('td', 'fi-ta-cell fi-align-end admin-loading-table-action-cell');
                            const actions = loadingPart('div', 'fi-ta-actions admin-loading-row-action-slot');
                            actions.append(loadingBar('button'));
                            cell.append(actions);
                            row.append(cell);
                        }
                    }
                    // Data-only restoration still masks the native table header.
                    // Keep its in-flow, passive sort slot until actual data settles.
                    if (includeTableHead && region.columns.some(column => column.sortable)) {
                        head.append(renderStackedSortSlots(region));
                    }
                    head.append(labels);
                    body.append(...rows);
                    if (includeTableHead) table.append(head);
                    table.append(body);
                    dataHost.append(table);
                    return root;
                }

                root.classList.add('shopee-admin-settings');
                if (region.headerActionLabel) root.classList.add('shopee-admin-settings--telegram');
                if (region.status) {
                    const banner = loadingPart('div', 'shopee-admin-settings__status shopee-admin-settings__status--neutral admin-loading-settings-status');
                    const statusHeader = loadingPart('div', 'shopee-admin-settings__status-header');
                    statusHeader.append(intrinsicLoadingLabel(' ', 'long'));
                    const detail = loadingPart('div', 'shopee-admin-settings__status-detail');
                    const continuation = intrinsicLoadingLabel(' ', 'medium');
                    continuation.classList.add('admin-loading-detail-continuation');
                    detail.append(intrinsicLoadingLabel(' ', 'long'), continuation);
                    banner.append(statusHeader, detail);
                    root.append(banner);
                }
                const formContainer = loadingPart('div', 'shopee-admin-settings__form admin-loading-settings-form');
                const sectionGrid = loadingPart('div', 'fi-sc fi-sc-has-gap fi-grid admin-loading-setting-sections');
                setLoadingGrid(sectionGrid, 1);
                for (const section of region.sections) {
                    const sectionSlot = loadingPart('div', 'fi-grid-col');
                    const box = loadingPart('section', 'fi-section fi-section-has-header admin-loading-field-section');
                    const header = loadingPart('div', 'fi-section-header admin-loading-field-header');
                    const headerContent = loadingPart('div', 'fi-section-header-content fi-section-header-content-has-heading');
                    const textContainer = loadingPart('div', 'fi-section-header-text-ctn');
                    const title = loadingPart('h2', 'fi-section-header-heading');
                    title.append(intrinsicLoadingLabel(section.heading ?? ' ', 'long'));
                    textContainer.append(title);
                    if (section.description) {
                        const description = loadingPart('p', 'fi-section-header-description');
                        description.append(intrinsicLoadingLabel(section.description, 'long'));
                        textContainer.append(description);
                    }
                    headerContent.append(textContainer);
                    header.append(headerContent);

                    if (section.collapsed) {
                        box.classList.add('fi-collapsible', 'fi-collapsed');
                        header.append(loadingPart('span', 'fi-section-collapse-btn fi-icon fi-size-sm admin-shimmer admin-loading-entry-icon'));
                        box.append(header);
                        sectionSlot.append(box);
                        sectionGrid.append(sectionSlot);
                        continue;
                    }

                    const sectionContent = loadingPart('div', 'fi-section-content-ctn');
                    const fields = loadingPart('div', 'fi-section-content fi-sc fi-sc-has-gap fi-grid lg:fi-grid-cols admin-loading-field-grid');
                    setLoadingGrid(fields, section.columns);
                    for (const field of section.fields) {
                        const column = loadingPart('div', 'fi-grid-col lg:fi-grid-col-span');
                        column.style.setProperty('--col-span-default', 'span 1 / span 1');
                        column.style.setProperty('--col-span-lg', 'span ' + field.span + ' / span ' + field.span);
                        const node = loadingPart('div', 'admin-loading-field');
                        node.dataset.adminLoadingField = field.kind;
                        if (field.kind === 'controls') {
                            node.classList.add('shopee-admin-settings__telegram-group');
                            const title = loadingPart('div', 'shopee-admin-settings__telegram-group-title');
                            title.append(intrinsicLoadingLabel(field.controlTitle ?? ' ', 'medium'));
                            const controls = loadingPart('div', 'shopee-admin-settings__tools admin-loading-field-commands');
                            field.controlWidths.forEach((width, index) => {
                                controls.append(renderSettingsControlSlot(
                                    field.controlLabels?.[index] ?? ' ', width,
                                    field.controlSize ?? null, field.controlKeylines?.[index] === true
                                ));
                            });
                            node.append(title, controls);
                        } else if (field.kind === 'fieldset') {
                            const fieldset = loadingPart('fieldset', 'fi-fieldset admin-loading-fieldset');
                            const legend = loadingPart('legend', 'fi-fieldset-label');
                            legend.append(intrinsicLoadingLabel(field.label ?? ' ', 'long'));
                            const innerGrid = loadingPart('div', 'fi-sc fi-sc-has-gap fi-grid lg:fi-grid-cols admin-loading-field-grid');
                            setLoadingGrid(
                                innerGrid,
                                Math.min(field.fieldsetColumns ?? 4, 7),
                                Math.min(field.fieldsetDefaultColumns ?? 1, 7),
                            );
                            for (let i = 0; i < (field.fieldsetCount ?? 4); i++) {
                                const subCol = loadingPart('div', 'fi-grid-col');
                                const subField = loadingPart('div', 'fi-fo-field');
                                const subLabelCol = loadingPart('div', 'fi-fo-field-label-col');
                                subLabelCol.append(loadingBar('short'));
                                const subWrap = loadingPart('span', 'fi-input-wrp admin-loading-settings-control');
                                const subInput = loadingPart('span', 'fi-input admin-loading-native-input-slot');
                                subInput.append(loadingBar('field'));
                                subWrap.append(subInput);
                                subField.append(subLabelCol, subWrap);
                                subCol.append(subField);
                                innerGrid.append(subCol);
                            }
                            fieldset.append(legend, innerGrid);
                            node.append(fieldset);
                        } else {
                            node.classList.add('fi-fo-field');
                            if (field.afterControl) node.classList.add('admin-credential-field');
                            if (field.label !== null || field.kind !== 'help') {
                                const labelCol = loadingPart('div', 'fi-fo-field-label-col');
                                const label = loadingPart('span', 'fi-fo-field-label');
                                const labelContent = loadingPart('span', 'fi-fo-field-label-content');
                                labelContent.append(intrinsicLoadingLabel(field.label ?? ' ', field.kind === 'help' ? 'long' : 'short'));
                                label.append(labelContent);
                                labelCol.append(label);
                                node.append(labelCol);
                            }
                            if (field.kind === 'help') {
                                const content = loadingPart('div', 'fi-fo-field-content-col');
                                const helper = loadingPart('div', 'fi-sc fi-inline fi-sc-has-gap fi-sc-dense admin-loading-settings-helper');
                                helper.style.setProperty('--admin-loading-helper-desktop', String(field.helperLines?.desktop ?? 1));
                                helper.style.setProperty('--admin-loading-helper-mobile', String(field.helperLines?.mobile ?? 2));
                                helper.append(loadingBar('long'));
                                content.append(helper);
                                node.append(content);
                            } else if (field.kind === 'repeater') {
                                const content = loadingPart('div', 'fi-fo-field-content-col');
                                const repeater = loadingPart('div', 'admin-loading-repeater');
                                repeater.append(loadingBar('medium'));
                                content.append(repeater);
                                if (field.helperLines) {
                                    const helper = loadingPart('div', 'fi-sc fi-inline fi-sc-has-gap fi-sc-dense admin-loading-settings-helper');
                                    helper.style.setProperty('--admin-loading-helper-desktop', String(field.helperLines.desktop));
                                    helper.style.setProperty('--admin-loading-helper-mobile', String(field.helperLines.mobile));
                                    helper.append(loadingBar('long'));
                                    content.append(helper);
                                }
                                node.append(content);
                            } else if (field.kind === 'toggle') {
                                node.classList.add('admin-setting-binary-row');
                                const content = loadingPart('div', 'fi-fo-field-content-col');
                                const wrapper = loadingPart('span', 'fi-toggle admin-loading-settings-toggle');
                                wrapper.append(loadingBar('short'));
                                content.append(wrapper);
                                if (field.helperLines) {
                                    const helper = loadingPart('div', 'fi-sc fi-inline fi-sc-has-gap fi-sc-dense admin-loading-settings-helper');
                                    helper.style.setProperty('--admin-loading-helper-desktop', String(field.helperLines.desktop));
                                    helper.style.setProperty('--admin-loading-helper-mobile', String(field.helperLines.mobile));
                                    helper.append(loadingBar('long'));
                                    content.append(helper);
                                }
                                node.append(content);
                            } else {
                                const content = loadingPart('div', 'fi-fo-field-content-col');
                                const fieldContainer = loadingPart('div', 'fi-fo-field-content-ctn');
                                const fieldContent = loadingPart('div', 'fi-fo-field-content');
                                const wrapper = loadingPart('span', 'fi-input-wrp admin-loading-settings-control');
                                if (field.rows !== null) wrapper.style.setProperty('--admin-loading-textarea-rows', String(field.rows));
                                const inputContent = loadingPart('span', 'fi-input-wrp-content-ctn');
                                const input = loadingPart('span', 'fi-input admin-loading-native-input-slot');
                                input.append(loadingBar('field'));
                                inputContent.append(input);
                                wrapper.append(inputContent);
                                fieldContent.append(wrapper);
                                fieldContainer.append(fieldContent);
                                if (field.afterControl) {
                                    // This is the actual credential field's native after-content grid,
                                    // with only a passive slot for its unconditional control.
                                    const after = loadingPart('div', 'fi-sc fi-inline fi-align-end fi-sc-has-gap fi-sc-dense');
                                    const slot = loadingPart('div', 'fi-sc-action');
                                    slot.append(renderSettingsControlSlot(
                                        field.afterControl.label, 'short', field.afterControl.size, field.afterControl.keyline
                                    ));
                                    after.append(slot);
                                    fieldContainer.append(after);
                                }
                                content.append(fieldContainer);
                                if (field.helperLines) {
                                    const helper = loadingPart('div', 'fi-sc fi-inline fi-sc-has-gap fi-sc-dense admin-loading-settings-helper');
                                    helper.style.setProperty('--admin-loading-helper-desktop', String(field.helperLines.desktop));
                                    helper.style.setProperty('--admin-loading-helper-mobile', String(field.helperLines.mobile));
                                    helper.append(loadingBar('long'));
                                    content.append(helper);
                                }
                                node.append(content);
                            }
                        }
                        if (field.kind === 'toggle') {
                            const component = loadingPart('div', 'fi-sc-component');
                            component.append(node);
                            column.append(component);
                        } else {
                            column.append(node);
                        }
                        fields.append(column);
                    }
                    sectionContent.append(fields);
                    box.append(header, sectionContent);
                    sectionSlot.append(box);
                    sectionGrid.append(sectionSlot);
                }
                formContainer.append(sectionGrid);
                root.append(formContainer);
                return root;
            };

            const attachComponentLoadingSlots = (continuingKind = null) => {
                document.querySelectorAll('[data-admin-loading-slot]').forEach(slot => {
                    const raw = slot.dataset.adminLoadingSlot;
                    if (slot.dataset.adminLoadingRendered === raw && slot.firstElementChild) return;
                    const region = readLoadingRegion(raw);
                    if (!region) return;
                    slot.replaceChildren(renderLoadingRegion(visibleLoadingRegion(region, window.location.href)));
                    slot.dataset.adminLoadingRendered = raw;
                    if (region.kind === continuingKind) slot.dataset.adminLoadingContinued = 'true';
                });
            };

            let columnRestore = null;
            let columnRestoreWarning = null;

            const readActualColumns = (table) => new Set(
                [...table.querySelectorAll('.fi-ta-content-ctn [data-admin-loading-preference-column]')]
                    .map(cell => cell.dataset.adminLoadingPreferenceColumn),
            );

            const matchesPreferredColumns = (table, { available, expected }) => {
                const actual = readActualColumns(table);
                return available.every(key => actual.has(key) === expected.has(key));
            };

            const REGISTERED_COLUMN_RESTORE_KEYS = new Set(Object.keys(@js(\App\Filament\Support\AdminLoadingRegion::tablePreferenceColumns())));
            const COLUMN_RESTORE_LABELS = {
                'admin-audit-logs': 'Danh sách nhật ký kiểm toán',
                'affiliate-accounts': 'Danh sách tài khoản Affiliate',
                articles: 'Danh sách bài viết',
                'cashback-orders': 'Danh sách đơn hoàn tiền',
                'converted-links': 'Lịch sử đổi link',
                'flash-campaigns': 'Danh sách chiến dịch Giờ vàng',
                'import-batches': 'Lịch sử đợt Import',
                missions: 'Danh sách nhiệm vụ',
                'privacy-requests': 'Danh sách yêu cầu riêng tư',
                'promo-codes': 'Danh sách mã khuyến mãi',
                'referral-commissions': 'Danh sách hoa hồng giới thiệu',
                referrals: 'Danh sách lượt giới thiệu',
                'seo-metadata': 'Danh sách Metadata SEO',
                users: 'Danh sách thành viên',
                'vip-plans': 'Danh sách gói VIP',
                'vip-subscriptions': 'Danh sách đơn nâng cấp VIP',
                'wallet-transactions': 'Danh sách giao dịch ví',
                withdrawals: 'Danh sách lệnh rút tiền',
            };

            const getLiveColumnRestoreOwner = (main, key) => {
                if (!main.isConnected || !REGISTERED_COLUMN_RESTORE_KEYS.has(key)) return null;
                const hosts = main.querySelectorAll('[data-admin-table-column-restore-slot]');
                // Only an actual unique native registered index table can carry
                // this lease. Do not suppress unrelated lists or relation managers.
                if (hosts.length !== 1 || hosts[0].dataset.adminTableColumnRestoreSlot !== key) return null;
                const host = hosts[0];
                const table = host.closest('.fi-ta[data-admin-loading-ready="table"]');
                return table?.isConnected && host.isConnected && table.dataset.adminLoadingOwner === key
                    && host.parentElement?.classList.contains('fi-ta-main')
                    ? { host, table } : null;
            };

            const hasGenuineEmptyState = ({ host }) =>
                Boolean(host.parentElement?.querySelector(':scope > .fi-ta-empty-state[role="status"], :scope > .fi-ta-empty-state-ctn .fi-ta-empty-state[role="status"]'));

            const clearColumnRestoreOwner = (pending) => {
                if (pending.host?.isConnected) {
                    pending.host.hidden = true;
                    pending.host.replaceChildren();
                }
                pending.host = null;
                pending.table = null;
            };

            const clearColumnRestoreWarning = () => {
                if (!columnRestoreWarning) return;
                const { host, warning } = columnRestoreWarning;
                columnRestoreWarning = null;
                if (warning.parentElement !== host) return;
                warning.remove();
                if (!host.firstElementChild) host.hidden = true;
            };

            const finishPreferredColumns = (table = null, result = 'clear') => {
                if (!table && result === 'clear') clearColumnRestoreWarning();
                const pending = columnRestore;
                if (!pending || (table && pending.table !== table && pending.requestTable !== table)) return;
                if (result === 'applied') {
                    pending.applied = true;
                    scheduleColumnRestoreRefresh(pending);
                    return;
                }

                columnRestore = null;
                clearTimeout(pending.timeout);
                if (pending.raf !== null) window.cancelAnimationFrame(pending.raf);
                pending.observer.disconnect();
                clearColumnRestoreOwner(pending);
                if (pending.main.dataset.adminTableColumnRestore === pending.key) {
                    delete pending.main.dataset.adminTableColumnRestore;
                }
                if (result !== 'failed' && result !== 'timeout') return;
                const owner = getLiveColumnRestoreOwner(pending.main, pending.key);
                if (!owner || normalizePath(location.href) !== pending.path
                    || window.__ADMIN_PREFS_RUNTIME?.config?.adminId !== pending.adminId || isAuthQuarantined()) return;
                const warning = loadingPart('p', 'admin-table-column-restore-warning');
                warning.setAttribute('role', 'status');
                warning.textContent = 'Chưa áp dụng hết cột đã lưu. Anh có thể kiểm tra lại trong Quản lý cột.';
                // The notice remains within the same server-owned native slot.
                // Never inject an untracked sibling into a Livewire morph tree.
                owner.host.replaceChildren(warning);
                owner.host.hidden = false;
                columnRestoreWarning = { host: owner.host, warning };
            };

            const refreshColumnRestoreOwner = (pending) => {
                if (columnRestore !== pending) return;
                // A newer accepted navigation is not a commit. If it is
                // cancelled, the currently mounted table still owns its restore.
                // A native table filter can change only the current URL's query.
                if (!pending.main.isConnected || normalizePath(location.href) !== pending.path
                    || window.__ADMIN_PREFS_RUNTIME?.config?.adminId !== pending.adminId
                    || isAuthQuarantined()) {
                    finishPreferredColumns();
                    return;
                }
                const owner = getLiveColumnRestoreOwner(pending.main, pending.key);
                if (!owner) return;
                if (pending.applied && (matchesPreferredColumns(owner.table, pending) || hasGenuineEmptyState(owner))) {
                    finishPreferredColumns(owner.table === pending.table ? owner.table : pending.requestTable, 'verified');
                    return;
                }
                if (owner.host === pending.host && owner.table === pending.table) return;

                // The server renders this exact ignored slot in every actual table snapshot.
                // Never insert into Livewire's records or move nodes in a detached old table.
                clearColumnRestoreOwner(pending);
                const mount = loadingPart('div', 'admin-table-column-restore-shape');
                // Only the equivalent data region is busy. Keep the sibling
                // live status outside this region and leave the toolbar usable.
                mount.setAttribute('role', 'region');
                mount.setAttribute('aria-label', COLUMN_RESTORE_LABELS[pending.key] ?? 'Danh sách dữ liệu');
                mount.setAttribute('aria-busy', 'true');
                mount.append(renderLoadingRegion(pending.projected, false, true));
                const status = loadingPart('span', 'admin-table-column-restore-status fi-sr-only');
                status.setAttribute('role', 'status');
                status.setAttribute('aria-live', 'polite');
                status.textContent = 'Đang áp dụng cột đã lưu…';
                pending.host = owner.host;
                pending.table = owner.table;
                owner.host.replaceChildren(mount, status);
                owner.host.hidden = false;
            };

            const scheduleColumnRestoreRefresh = (pending) => {
                if (columnRestore !== pending || pending.raf !== null) return;
                pending.raf = window.requestAnimationFrame(() => {
                    pending.raf = null;
                    refreshColumnRestoreOwner(pending);
                });
            };

            const beginPreferredColumns = (intent) => {
                const model = intent?.route?.loadingRegion;
                const projected = intent?.loadingProjection;
                const actualUser = window.__ADMIN_PREFS_RUNTIME?.config?.adminId;
                if (model?.kind !== 'table' || projected?.kind !== 'table' || !model.preferencesKey
                    || intent.cancelled || intent.seq !== state.seq || intent.scopeAdminId === null
                    || intent.scopeAdminId !== actualUser || normalizeUri(location.href) !== intent.uri
                    || isAuthQuarantined()) return;
                const main = document.querySelector('main.fi-main');
                if (!(main instanceof HTMLElement) || columnRestore?.seq === intent.seq) return;
                const owner = getLiveColumnRestoreOwner(main, model.preferencesKey);
                if (!owner) return;
                const available = model.columns.flatMap(column => column.preferenceKey === null ? [] : [column.preferenceKey]);
                const expected = new Set(projected.columns.flatMap(column => column.preferenceKey === null ? [] : [column.preferenceKey]));
                if (hasGenuineEmptyState(owner) || matchesPreferredColumns(owner.table, { available, expected })) return;

                finishPreferredColumns();
                const pending = {
                    main,
                    key: model.preferencesKey,
                    requestTable: owner.table,
                    host: null,
                    table: null,
                    available,
                    expected,
                    projected,
                    seq: intent.seq,
                    adminId: actualUser,
                    path: normalizePath(intent.uri),
                    applied: false,
                    raf: null,
                    timeout: null,
                    observer: null,
                };
                // Observe the still-connected shell, never the table that a local
                // morph can replace. The observer only coalesces a frame read.
                pending.observer = new MutationObserver(() => scheduleColumnRestoreRefresh(pending));
                pending.timeout = window.setTimeout(() => finishPreferredColumns(pending.requestTable, 'timeout'), TIMEOUT_MS);
                columnRestore = pending;
                main.dataset.adminTableColumnRestore = pending.key;
                refreshColumnRestoreOwner(pending);
                pending.observer.observe(main, { subtree: true, childList: true });
            };

            const getTemplateNode = (kind) => {
                const template = document.getElementById('admin-spa-skeleton-templates');
                return template?.content?.querySelector('[data-archetype="' + kind + '"]')?.cloneNode(true) ?? null;
            };

            const getTargetContainer = (scope) => {
                if (scope === 'settings-pane') {
                    const pane = document.querySelector('.fi-page-has-sub-navigation .fi-page-content:not(#admin-navigation-status)');
                    if (pane) {
                        return pane;
                    }
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                return main?.querySelector(':scope > .fi-page:not(#admin-navigation-status)') || null;
            };

            const inFlightByUri = new Map();
            const pendingPrefetchFallbacks = new Map();
            const recentPrefetchErrors = new Map();
            const lockedTargets = new Map();

            const state = {
                seq: 0,
                phase: 'idle',
                activeIntent: null,
                targetUrl: '',
                route: null,
                triggerElement: null,
                delayTimer: null,
                longLoadTimer: null,
                timeoutTimer: null,
                sessionExpired: false,
                permissionDenied: false,
                loginUrl: '/admin/login',
                lastCommittedUrl: window.location.href,
            };

            // Hide only the native navigation bar in a cycle that actually mounted our feedback.
            // Keep it hidden through NProgress's completion tail, even after the portal fades out.
            let progressObserver = null;
            const clearNativeProgressSuppression = () => {
                progressObserver?.disconnect();
                progressObserver = null;
                delete document.documentElement.dataset.adminSkelProgressSuppressed;
            };

            const syncNativeProgressSuppression = () => {
                if (! progressObserver) {
                    return;
                }
                if (! state.activeIntent && ! document.getElementById(PORTAL_ID) && ! document.getElementById('nprogress')) {
                    clearNativeProgressSuppression();
                    return;
                }
                // Livewire replaces the HTML attributes during a page swap.
                document.documentElement.dataset.adminSkelProgressSuppressed = 'true';
            };

            const suppressNativeProgress = () => {
                document.documentElement.dataset.adminSkelProgressSuppressed = 'true';
                if (! progressObserver) {
                    progressObserver = new MutationObserver(syncNativeProgressSuppression);
                    progressObserver.observe(document.documentElement, { childList: true, subtree: true });
                }
            };

            const clearTimers = () => {
                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;
            };

            let pendingSettingsHeader = null;

            const restoreSettingsHeader = () => {
                const pending = pendingSettingsHeader;
                pendingSettingsHeader = null;
                if (!pending) return;
                pending.observer.disconnect();
                if (pending.main.isConnected) delete pending.main.dataset.adminSettingsHeaderPending;
                if (pending.slot?.isConnected) {
                    pending.slot.hidden = true;
                    pending.slot.replaceChildren();
                }
            };

            const reconcileSettingsHeader = (pending) => {
                if (pendingSettingsHeader !== pending || !pending.main.isConnected) return;
                const pane = getTargetContainer('settings-pane');
                if (!pane?.isConnected || !pending.main.contains(pane)) return;
                const header = pane.closest('.fi-page-header-main-ctn')?.querySelector(':scope > .fi-header');
                const visiblePortal = pending.visible ? document.getElementById(PORTAL_ID) : null;
                if (pane !== pending.pane || !pane.inert || pane.dataset.adminSkelLocked !== 'true'
                    || (visiblePortal && !pane.hidden)) {
                    pending.pane = pane;
                    lockElements([pane], visiblePortal, Boolean(visiblePortal), !visiblePortal);
                }
                if (!header?.isConnected) return;
                // A previously sent, read-only component request can morph the
                // same committed page during a held navigation. Its current
                // header remains inert; never write to a replaced header.
                if (header !== pending.header || !header.inert || header.dataset.adminSkelLocked !== 'true') {
                    pending.header = header;
                    lockElements([header], visiblePortal, false, true);
                }
                if (!pending.visible) return;
                const slot = header.querySelector(':scope > .fi-header-actions-ctn > [data-admin-settings-header-loading-slot]');
                if (!slot?.isConnected || slot === pending.slot) return;
                if (pending.slot?.isConnected) {
                    pending.slot.hidden = true;
                    pending.slot.replaceChildren();
                }
                pending.slot = slot;
                if (!pending.label) return;

                const actions = loadingPart('div', 'fi-ac admin-loading-header-actions');
                actions.inert = true;
                actions.setAttribute('aria-hidden', 'true');
                const buttonSlot = loadingPart('span', 'fi-btn');
                const iconSlot = loadingPart('span', 'fi-icon fi-size-md admin-shimmer admin-loading-header-icon');
                buttonSlot.append(iconSlot, intrinsicLoadingLabel(pending.label, 'medium'));
                actions.append(buttonSlot);
                // This is the actual Filament hook slot in each native header
                // snapshot; it is ignored by Livewire and contains no control.
                slot.replaceChildren(actions);
                slot.hidden = false;
            };

            const beginSettingsHeader = (route) => {
                if (route.scope !== 'settings-pane' || route.loadingRegion?.kind !== 'settings') return null;
                if (pendingSettingsHeader?.route === route) return pendingSettingsHeader;
                restoreSettingsHeader();
                const main = getTargetContainer(route.scope)?.closest('main.fi-main');
                if (!main?.isConnected) return null;
                const pending = { route, main, pane: null, header: null, slot: null, visible: false, label: route.loadingRegion.headerActionLabel };
                pending.observer = new MutationObserver(() => reconcileSettingsHeader(pending));
                pendingSettingsHeader = pending;
                pending.observer.observe(main, {
                    subtree: true,
                    childList: true,
                    attributes: true,
                    attributeFilter: ['inert', 'hidden', 'data-admin-skel-locked'],
                });
                reconcileSettingsHeader(pending);
                return pending;
            };

            const prepareSettingsHeader = (route) => {
                const pending = beginSettingsHeader(route);
                if (!pending) return;
                pending.visible = true;
                pending.main.dataset.adminSettingsHeaderPending = 'true';
                reconcileSettingsHeader(pending);
            };

            const unlockAllTargets = () => {
                restoreSettingsHeader();
                lockedTargets.forEach((previous, el) => {
                    el.inert = previous.inert;
                    el.hidden = previous.hidden;
                    if (previous.busy === null) el.removeAttribute('aria-busy');
                    else el.setAttribute('aria-busy', previous.busy);
                    delete el.dataset.adminSkelLocked;
                    delete el.dataset.adminSkelBusy;
                    delete el.dataset.adminSkelStaging;
                });
                lockedTargets.clear();
            };

            const lockElements = (targets, focusTarget, collapse = false, preservePaint = false) => {
                targets.forEach(el => {
                    if (!lockedTargets.has(el)) {
                        lockedTargets.set(el, {
                            inert: el.inert,
                            hidden: el.hidden,
                            busy: el.getAttribute('aria-busy'),
                        });
                    }
                    const active = document.activeElement;
                    if (active && el.contains(active)) {
                        if (focusTarget) focusTarget.focus({ preventScroll: true });
                        else if (active instanceof HTMLElement) active.blur();
                    }
                    el.dataset.adminSkelLocked = 'true';
                    el.dataset.adminSkelBusy = 'true';
                    if (preservePaint) el.dataset.adminSkelStaging = 'true';
                    else delete el.dataset.adminSkelStaging;
                    el.setAttribute('aria-busy', 'true');
                    el.inert = true;
                    if (collapse) el.hidden = true;
                });
            };

            const lockTargetRegion = (scope, focusTarget, collapse = false, keepSettingsHeader = false, preservePaint = false) => {
                const target = getTargetContainer(scope);
                if (!target) return null;

                // A known section replaces only the real pane, not its navigation or header.
                const targets = [target];
                if (scope === 'settings-pane') {
                    const header = target.closest('.fi-page-header-main-ctn')?.querySelector(':scope > .fi-header');
                    if (header && keepSettingsHeader) {
                        // Keep the title and header geometry painted, not stale
                        // section actions (for example Telegram's send-test action).
                        lockElements([header], focusTarget, false, true);
                    } else if (header) {
                        targets.push(header);
                    }
                }
                lockElements(targets, focusTarget, collapse, preservePaint);
                return target;
            };

            const isAuthQuarantined = () => state.sessionExpired || state.permissionDenied;
            const safeAdminUrl = (raw) => {
                try {
                    const url = new URL(raw, window.location.origin);
                    if (url.origin === window.location.origin && (url.pathname === '/admin' || url.pathname.startsWith('/admin/'))) {
                        return url.href;
                    }
                } catch { /* Untrusted or invalid URL. */ }
                return null;
            };
            const committedAdminUrl = () => safeAdminUrl(state.lastCommittedUrl) || new URL('/admin', window.location.origin).href;
            const revalidateDocument = (raw = state.lastCommittedUrl, replace = false) => {
                const target = state.sessionExpired
                    ? (safeAdminUrl(state.loginUrl) || new URL('/admin/login', window.location.origin).href)
                    : (safeAdminUrl(raw) || committedAdminUrl());
                if (replace) window.location.replace(target);
                else window.location.assign(target);
            };
            const lockDeniedShell = (focusTarget = null) => {
                finishPreferredColumns();
                restoreSettingsHeader();
                // A 403 cannot distinguish a single denied destination from a
                // revoked admin role. Keep previously authorized business data
                // unavailable until a real, fresh document is authorized.
                document.documentElement.dataset.adminAuthQuarantine = 'true';
                document.body.classList.remove('admin-drawer-open');
                // CSS alone cannot dismiss a native modal from the top layer.
                // Close it before moving focus to the recovery controls.
                document.querySelectorAll('dialog[open]').forEach(dialog => {
                    if (typeof dialog.close === 'function') dialog.close();
                });
                lockTargetRegion('main', focusTarget, true);
                lockElements(document.querySelectorAll(
                    '.fi-main-sidebar, .admin-topbar-left, .fi-topbar-database-notifications-btn, .admin-topbar-gear'
                ), focusTarget);
                lockElements(document.querySelectorAll(
                    '.admin-command-dialog, .fi-modal, .fi-dropdown-panel, .admin-drawer-backdrop, .fi-sidebar-close-overlay, .admin-livewire-error-toast'
                ), focusTarget, true);
            };

            const markBusyOnly = (route) => {
                if (!getTemplateNode('status')) return null;
                // Make stale controls inert immediately, but do not blank the
                // committed layout even for a response that resolves in <150 ms.
                const target = lockTargetRegion(route.scope, null, false, Boolean(route.loadingRegion), true);
                beginSettingsHeader(route);
                return target;
            };

            const getOrCreatePortal = (scope) => {
                const target = getTargetContainer(scope);
                if (!target?.parentElement) return null;
                let portal = document.getElementById(PORTAL_ID);
                if (!portal) {
                    portal = document.createElement('div');
                    portal.id = PORTAL_ID;
                    portal.tabIndex = -1;
                }
                portal.className = scope === 'settings-pane'
                    ? 'admin-navigation-status fi-page-content'
                    : 'admin-navigation-status';
                delete portal.dataset.adminSkelLong;
                portal.dataset.adminSkeletonScope = scope;
                const previousOwner = portal.parentElement;
                const sibling = target.previousElementSibling;
                if (scope === 'settings-pane' && sibling?.matches(SETTINGS_PANE_LOADING_SLOT)) {
                    // The actual Settings page owns this keyed wire:ignore sibling
                    // in every Livewire snapshot. An older local morph cannot
                    // remove the current navigation's feedback or its Dừng control.
                    if (previousOwner !== sibling) sibling.append(portal);
                    sibling.hidden = false;
                } else if (portal.nextElementSibling !== target) {
                    target.insertAdjacentElement('beforebegin', portal);
                }
                if (previousOwner && previousOwner !== portal.parentElement
                    && previousOwner.matches(SETTINGS_PANE_LOADING_SLOT) && !previousOwner.firstElementChild) {
                    previousOwner.hidden = true;
                }
                return portal;
            };

            const removePortalImmediately = () => {
                const portal = document.getElementById(PORTAL_ID);
                const owner = portal?.parentElement;
                portal?.remove();
                if (owner?.matches(SETTINGS_PANE_LOADING_SLOT) && !owner.firstElementChild) owner.hidden = true;
            };

            // Livewire invokes prefetch.whenFailed synchronously after the rejected
            // promise reaches sendNavigateRequest. Suppress that continuation, not
            // a later genuine click (including a retry of the very same URI).
            const suppressRejectedPrefetch = (entry) => {
                if (! entry.startedAsPrefetch || ! entry.intent || entry.fallbackSuppressed) {
                    return;
                }
                entry.fallbackSuppressed = true;
                let tokens = pendingPrefetchFallbacks.get(entry.uri);
                if (! tokens) {
                    tokens = new Set();
                    pendingPrefetchFallbacks.set(entry.uri, tokens);
                }
                const token = Symbol();
                tokens.add(token);
                // The fallback is in this task's microtask queue. If no fallback
                // is attached, do not poison a future input event's prefetch.
                setTimeout(() => {
                    tokens.delete(token);
                    if (! tokens.size && pendingPrefetchFallbacks.get(entry.uri) === tokens) {
                        pendingPrefetchFallbacks.delete(entry.uri);
                    }
                }, 0);
            };

            const consumeFallbackSuppression = (uri) => {
                const tokens = pendingPrefetchFallbacks.get(uri);
                if (! tokens?.size) {
                    return false;
                }
                tokens.delete(tokens.values().next().value);
                if (! tokens.size) {
                    pendingPrefetchFallbacks.delete(uri);
                }
                return true;
            };

            const cancelTrackedEntry = (entry) => {
                if (! entry || entry.cancelled) {
                    return;
                }
                entry.cancelled = true;
                try {
                    entry.controller.abort();
                } catch {
                    // Ignore controller abort errors.
                }
                entry.cancelReject(makeAbortError());
            };

            const cancelIntent = (intent) => {
                if (! intent || intent.cancelled) {
                    return;
                }
                intent.cancelled = true;
                intent.entries.forEach((entry) => cancelTrackedEntry(entry));
                intent.entries.clear();
            };

            const cancelActiveIntent = () => {
                if (state.activeIntent) {
                    cancelIntent(state.activeIntent);
                    state.activeIntent = null;
                }
            };

            const bindExistingPrefetchesToIntent = (intent) => {
                const set = inFlightByUri.get(intent.uri);
                if (! set) {
                    return;
                }
                set.forEach((entry) => {
                    if (! entry.cancelled && ! entry.intent) {
                        entry.intent = intent;
                        intent.entries.add(entry);
                    }
                });
            };

            const recordPrefetchFailure = (uri, info) => {
                recentPrefetchErrors.set(uri, {
                    ...info,
                    expiresAt: performance.now() + 650,
                });
            };

            const consumePrefetchFailure = (uri) => {
                const hit = recentPrefetchErrors.get(uri);
                if (! hit) {
                    return null;
                }
                recentPrefetchErrors.delete(uri);
                if (performance.now() > hit.expiresAt) {
                    return null;
                }
                return hit;
            };

            const authorizedDestinationLabel = (rawUrl) => {
                const path = normalizePath(rawUrl);
                const section = Array.from(document.querySelectorAll('.fi-page-sub-navigation-sidebar a[href], .fi-page-sub-navigation-dropdown a[href]'))
                    .find(link => normalizePath(link.getAttribute('href')) === path);
                if (section) {
                    return section.querySelector('[class*="label"]')?.textContent.trim() || section.textContent.trim();
                }
                const entries = window.__ADMIN_PREFS_RUNTIME?.config?.entries;
                const entry = Array.isArray(entries) ? entries.find(item => normalizePath(item.path || item.url) === path) : null;
                return typeof entry?.label === 'string' ? entry.label.trim() : '';
            };

            const mountArchetype = (route) => {
                const statusNode = getTemplateNode('status');
                if (!statusNode) return;
                const portal = getOrCreatePortal(route.scope);
                if (!portal) {
                    unlockAllTargets();
                    return;
                }

                // The response has not arrived. We know only the authorized
                // navigation label, not record titles, form fields or actions.
                const label = authorizedDestinationLabel(state.targetUrl);
                statusNode.removeAttribute('data-archetype');
                statusNode.textContent = label ? 'Đang mở ' + label + '…' : 'Đang mở trang…';
                statusNode.dataset.adminNavLabel = statusNode.textContent;

                const indicator = document.createElement('span');
                indicator.className = 'admin-nav-wait-dot';
                indicator.setAttribute('aria-hidden', 'true');
                const cancel = document.createElement('button');
                cancel.type = 'button';
                cancel.className = 'admin-skel-recovery__btn admin-navigation-status__cancel';
                cancel.textContent = 'Dừng';
                cancel.dataset.adminSkelDismiss = '';
                cancel.addEventListener('click', dismissRecovery);

                if (route.loadingRegion) {
                    const model = state.activeIntent?.loadingProjection ?? route.loadingRegion;
                    const shape = renderLoadingRegion(model, ['table', 'schema'].includes(model.kind),
                        model.kind === 'table', state.activeIntent?.loadingBack === true);
                    prepareSettingsHeader(route);
                    const actions = loadingPart('div', 'admin-navigation-loading-actions');
                    actions.append(cancel);
                    portal.dataset.adminSkeletonArchetype = route.loadingRegion.kind;
                    portal.replaceChildren(statusNode, shape, actions);
                    if (state.activeIntent) state.activeIntent.shownRegion = route.loadingRegion.kind;
                } else {
                    statusNode.classList.remove('fi-sr-only');
                    const row = loadingPart('div', 'admin-navigation-status__row');
                    row.append(indicator, statusNode, cancel);
                    portal.dataset.adminSkeletonArchetype = 'status';
                    portal.replaceChildren(row);
                }
                suppressNativeProgress();
                lockTargetRegion(route.scope, portal, true, Boolean(route.loadingRegion));

            };

            const restoreTriggerFocus = () => {
                const trigger = state.triggerElement;
                state.triggerElement = null;
                if (trigger && trigger.isConnected) {
                    const rect = trigger.getBoundingClientRect();
                    if (rect.width > 0 && rect.height > 0 && ! trigger.closest('[inert]')) {
                        trigger.focus({ preventScroll: true });
                        return;
                    }
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            const dismissRecovery = () => {
                if (state.sessionExpired) return;
                if (state.permissionDenied) {
                    // The previously rendered source no longer proves current
                    // authority. Replace it with an actual authorized response.
                    revalidateDocument(state.lastCommittedUrl, true);
                    return;
                }
                cancelActiveIntent();
                clearTimers();
                removePortalImmediately();
                unlockAllTargets();
                state.phase = 'idle';
                state.targetUrl = '';
                state.route = null;
                restoreTriggerFocus();
            };

            const showRecovery = (targetUrl, reasonText, options = {}) => {
                const {
                    badge = 'Kết nối bị gián đoạn',
                    title = 'Không thể tải trang',
                    sessionExpired = false,
                    permissionDenied = false,
                    loginUrl = '/admin/login',
                } = options;
                // A late background error must never downgrade a permission
                // quarantine or expired session and restore old data. Only a
                // fresh authorized document clears it; expiry can upgrade 403.
                if (state.sessionExpired && !sessionExpired) return;
                if (state.permissionDenied && !sessionExpired && !permissionDenied) return;
                const activeUrl = targetUrl || state.targetUrl || window.location.href;
                const authQuarantine = sessionExpired || permissionDenied;
                const scope = authQuarantine ? 'main' : (state.route?.scope || 'main');

                cancelActiveIntent();
                clearTimers();
                state.phase = 'error';
                state.sessionExpired = sessionExpired;
                state.permissionDenied = permissionDenied;
                state.loginUrl = loginUrl;
                if (authQuarantine) lockDeniedShell();
                else unlockAllTargets();

                const node = getTemplateNode('error');
                if (! node) {
                    if (authQuarantine) {
                        revalidateDocument(state.lastCommittedUrl, true);
                        return;
                    }
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    return;
                }

                const badgeEl = node.querySelector('[data-admin-skel-error-badge]');
                if (badgeEl) {
                    badgeEl.textContent = badge;
                }

                const titleEl = node.querySelector('[data-admin-skel-error-title]');
                if (titleEl) {
                    titleEl.textContent = title;
                }

                const detail = node.querySelector('[data-admin-skel-error-detail]');
                if (detail && reasonText) {
                    detail.textContent = reasonText;
                }

                const retryBtn = node.querySelector('[data-admin-skel-retry]');
                const loginBtn = node.querySelector('[data-admin-skel-login]');

                if (sessionExpired) {
                    if (retryBtn) {
                        retryBtn.hidden = true;
                    }
                    if (loginBtn) {
                        loginBtn.hidden = false;
                        loginBtn.addEventListener('click', () => revalidateDocument(loginUrl, true));
                    }
                } else if (retryBtn) {
                    retryBtn.addEventListener('click', () => {
                        if (state.permissionDenied) {
                            revalidateDocument(activeUrl);
                            return;
                        }
                        cancelActiveIntent();
                        clearTimers();
                        removePortalImmediately();
                        unlockAllTargets();
                        state.phase = 'idle';
                        const retryUri = normalizeUri(activeUrl);
                        recentPrefetchErrors.delete(retryUri);

                        // Queue on next microtask so any aborted prefetch fallback settles first.
                        queueMicrotask(() => {
                            pendingPrefetchFallbacks.delete(retryUri);
                            if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                                window.Livewire.navigate(activeUrl);
                            } else {
                                window.location.assign(activeUrl);
                            }
                        });
                    });
                }

                const reloadBtn = node.querySelector('[data-admin-skel-reload]');
                if (reloadBtn) {
                    reloadBtn.hidden = sessionExpired;
                    reloadBtn.addEventListener('click', () => {
                        if (isAuthQuarantined()) revalidateDocument(activeUrl);
                        else window.location.assign(activeUrl);
                    });
                }

                const dismissBtn = node.querySelector('[data-admin-skel-dismiss]');
                if (dismissBtn) {
                    dismissBtn.hidden = sessionExpired;
                    dismissBtn.addEventListener('click', dismissRecovery);
                }

                const frame = document.createElement('div');
                frame.className = 'admin-skel-frame';
                frame.appendChild(node);

                const portal = getOrCreatePortal(scope);
                if (!portal) {
                    if (authQuarantine) revalidateDocument(state.lastCommittedUrl, true);
                    else unlockAllTargets();
                    return;
                }
                portal.dataset.adminSkeletonArchetype = 'error';
                portal.replaceChildren(frame);
                suppressNativeProgress();

                const primaryFocus = sessionExpired
                    ? (loginBtn || reloadBtn || node)
                    : (retryBtn || reloadBtn || node);
                if (authQuarantine) lockDeniedShell(primaryFocus);
                else lockTargetRegion(scope, primaryFocus, true);
                if (primaryFocus && typeof primaryFocus.focus === 'function') {
                    primaryFocus.focus({ preventScroll: true });
                }
            };

            const isLivewireNavigateFetch = (input, init) => {
                const method = String(init?.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
                if (method !== 'GET') {
                    return false;
                }
                const headers = init?.headers ?? (input instanceof Request ? input.headers : null);
                if (! headers) {
                    return false;
                }
                if (typeof Headers !== 'undefined' && headers instanceof Headers) {
                    return headers.get('X-Livewire-Navigate') === '1'
                        || headers.get('x-livewire-navigate') === '1';
                }
                if (Array.isArray(headers)) {
                    return headers.some(([k, v]) => String(k).toLowerCase() === 'x-livewire-navigate' && String(v) === '1');
                }
                if (typeof headers === 'object') {
                    return Object.keys(headers).some((k) => k.toLowerCase() === 'x-livewire-navigate' && String(headers[k]) === '1');
                }
                return false;
            };

            const describeStatusRecovery = (status) => {
                if (status === 401 || status === 419) {
                    return {
                        badge: 'Phiên đã hết hạn',
                        title: 'Phiên đăng nhập quản trị đã hết hạn',
                        reason: 'Vui lòng đăng nhập lại để tiếp tục thao tác an toàn.',
                        sessionExpired: true,
                        loginUrl: '/admin/login',
                    };
                }
                if (status === 403) {
                    return {
                        badge: 'Không đủ quyền',
                        title: 'Không có quyền truy cập trang này',
                        reason: 'Tài khoản quản trị hiện tại không có quyền mở trang yêu cầu (403).',
                        sessionExpired: false,
                        permissionDenied: true,
                    };
                }
                if (status === 404) {
                    return {
                        badge: 'Không tìm thấy',
                        title: 'Trang không tồn tại',
                        reason: 'Đường dẫn quản trị yêu cầu không còn tồn tại hoặc đã bị thay đổi (404).',
                        sessionExpired: false,
                    };
                }
                return {
                    badge: `Lỗi máy chủ (${status})`,
                    title: 'Không thể tải trang',
                    reason: `Máy chủ quản trị gặp lỗi (${status}). Vui lòng thử lại hoặc tải lại toàn bộ trang.`,
                    sessionExpired: false,
                };
            };

            if (! window.__shopeeAdminSkeletonFetchWrapped && typeof window.fetch === 'function') {
                window.__shopeeAdminSkeletonFetchWrapped = true;
                const nativeFetch = window.fetch.bind(window);

                window.fetch = (input, init) => {
                    if (! isLivewireNavigateFetch(input, init)) {
                        return nativeFetch(input, init);
                    }

                    const rawUrl = typeof input === 'string' ? input : (input?.url || '');
                    const uri = normalizeUri(rawUrl);

                    const matchesActiveIntent = Boolean(
                        state.activeIntent
                        && ! state.activeIntent.cancelled
                        && state.phase === 'fetching'
                        && state.activeIntent.uri === uri
                    );

                    // Hovering or focusing the already active link after arrival
                    // must not issue a second request for the committed page.
                    if (! matchesActiveIntent && uri === normalizeUri(window.location.href)) {
                        return Promise.reject(makeAbortError('Skipped current-page prefetch'));
                    }

                    // A failed bound prefetch may try another fetch even though
                    // its intent has been abandoned, or a new same-URI intent exists.
                    if (consumeFallbackSuppression(uri)) {
                        return Promise.reject(makeAbortError('Suppressed stale navigate fallback'));
                    }

                    const controller = new AbortController();
                    const upstreamSignal = init?.signal ?? (input instanceof Request ? input.signal : null);
                    if (upstreamSignal) {
                        if (upstreamSignal.aborted) {
                            controller.abort();
                        } else {
                            upstreamSignal.addEventListener('abort', () => controller.abort(), { once: true });
                        }
                    }

                    let cancelReject;
                    const cancelPromise = new Promise((_, reject) => {
                        cancelReject = reject;
                    });
                    // Prevent unhandled rejection if cancelReject fires after nativeFetch already settled.
                    cancelPromise.catch(() => {});

                    const entry = {
                        uri,
                        rawUrl,
                        controller,
                        cancelled: false,
                        startedAsPrefetch: ! matchesActiveIntent,
                        intent: matchesActiveIntent ? state.activeIntent : null,
                        cancelReject,
                    };

                    if (entry.intent) {
                        entry.intent.entries.add(entry);
                    }

                    let uriSet = inFlightByUri.get(uri);
                    if (! uriSet) {
                        uriSet = new Set();
                        inFlightByUri.set(uri, uriSet);
                    }
                    uriSet.add(entry);

                    const cleanupEntry = () => {
                        const set = inFlightByUri.get(uri);
                        if (set) {
                            set.delete(entry);
                            if (set.size === 0) {
                                inFlightByUri.delete(uri);
                            }
                        }
                        if (entry.intent) {
                            entry.intent.entries.delete(entry);
                        }
                    };

                    const mergedInit = { ...(init || {}), signal: controller.signal };
                    // Only advertise a complete template attached to this
                    // authenticated shell and the matching running controller.
                    const current = document.getElementById('admin-spa-skeleton-templates');
                    let target;
                    try {
                        target = new URL(rawUrl, window.location.origin);
                    } catch {
                        target = null;
                    }
                    const instance = current?.dataset.adminSkeletonInstance;
                    if (target?.origin === window.location.origin
                        && (target.pathname === '/admin' || target.pathname.startsWith('/admin/'))
                        && current?.dataset.adminSkeletonVersion === controllerVersion
                        && expectedArchetypes === 2 && current.content?.children.length === expectedArchetypes
                        && current.content.querySelector('[data-archetype="status"]')
                        && current.content.querySelector('[data-archetype="error"]')
                        && /^[a-f0-9]{64}$/.test(controllerVersion || '')
                        && /^[a-f0-9]{32}$/.test(instance || '')) {
                        const headers = new Headers(mergedInit.headers ?? (input instanceof Request ? input.headers : undefined));
                        headers.set('X-Admin-Skeleton-Capability', `${controllerVersion}:${instance}`);
                        mergedInit.headers = headers;
                    }
                    const fetchPromise = nativeFetch(input, mergedInit);
                    // Suppress unhandled rejection if cancelPromise wins the race first.
                    fetchPromise.catch(() => {});

                    const entryIsStale = () => entry.cancelled
                        || (entry.intent && (entry.intent.cancelled || entry.intent !== state.activeIntent));

                    const rejectEntry = (error) => {
                        cleanupEntry();
                        suppressRejectedPrefetch(entry);
                        throw error;
                    };

                    const handleNetworkFailure = (error) => {
                        if (entryIsStale()) {
                            return rejectEntry(makeAbortError());
                        }

                        const isActiveNow = Boolean(
                            entry.intent
                            && entry.intent === state.activeIntent
                            && ! entry.intent.cancelled
                            && state.phase === 'fetching'
                        );

                        if (! isAbortError(error) && ! controller.signal.aborted) {
                            const netInfo = {
                                badge: 'Mất kết nối',
                                title: 'Không thể tải trang',
                                reason: navigator.onLine === false
                                    ? 'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.'
                                    : 'Không thể kết nối tới máy chủ quản trị. Vui lòng kiểm tra mạng và thử lại.',
                                sessionExpired: false,
                            };
                            if (isActiveNow) {
                                showRecovery(entry.intent.targetUrl || rawUrl, netInfo.reason, netInfo);
                                return rejectEntry(makeAbortError('Admin SPA network error handled'));
                            }
                            recordPrefetchFailure(uri, netInfo);
                            return rejectEntry(makeAbortError('Admin SPA prefetch network error'));
                        }

                        return rejectEntry(isAbortError(error) ? error : makeAbortError());
                    };

                    return Promise.race([fetchPromise, cancelPromise]).then((response) => {
                        if (entryIsStale()) {
                            return rejectEntry(makeAbortError());
                        }

                        const isActiveNow = Boolean(
                            entry.intent
                            && entry.intent === state.activeIntent
                            && ! entry.intent.cancelled
                            && state.phase === 'fetching'
                        );

                        if (response && response.redirected) {
                            const finalPath = normalizePath(response.url || '');
                            if (finalPath === '/admin/login' || finalPath.startsWith('/admin/login/')) {
                                const info = describeStatusRecovery(401);
                                const loginUrl = safeAdminUrl(response.url) || '/admin/login';
                                if (isActiveNow) {
                                    showRecovery(entry.intent.targetUrl || rawUrl, info.reason, { ...info, loginUrl });
                                    revalidateDocument(loginUrl, true);
                                } else {
                                    recordPrefetchFailure(uri, { ...info, loginUrl });
                                }
                                return rejectEntry(makeAbortError('Redirecting to admin login'));
                            }
                        }

                        if (response && (response.status === 401 || response.status === 419 || response.status === 403 || response.status === 404 || response.status >= 500)) {
                            const info = describeStatusRecovery(response.status);
                            if (isActiveNow) {
                                showRecovery(entry.intent.targetUrl || rawUrl, info.reason, info);
                            } else {
                                recordPrefetchFailure(uri, info);
                            }
                            return rejectEntry(makeAbortError(`Admin SPA HTTP ${response.status}`));
                        }

                        if (response && typeof response.text === 'function') {
                            const originalText = response.text.bind(response);
                            // Keep the entry linked to the intent for the entire
                            // body read; receiving headers does not mean HTML is ready.
                            response.text = () => Promise.race([
                                Promise.resolve().then(originalText),
                                cancelPromise,
                            ]).then((html) => {
                                if (entryIsStale()) return rejectEntry(makeAbortError());
                                cleanupEntry();
                                return html;
                            }, handleNetworkFailure);
                        } else {
                            cleanupEntry();
                        }

                        return response;
                    }, handleNetworkFailure);
                };
            }

            // Bubble on window so ALL document-level guards (admin-preferences-head capture + Filament unsaved-changes-alert) run first.
            window.addEventListener('livewire:navigate', (event) => {
                if (isAuthQuarantined()) {
                    event.preventDefault();
                    // Never let a cached history entry or a navigation triggered
                    // by stale shell metadata render after a denial.
                    revalidateDocument(event.detail?.url || state.lastCommittedUrl);
                    return;
                }
                if (event.defaultPrevented) return;

                if (! document.getElementById(PORTAL_ID)) {
                    clearNativeProgressSuppression();
                }

                const detail = event.detail || {};
                if (detail.cached) {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                    return;
                }

                const rawUrl = detail.url instanceof URL ? detail.url.href : String(detail.url || '');
                if (! rawUrl) {
                    return;
                }

                let dest;
                try {
                    dest = new URL(rawUrl, window.location.origin);
                    if (dest.origin !== window.location.origin) {
                        return;
                    }
                    if (
                        dest.pathname === window.location.pathname
                        && dest.search === window.location.search
                        && dest.hash !== ''
                    ) {
                        return;
                    }
                    if (dest.pathname !== '/admin' && ! dest.pathname.startsWith('/admin/')) {
                        return;
                    }
                } catch {
                    return;
                }

                const uri = normalizeUri(dest.href);
                const route = resolveRoute(dest.href, window.location.href);

                // If mousedown prefetch for this exact click just failed (500/network/401/419), show recovery immediately without double-fetching.
                const prefetchFailure = consumePrefetchFailure(uri);
                if (prefetchFailure) {
                    event.preventDefault();
                    cancelActiveIntent();
                    state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                    state.targetUrl = dest.href;
                    state.route = route;
                    showRecovery(dest.href, prefetchFailure.reason, prefetchFailure);
                    return;
                }

                cancelActiveIntent();
                clearTimers();

                const seq = ++state.seq;
                const intent = {
                    seq,
                    uri,
                    targetUrl: dest.href,
                    route,
                    loadingProjection: route.loadingRegion ? visibleLoadingRegion(route.loadingRegion, dest.href) : null,
                    loadingBack: window.__ADMIN_PREFS_RUNTIME?.willRenderBackLink?.(dest.href) === true,
                    scopeAdminId: window.__ADMIN_PREFS_RUNTIME?.config?.adminId ?? null,
                    fromPath: normalizePath(window.location.pathname),
                    toPath: normalizePath(dest.href),
                    entries: new Set(),
                    cancelled: false,
                };

                state.activeIntent = intent;
                state.phase = 'fetching';
                state.targetUrl = dest.href;
                state.route = route;
                state.triggerElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;

                bindExistingPrefetchesToIntent(intent);
                // The committed sidebar/ARIA state is authoritative until the
                // server's real page is swapped. Superseded locks are restored
                // and replaced synchronously, even for a different pane.
                unlockAllTargets();
                markBusyOnly(route);

                const alreadyVisible = Boolean(document.getElementById(PORTAL_ID));
                if (alreadyVisible) {
                    mountArchetype(route);
                } else {
                    state.delayTimer = setTimeout(() => {
                        if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                            return;
                        }
                        mountArchetype(route);
                    }, DELAY_MS);
                }

                state.longLoadTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    const portal = document.getElementById(PORTAL_ID);
                    if (! portal) {
                        return;
                    }
                    portal.dataset.adminSkelLong = 'true';
                    const statusNode = portal.querySelector('.admin-skel-status');
                    if (statusNode) {
                        statusNode.textContent = (statusNode.dataset.adminNavLabel || 'Đang mở trang…') + ' Đang chờ phản hồi từ máy chủ.';
                        statusNode.classList.remove('fi-sr-only');
                    }
                }, LONG_LOAD_MS);

                state.timeoutTimer = setTimeout(() => {
                    if (intent.cancelled || state.activeIntent !== intent || state.phase !== 'fetching') {
                        return;
                    }
                    showRecovery(
                        dest.href,
                        'Trang phản hồi quá 15 giây. Bạn có thể thử điều hướng lại hoặc tải lại toàn bộ trang.',
                        {
                            badge: 'Phản hồi quá chậm',
                            title: 'Không thể tải trang',
                        }
                    );
                }, TIMEOUT_MS);
            });

            window.addEventListener('popstate', (event) => {
                if (isAuthQuarantined()) {
                    event.stopImmediatePropagation();
                    revalidateDocument(window.location.href, true);
                    return;
                }
                if (state.activeIntent && state.phase === 'fetching') {
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                }
            }, true);

            // Native retry may leave the denied document in the browser's
            // back-forward cache. A restored document is not a fresh authorization.
            window.addEventListener('pagehide', () => finishPreferredColumns());

            window.addEventListener('pageshow', (event) => {
                if (event.persisted && isAuthQuarantined()) {
                    lockDeniedShell();
                    revalidateDocument(window.location.href, true);
                }
            });

            let lastSwappedIntent = null;

            document.addEventListener('livewire:navigating', (event) => {
                if (isAuthQuarantined()) {
                    lockDeniedShell();
                    event.detail?.onSwap?.(() => lockDeniedShell());
                    revalidateDocument(state.lastCommittedUrl, true);
                    return;
                }
                const currentIntent = state.activeIntent;
                lastSwappedIntent = currentIntent;
                finishPreferredColumns();

                if (state.phase === 'fetching') {
                    state.phase = 'swapping';
                    clearTimeout(state.delayTimer);
                    clearTimeout(state.longLoadTimer);
                    clearTimeout(state.timeoutTimer);
                    state.delayTimer = null;
                    state.longLoadTimer = null;
                    state.timeoutTimer = null;
                }

                // Livewire snapshots the outgoing HTML immediately after this
                // event. Never persist transient hidden/inert/loader DOM in Back.
                removePortalImmediately();
                unlockAllTargets();
                activeTableTrackers.forEach(tracker => {
                    tracker.destroy();
                    tracker.ctn.removeAttribute('aria-busy');
                    tracker.ctn.classList.remove('fi-ta-content-loading');
                });
                activeTableTrackers.clear();

                if (typeof event?.detail?.onSwap === 'function') {
                    event.detail.onSwap(() => {
                        syncNativeProgressSuppression();
                        beginPreferredColumns(currentIntent);
                    });
                }
            });

            const placePostNavigationFocus = (intent) => {
                if (! intent || intent.fromPath === intent.toPath) {
                    return;
                }
                const params = new URLSearchParams(window.location.search);
                if (intent.toPath === '/admin/admin-settings' && params.has('section')) {
                    return;
                }
                const active = document.activeElement;
                if (active && active !== document.body && active !== document.documentElement && active.matches?.('[autofocus], input, textarea, select')) {
                    return;
                }
                const container = getTargetContainer(intent.route?.scope || 'main');
                const heading = container?.querySelector('h1') || document.querySelector('main.fi-main h1');
                if (heading instanceof HTMLElement) {
                    if (! heading.hasAttribute('tabindex')) {
                        heading.setAttribute('tabindex', '-1');
                    }
                    heading.focus({ preventScroll: true });
                    return;
                }
                const main = document.getElementById('fi-main-content') || document.querySelector('main.fi-main');
                if (main instanceof HTMLElement) {
                    main.focus({ preventScroll: true });
                }
            };

            document.addEventListener('livewire:navigated', () => {
                if (isAuthQuarantined()) {
                    lockDeniedShell();
                    revalidateDocument(state.lastCommittedUrl, true);
                    return;
                }
                state.lastCommittedUrl = window.location.href;
                const currentTemplate = document.getElementById('admin-spa-skeleton-templates');
                const currentVersion = currentTemplate?.dataset.adminSkeletonVersion;
                if (currentVersion && currentVersion !== controllerVersion) {
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    reloadForNewController();
                    return;
                }
                const finishedIntent = lastSwappedIntent || state.activeIntent;
                lastSwappedIntent = null;

                state.activeIntent = null;
                state.triggerElement = null;
                queueMicrotask(syncNativeProgressSuppression);

                clearTimeout(state.delayTimer);
                clearTimeout(state.longLoadTimer);
                clearTimeout(state.timeoutTimer);
                state.delayTimer = null;
                state.longLoadTimer = null;
                state.timeoutTimer = null;

                unlockAllTargets();

                if (state.phase !== 'error') {
                    clearTimers();
                    removePortalImmediately();
                    state.phase = 'idle';
                    state.targetUrl = '';
                    state.route = null;
                    state.sessionExpired = false;
                }

                beginPreferredColumns(finishedIntent);
                placePostNavigationFocus(finishedIntent);
                cleanupDetachedTables();
                attachAllTables();
                attachComponentLoadingSlots(finishedIntent?.shownRegion || null);
            });

            // Keyboard protection while covered by loading overlay or recovery card.
            document.addEventListener('keydown', (event) => {
                if (isAuthQuarantined() && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    return;
                }
                const portal = document.getElementById(PORTAL_ID);
                if (! portal) {
                    return;
                }
                if (event.key === 'Escape' && state.phase === 'error') {
                    event.preventDefault();
                    if (!state.sessionExpired) dismissRecovery();
                    return;
                }
                const active = document.activeElement;
                if (state.phase === 'fetching') {
                    if (active === portal && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        return;
                    }
                    const locked = document.querySelector('[data-admin-skel-locked="true"]');
                    if (locked && active && locked.contains(active) && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }
                }
            }, true);

            window.addEventListener('offline', () => {
                if (state.phase === 'fetching') {
                    showRecovery(
                        state.targetUrl,
                        'Thiết bị đang ngoại tuyến. Hãy kết nối lại mạng rồi bấm Thử lại.',
                        {
                            badge: 'Ngoại tuyến',
                            title: 'Không có kết nối mạng',
                        }
                    );
                }
            });

            /* Native Filament loading: preserve the actual table, labels, controls
               and layout. Only record values/actions are masked in their own cells. */
            const observedTables = new WeakSet();
            const activeTableTrackers = new Set();

            const cleanupDetachedTables = () => {
                activeTableTrackers.forEach((tracker) => {
                    if (! tracker.ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                    }
                });
            };

            const attachTableObserver = (ctn) => {
                if (observedTables.has(ctn)) return;
                observedTables.add(ctn);

                const lockedRegions = new Map();
                let timer = null;
                const isTableBusy = () => (ctn.hasAttribute('aria-busy') && ctn.getAttribute('aria-busy') !== 'false')
                    || ctn.classList.contains('fi-ta-content-loading');

                const restoreRegions = () => {
                    lockedRegions.forEach((wasInert, region) => { region.inert = wasInert; });
                    lockedRegions.clear();
                };

                const removeMask = () => {
                    clearTimeout(timer);
                    timer = null;
                    restoreRegions();
                    delete ctn.dataset.adminTaSkel;
                };

                const syncRegions = () => {
                    const tableMain = ctn.closest('.fi-ta-main');
                    const regions = new Set([
                        ...ctn.querySelectorAll(':scope > .fi-ta-table > tbody, :scope > .fi-ta-content'),
                        ...tableMain?.querySelectorAll(':scope > .fi-ta-empty-state-ctn') || [],
                    ]);
                    lockedRegions.forEach((wasInert, region) => {
                        if (!regions.has(region)) {
                            region.inert = wasInert;
                            lockedRegions.delete(region);
                        }
                    });
                    regions.forEach(region => {
                        if (lockedRegions.has(region)) return;
                        if (region.contains(document.activeElement)) {
                            const control = ctn.closest('.fi-ta')?.querySelector('.fi-ta-search-field input, .fi-ta-header-toolbar button:not([disabled])');
                            if (control) control.focus({ preventScroll: true });
                            else if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
                        }
                        lockedRegions.set(region, region.inert);
                        region.inert = true;
                    });
                };

                const syncTableLoading = () => {
                    if (!ctn.isConnected) {
                        tracker.destroy();
                        activeTableTrackers.delete(tracker);
                        return;
                    }
                    if (!isTableBusy()) {
                        removeMask();
                        return;
                    }

                    syncRegions();
                    if (ctn.dataset.adminTaSkel === 'visible' || timer !== null) return;
                    timer = setTimeout(() => {
                        timer = null;
                        if (ctn.isConnected && isTableBusy()) {
                            ctn.dataset.adminTaSkel = 'visible';
                        }
                    }, TABLE_DELAY_MS);
                };

                const observer = new MutationObserver(syncTableLoading);
                observer.observe(ctn, {
                    attributes: true,
                    attributeFilter: ['aria-busy', 'class'],
                    childList: true,
                    subtree: true,
                });
                const tracker = {
                    ctn,
                    destroy: () => {
                        observer.disconnect();
                        removeMask();
                        observedTables.delete(ctn);
                    },
                };
                activeTableTrackers.add(tracker);
                syncTableLoading();
            };

            const attachAllTables = () => {
                cleanupDetachedTables();
                document.querySelectorAll('.fi-ta-content-ctn').forEach(attachTableObserver);
            };

            attachAllTables();
            attachComponentLoadingSlots();
            document.addEventListener('alpine:initialized', () => {
                attachAllTables();
                attachComponentLoadingSlots();
            }, { once: true });

            window.__shopeeAdminSkeleton = {
                version: controllerVersion,
                resolveRoute,
                showRecovery,
                cancelActiveNavigation: () => {
                    if (isAuthQuarantined()) return;
                    cancelActiveIntent();
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                hide: () => {
                    if (isAuthQuarantined()) return;
                    clearTimers();
                    removePortalImmediately();
                    unlockAllTargets();
                    state.phase = 'idle';
                },
                attachTables: attachAllTables,
                finishPreferredColumns,
                timing: { DELAY_MS, TABLE_DELAY_MS, LONG_LOAD_MS, TIMEOUT_MS },
            };
        })();
    </script>
    @endunless
@endif
