{!! $heading !!}

@if (! empty($greeting))
{!! $greeting !!}

@endif
@foreach ($lines as $line)
{!! $line !!}

@endforeach
@if (! empty($actionLabel) && ! empty($actionUrl))
{!! $actionLabel !!}: {!! $actionUrl !!}

@endif
@if (! empty($outro))
{!! $outro !!}

@endif
--
Email được gửi tự động từ {!! $siteName !!}. Vui lòng không trả lời trực tiếp email này.
