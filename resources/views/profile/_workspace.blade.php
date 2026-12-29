@php
    $items = ['personal'=>['Hồ sơ cá nhân','Tên hiển thị, email và mã theo dõi','account'],'security'=>['Bảo mật','Mật khẩu và phương thức đăng nhập','shield'],'bank'=>['Tài khoản ngân hàng','Thông tin nhận tiền hoàn','bank'],'connections'=>['Tài khoản liên kết','Google và Telegram','link']];
    $active = $section === 'overview' ? 'personal' : $section;
@endphp
<div class="profile-workspace settings-workspace" data-profile-section="{{ $section }}">
    <aside class="settings-sidebar">
        <div class="settings-identity"><x-user-avatar :user="$user" class="settings-avatar" /><div><strong>{{ $user->name }}</strong><p>{{ $user->email ?: ($user->telegram_username ? '@'.$user->telegram_username : 'Chưa thiết lập email') }}</p></div></div>
        <nav class="settings-nav" aria-label="Cài đặt tài khoản">
            @foreach($items as $key=>$item)
                <a href="{{ route('profile.edit',['section'=>$key]) }}" data-profile-nav @if($active===$key) aria-current="page" @endif><span class="settings-nav-icon" aria-hidden="true"><x-ui-icon :name="$item[2]" /></span><span><strong>{{ $item[0] }}</strong><small>{{ $item[1] }}</small></span><x-ui-icon name="arrow" class="settings-nav-arrow" /></a>
            @endforeach
        </nav>
        <div class="settings-logout"><button type="button" class="btn btn-ghost" data-open-logout-dialog aria-haspopup="dialog" aria-controls="header-logout-dialog"><x-ui-icon name="logout" /> Đăng xuất</button></div>
    </aside>
    <section class="settings-content" aria-labelledby="settings-section-heading">
        <a href="{{ route('profile.edit') }}" data-profile-nav class="settings-back text-link">← Tất cả cài đặt</a>
        <header class="settings-section-heading"><h2 id="settings-section-heading">{{ $items[$active][0] }}</h2><p>{{ $items[$active][1] }}</p></header>
        @include('profile._'.$active)
    </section>
</div>
