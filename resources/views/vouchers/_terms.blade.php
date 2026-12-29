@php
    $normalize = static fn (string $text): string => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish(trim($text, " -.,:")));
    $knownTerms = array_map($normalize, [
        $shop ?? '', $ticketTitle, $summary, $minimum ?? '',
        $ticketTitle.' cho '.$minimum, $ticketTitle.' '.$minimum,
        $summary.' cho '.$minimum, $summary.' '.$minimum,
    ]);
    $terms = [];
    foreach ([$voucher['title'], ...explode(' · ', $voucher['description'] ?? '')] as $term) {
        if ($shop) {
            $term = preg_replace('/^(?:\['.preg_quote($shop, '/').'\]\s*[-–:]?\s*)+/iu', '', $term);
        }
        $key = $normalize($term);
        if ($key === '' || trim((string) $term) === '') {
            continue;
        }
        if (! in_array($key, $knownTerms, true)) {
            $terms[$key] = $term;
        }
    }
    $minimumValue = $minimum ? preg_replace('/^đơn(?: hàng)?\s+(?:tối thiểu|từ)\s*[: ]*/iu', '', $minimum) : null;
    $facts = [
        'Mã voucher' => $voucher['code'] ?: ($noCodeRequired ? 'Không cần mã (theo nguồn)' : null),
        'Đơn tối thiểu' => $minimumValue,
        'Bắt đầu' => $startTime,
        'Hết hạn' => $endTime,
        'Nguồn' => $voucher['source'] === 'accesstrade' ? 'ACCESSTRADE' : 'AddLiveTag',
    ];
@endphp
<div class="voucher-terms-body">
    <div class="voucher-terms-offer">
        <span>{{ $shop ?: $label }}</span>
        <p>{{ $ticketTitle }}</p>
    </div>
    <dl class="voucher-terms-facts">
        @foreach (array_filter($facts, fn ($value) => filled($value)) as $name => $value)
            <div>
                <dt>{{ $name }}</dt>
                <dd class="num-tabular">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
    @if ($terms)
        <section class="voucher-terms-extra">
            <h3>Điều kiện bổ sung</h3>
            @foreach ($terms as $term)
                <p>{{ $term }}</p>
            @endforeach
        </section>
    @endif
    <p class="voucher-terms-note">Kiểm tra điều kiện áp dụng và lượt sử dụng trên sàn đối tác trước khi đặt hàng.</p>
</div>
