@props(['id', 'name', 'label', 'type' => 'text', 'autocomplete', 'hint' => null])

<div class="form-field" @if($errors->has($name)) data-invalid="true" @endif>
    <label for="{{ $id }}">{{ $label }}</label>
    <input
        id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}"
        @if($type !== 'password') value="{{ old($name) }}" @endif
        class="field-input" required aria-invalid="{{ $errors->has($name) ? 'true' : 'false' }}"
        @if($errors->has($name)) aria-describedby="{{ $id }}_error"
        @elseif($hint) aria-describedby="{{ $id }}_hint" @endif
    />
    @error($name)
        <p id="{{ $id }}_error" class="account-form-error" role="alert">{{ $message }}</p>
    @else
        @if($hint)
            <p id="{{ $id }}_hint" class="field-hint">{{ $hint }}</p>
        @endif
    @enderror
</div>
