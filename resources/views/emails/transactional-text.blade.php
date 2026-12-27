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
Email thông báo tự động từ {!! $siteName !!}.
