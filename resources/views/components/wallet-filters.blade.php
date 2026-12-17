@props(['filters'=>['tab'=>'ledger','q'=>'','type'=>'all','bucket'=>'all','status'=>'all','range'=>'all','from'=>null,'to'=>null],'types'=>null,'skeleton'=>false])
@php
    $tab = $filters['tab'];
    $typeOptions = is_array($types) && $types !== []
        ? $types
        : (method_exists(\App\Services\WalletHistoryService::class, 'availableTypesFor')
            ? app(\App\Services\WalletHistoryService::class)->availableTypesFor(auth()->user())
            : \App\Services\WalletHistoryService::TYPES);
@endphp
<form action="{{ route('wallet.index') }}" class="wallet-filter-form" method="GET" @if(!$skeleton) data-wallet-filter @endif>
    <input type="hidden" name="tab" value="{{ $tab }}">
    <div class="order-search"><x-ui-icon name="search" /><input class="field-input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Tìm mã lệnh hoặc mã đơn..." aria-label="Tìm mã lệnh hoặc mã đơn" maxlength="100" @disabled($skeleton)></div>
    @if($tab === 'ledger')
    <select class="field-input" name="type" aria-label="Loại giao dịch" @disabled($skeleton)>@foreach($typeOptions as $key=>$label)<option value="{{ $key }}" @selected($filters['type']===$key)>{{ $label }}</option>@endforeach</select>
    <select class="field-input" name="bucket" aria-label="Loại số dư" @disabled($skeleton)>@foreach(['all'=>'Mọi loại số dư','available'=>'Khả dụng','pending'=>'Chờ duyệt'] as $key=>$label)<option value="{{ $key }}" @selected($filters['bucket']===$key)>{{ $label }}</option>@endforeach</select>
    @else<select class="field-input" name="status" aria-label="Trạng thái lệnh rút" @disabled($skeleton)>@foreach(\App\Services\WalletHistoryService::STATUSES as $key=>$label)<option value="{{ $key }}" @selected($filters['status']===$key)>{{ $label }}</option>@endforeach</select>@endif
    <select class="field-input" name="range" aria-label="Khoảng thời gian" @disabled($skeleton)>@foreach(['all'=>'Mọi thời gian','7'=>'7 ngày qua','30'=>'30 ngày qua','90'=>'90 ngày qua','custom'=>'Tùy chỉnh'] as $key=>$label)<option value="{{ $key }}" @selected($filters['range']===(string)$key)>{{ $label }}</option>@endforeach</select>
    <button type="submit" class="btn btn-secondary" @disabled($skeleton)>Tìm</button>
    <div class="order-date-fields" @if($filters['range']!=='custom') hidden @endif><label>Từ ngày<input type="date" class="field-input" name="from" value="{{ $filters['from'] }}" @disabled($skeleton || $filters['range']!=='custom')></label><label>Đến ngày<input type="date" class="field-input" name="to" value="{{ $filters['to'] }}" @disabled($skeleton || $filters['range']!=='custom')></label><button type="submit" class="btn btn-secondary order-date-apply" @disabled($skeleton)>Áp dụng</button></div>
</form>
