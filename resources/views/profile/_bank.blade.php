<section class="settings-card"><h3>Tài khoản nhận tiền</h3><p class="field-hint">Điền sẵn khi tạo lệnh rút tiền. Không ảnh hưởng các lệnh đã tạo.</p>
@if($user->hasBankInfo())<div class="settings-bank-preview"><x-ui-icon name="bank" /><div><strong>{{ \App\Support\VietnamBanks::labelFor($user->bank_code) }}</strong><p class="num-tabular">{{ \App\Services\WalletHistoryService::mask($user->bank_account_number) }}</p><p>{{ $user->bank_account_name }}</p></div></div>@else<p class="field-hint">Chưa lưu tài khoản ngân hàng.</p>@endif
@if(!$grants['bank'])<x-profile-reauth scope="bank" :user="$user" :google-enabled="$googleEnabled" :bot="$telegramBotUsername" />@else
    <p class="field-hint order-positive">Đã xác minh danh tính. Có thể thay đổi ngân hàng trong thời hạn xác minh.</p>
    <button type="button" class="btn btn-secondary" data-profile-bank-edit>{{ $user->hasBankInfo()?'Thay đổi tài khoản':'Thêm tài khoản ngân hàng' }}</button>
    <div data-profile-bank-form></div>
    @if($user->hasBankInfo())<form method="POST" action="{{ route('profile.bank.delete') }}" data-profile-form data-profile-dirty class="commerce-form">@csrf @method('DELETE')<label class="check-field"><input type="checkbox" name="confirmed" value="1" required> Tôi xác nhận xóa tài khoản mặc định, không xóa dữ liệu lệnh rút.</label><button type="submit" class="btn btn-secondary order-negative" disabled>Xóa tài khoản ngân hàng</button></form>@endif
@endif
</section>
