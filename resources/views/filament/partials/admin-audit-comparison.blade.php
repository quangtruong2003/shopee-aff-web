@php
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $before = is_array($before) ? $before : [];
    $after = is_array($after) ? $after : [];
    $changes = [];
    $visited = 0;
    $truncated = false;
    $maxRows = 50;
    $maxDepth = 4;
    $valueLabel = static function (bool $exists, mixed $value) use ($flags): string {
        if (! $exists) {
            return 'Không có trường này';
        }
        if (is_array($value)) {
            return count($value).' phần tử · xem JSON';
        }
        $encoded = json_encode($value, $flags);
        return is_string($encoded) ? \Illuminate\Support\Str::limit($encoded, 180, '… · xem JSON') : '—';
    };
    $compare = static function (array $old, array $new, array $parent = []) use (&$compare, &$changes, &$visited, &$truncated, $maxRows, $maxDepth, $valueLabel): void {
        foreach ($old + $new as $key => $unused) {
            if ($visited++ >= 500 || count($changes) >= $maxRows) {
                $truncated = true;
                return;
            }
            $hasOld = array_key_exists($key, $old);
            $hasNew = array_key_exists($key, $new);
            $oldValue = $old[$key] ?? null;
            $newValue = $new[$key] ?? null;
            if ($hasOld && $hasNew && $oldValue === $newValue) {
                continue;
            }
            $path = [...$parent, $key];
            if (count($path) < $maxDepth && is_array($oldValue) && is_array($newValue)) {
                $compare($oldValue, $newValue, $path);
                if ($truncated) {
                    return;
                }
                continue;
            }
            $changes[] = [
                'path' => $path,
                'kind' => ! $hasOld ? 'Thêm' : (! $hasNew ? 'Bỏ' : 'Thay đổi'),
                'before' => $valueLabel($hasOld, $oldValue),
                'after' => $valueLabel($hasNew, $newValue),
                'nested' => is_array($oldValue) && is_array($newValue),
            ];
        }
    };
    $compare($before, $after);
    $pathLabel = static function (array $path) use ($flags): string {
        $first = array_shift($path);
        return (string) $first.implode('', array_map(static fn (int|string $key): string => '['.json_encode($key, $flags).']', $path));
    };
    $labels = ['status' => 'Trạng thái', 'reason' => 'Lý do', 'amount_vnd' => 'Số tiền (VND)'];
@endphp
<div class="admin-audit-comparison">
    @if ($changes !== [])
        <p class="admin-audit-comparison__summary"><strong>{{ $truncated ? 'Hiển thị ' : '' }}{{ count($changes) }} trường khác nhau</strong> giữa hai bản ghi.@if ($truncated) (Xem JSON để đọc đủ.)@endif</p>
        <table class="admin-audit-comparison__table">
            <caption class="fi-sr-only">Giá trị trước và sau theo từng trường</caption>
            <thead><tr><th scope="col">Trường</th><th scope="col">Trước</th><th scope="col">Sau</th></tr></thead>
            <tbody>
            @foreach ($changes as $change)
                @php
                    $path = $change['path'];
                    $label = count($path) === 1 ? ($labels[$path[0]] ?? null) : null;
                @endphp
                <tr>
                    <th scope="row">
                        <span>{{ $label ?? $pathLabel($path) }}</span>
                        @if ($label !== null)<code>{{ $pathLabel($path) }}</code>@endif
                        @if ($change['kind'] !== 'Thay đổi')<small>{{ $change['kind'] }}</small>@endif
                        @if ($change['nested'])<small>Có khác biệt bên trong · xem JSON</small>@endif
                    </th>
                    <td><span class="admin-audit-comparison__mobile-label" aria-hidden="true">Trước</span><code>{{ $change['before'] }}</code></td>
                    <td><span class="admin-audit-comparison__mobile-label" aria-hidden="true">Sau</span><code>{{ $change['after'] }}</code></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @elseif ($truncated)
        <p class="admin-audit-comparison__summary">Vượt giới hạn xem trước; mở dữ liệu JSON để kiểm tra đầy đủ.</p>
    @else
        <p class="admin-audit-comparison__summary">{{ $before === [] && $after === [] ? 'Bản ghi không lưu giá trị trước hoặc sau.' : 'Không có khác biệt hiển thị giữa các giá trị được lưu.' }}</p>
    @endif
    @if ($before !== [] || $after !== [])
        <details class="admin-audit-comparison__source">
            <summary>Xem dữ liệu đã lưu (JSON)</summary>
            <p>Giá trị đã che được giữ nguyên; không thể suy ra nội dung gốc.</p>
            @foreach (['Trước thay đổi' => $before, 'Sau thay đổi' => $after] as $label => $values)
                <strong>{{ $label }}</strong>
                <pre>{{ $values === [] ? 'Không có dữ liệu' : json_encode($values, $flags | JSON_PRETTY_PRINT) }}</pre>
            @endforeach
        </details>
    @endif
</div>
