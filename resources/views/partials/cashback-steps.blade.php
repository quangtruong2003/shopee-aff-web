@foreach ($steps as [$step, $description])
    <li class="sp-step-card">
        <span class="step-index" aria-hidden="true">{{ $loop->iteration }}</span>
        <div><h3>{{ $step }}</h3><p>{{ $description }}</p></div>
    </li>
@endforeach
