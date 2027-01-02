@php
    /** @var \App\Filament\Support\AdminLoadingRegion $region */
@endphp

<div {{ (new \Illuminate\View\ComponentAttributeBag($region->slotAttributes()))->class('admin-component-loading-slot') }} aria-hidden="true" inert></div>
