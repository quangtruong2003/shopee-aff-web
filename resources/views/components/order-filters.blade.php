@props(['filters' => ['q'=>'','status'=>'all','range'=>'all','sort'=>'new','from'=>null,'to'=>null], 'skeleton' => false])
<form action="{{ route('orders.index') }}" method="GET" class="order-filters" @if(!$skeleton) data-order-filter-form @endif>
    <input type="hidden" name="status" value="{{ $filters['status'] }}">
    <div class="order-filter-search-row">
        <div class="order-search"><x-ui-icon name="search" /><input type="search" name="q" value="{{ $filters['q'] }}" class="field-input" placeholder="Tìm mã đơn hoặc tên sản phẩm..." aria-label="Tìm mã đơn hoặc tên sản phẩm" maxlength="100" @disabled($skeleton)></div>
        <button type="submit" class="btn btn-secondary" @disabled($skeleton)>Tìm</button>
    </div>
    <select name="range" class="field-input" aria-label="Khoảng thời gian" @disabled($skeleton)>@foreach(['all'=>'Mọi thời gian','7'=>'7 ngày qua','30'=>'30 ngày qua','90'=>'90 ngày qua','custom'=>'Tùy chỉnh'] as $key=>$label)<option value="{{ $key }}" @selected($filters['range'] === (string)$key)>{{ $label }}</option>@endforeach</select>
    <select name="sort" class="field-input" aria-label="Sắp xếp đơn hàng" @disabled($skeleton)>@foreach(['new'=>'Mới nhất','old'=>'Cũ nhất','high'=>'Tiền hoàn cao nhất','low'=>'Tiền hoàn thấp nhất'] as $key=>$label)<option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>@endforeach</select>
    <div class="order-date-fields" @if($filters['range'] !== 'custom') hidden @endif><label>Từ ngày <input class="field-input" type="date" name="from" value="{{ $filters['from'] }}" @disabled($skeleton || $filters['range'] !== 'custom')></label><label>Đến ngày <input class="field-input" type="date" name="to" value="{{ $filters['to'] }}" @disabled($skeleton || $filters['range'] !== 'custom')></label><button type="submit" class="btn btn-secondary order-date-apply" @disabled($skeleton)>Áp dụng</button></div>
</form>
