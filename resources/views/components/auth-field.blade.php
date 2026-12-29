@props(['id','name','label','type'=>'text','autocomplete'=>'off','hint'=>null,'value'=>null,'newPassword'=>false,'shell'=>false])
@php
    $error = $shell ? null : $errors->first($name);
    if(!$shell && $name === 'password_confirmation' && !$error && str_contains((string)$errors->first('password'),'khớp')) $error=$errors->first('password');
    if($name === 'password' && str_contains((string)$error,'khớp')) $error=null;
    $describedBy = trim($id.'_error'.($hint ? ' '.$id.'_hint' : ''));
@endphp
<div class="form-field auth-field" data-auth-field="{{ $name }}" @if($error) data-invalid="true" @endif>
    <label for="{{ $id }}">{{ $label }}</label>
    <div class="auth-input-wrap">
        <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}" @if($type!=='password') value="{{ $shell ? '' : old($name,$value) }}" @endif
            class="field-input" @if($shell) disabled @endif required aria-invalid="{{ $error?'true':'false' }}" aria-describedby="{{ $describedBy }}"
            @if($type==='email') maxlength="255" autocapitalize="none" spellcheck="false" @elseif($name==='name') minlength="2" maxlength="100" @elseif($newPassword) data-new-password @endif
            @if($type==='password') data-auth-password @endif />
        @if($type==='password')<button type="button" class="auth-password-toggle btn btn-ghost" data-auth-toggle @if($shell) disabled @endif aria-label="Hiện {{ mb_strtolower($label) }}" aria-pressed="false"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/><path data-eye-slash hidden d="M3 3 21 21"/></svg></button>@endif
    </div>
    <p id="{{ $id }}_error" data-auth-error class="account-form-error" @if(!$error) hidden @endif aria-live="polite">{{ $error }}</p>
    @if($hint)<p id="{{ $id }}_hint" class="field-hint">{{ $hint }}</p>@endif
    @if($newPassword)
        <div class="auth-strength" data-auth-strength hidden>
            <div class="auth-strength-track" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
            <p data-strength-label class="field-hint"></p>
            <p class="field-hint auth-strength-rule" data-strength-length><x-ui-icon name="check" class="auth-rule-pass" /><span class="auth-rule-idle" aria-hidden="true"></span><span>Tối thiểu 8 ký tự.</span></p>
            <p class="field-hint auth-strength-rule" data-strength-bytes><x-ui-icon name="check" class="auth-rule-pass" /><span class="auth-rule-idle" aria-hidden="true"></span><span>Tối đa 72 byte (trong giới hạn mã hóa).</span></p>
            <p class="field-hint auth-strength-rule" data-strength-common><x-ui-icon name="check" class="auth-rule-pass" /><span class="auth-rule-idle" aria-hidden="true"></span><span>Không dùng mật khẩu phổ biến hoặc chuỗi lặp.</span></p>
        </div>
    @endif
    @if($name==='password_confirmation')<p class="field-hint order-positive" data-auth-match hidden>Mật khẩu xác nhận trùng khớp.</p>@endif
</div>
