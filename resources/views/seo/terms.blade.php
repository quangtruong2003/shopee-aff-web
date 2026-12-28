@extends('layouts.app')
@section('title', 'Điều khoản sử dụng Hoàn Tiền Mua Sắm')
@section('description', 'Thông tin dưới đây giải thích phạm vi dịch vụ hiện tại; điều khoản đầy đủ cần được đơn vị vận hành xác nhận.')
@section('content')
<article class="mx-auto max-w-3xl space-y-6">
    <header class="space-y-3 border-b border-[var(--border)] pb-5">
        <h1 class="page-title">Thông tin điều khoản sử dụng</h1>
        <p class="page-description">Thông tin dưới đây giải thích phạm vi dịch vụ hiện tại; điều khoản đầy đủ cần được đơn vị vận hành xác nhận.</p>
    </header>
    <section class="space-y-3">
        <h2 class="section-title">Phạm vi dịch vụ</h2>
        <p class="legal-paragraph">Nền tảng cung cấp công cụ hỗ trợ mua sắm và theo dõi hoàn tiền, không trực tiếp bán hàng. Giá, vận chuyển, đổi trả và giao dịch mua hàng thuộc quy trình của sàn đối tác và nhà bán hàng.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Hoàn tiền</h2>
        <p class="legal-paragraph">Khoản hoàn phụ thuộc việc ghi nhận, xác nhận và đối soát đơn đủ điều kiện. Xem <a class="text-link" href="{{ route('seo.cashback-policy') }}">điều kiện hoàn tiền</a> trước khi sử dụng.</p>
    </section>
</article>
@endsection
