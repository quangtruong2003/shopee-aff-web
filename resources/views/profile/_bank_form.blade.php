<form action="{{ route('profile.bank.update') }}" method="POST" data-profile-form data-profile-dirty class="commerce-form">@csrf @method('PUT')
    <x-bank-selector :banks="$banks" name="bank_code" id="profile_bank_code" label="Ngân hàng nhận tiền" :selected="$user->bank_code" :required="true" />
    <p data-profile-error="bank_code" class="account-form-error" hidden></p>
    <div class="form-field"><label for="profile_bank_account_number">Số tài khoản</label><input id="profile_bank_account_number" name="bank_account_number" type="text" autocomplete="off" value="{{ $user->bank_account_number }}" class="field-input num-tabular" maxlength="40" required><p data-profile-error="bank_account_number" class="account-form-error" hidden></p></div>
    <div class="form-field"><label for="profile_bank_account_name">Tên chủ tài khoản</label><input id="profile_bank_account_name" name="bank_account_name" value="{{ $user->bank_account_name }}" data-ascii-uppercase autocomplete="off" maxlength="120" class="field-input" required><p data-profile-error="bank_account_name" class="account-form-error" hidden></p></div>
    <p class="field-hint">VietQR không xác minh quyền sở hữu tài khoản. Thông tin mới chỉ áp dụng cho các lệnh rút sau khi lưu.</p>
    <label class="check-field"><input type="checkbox" name="confirmed" value="1" required> Tôi đã kiểm tra ngân hàng, số tài khoản và tên người nhận.</label>
    <div class="settings-actions"><button class="btn btn-secondary" type="reset" disabled>Hủy thay đổi</button><button class="btn btn-primary" type="submit" disabled>Lưu thông tin ngân hàng</button></div>
</form>
