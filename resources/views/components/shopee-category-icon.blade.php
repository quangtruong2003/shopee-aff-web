@props(['name'])
<svg {{ $attributes->class('sp-cat-svg') }} width="36" height="36" viewBox="0 0 40 40" fill="none" aria-hidden="true">
    @switch($name)
        @case('menswear')
            <path d="M14 9h12l6 6-4 4-2-2v14H14V17l-2 2-4-4 6-6Z" fill="#2563eb" />
            <path d="M16.5 9 20 13.5 23.5 9h-7Z" fill="#93c5fd" />
            <path d="M20 13.5V20" stroke="#dbeafe" stroke-width="1.6" stroke-linecap="round" />
            @break
        @case('phone')
            <rect x="12" y="6" width="16" height="28" rx="3.5" fill="#334155" />
            <rect x="14" y="9" width="12" height="20" rx="1.5" fill="#60a5fa" />
            <circle cx="20" cy="31.5" r="1.2" fill="#cbd5e1" />
            <path d="M17 15h6M17 18.5h4" stroke="#eff6ff" stroke-width="1.6" stroke-linecap="round" />
            @break
        @case('electronics')
            <rect x="6" y="9" width="28" height="18" rx="2.5" fill="#1e293b" />
            <rect x="8.5" y="11.5" width="23" height="13" rx="1" fill="#38bdf8" />
            <path d="M16 31h8M20 27v4" stroke="#475569" stroke-width="2.2" stroke-linecap="round" />
            <path d="M11 21l5-5 4 3 5-5 4 4" stroke="#e0f2fe" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
            @break
        @case('laptop')
            <rect x="9" y="9" width="22" height="15" rx="2" fill="#312e81" />
            <rect x="11" y="11" width="18" height="11" rx="1" fill="#818cf8" />
            <path d="M5 26.5h30l-2 3.5H7l-2-3.5Z" fill="#94a3b8" />
            <rect x="17" y="27.5" width="6" height="1.2" rx=".6" fill="#475569" />
            @break
        @case('camera')
            <path d="M15 11h10l2 3h5a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V16a2 2 0 0 1 2-2h5l2-3Z" fill="#374151" />
            <circle cx="20" cy="22" r="6" fill="#9ca3af" />
            <circle cx="20" cy="22" r="3.8" fill="#111827" />
            <circle cx="18.6" cy="20.6" r="1.2" fill="#f9fafb" />
            <circle cx="29" cy="17.5" r="1.2" fill="#f87171" />
            @break
        @case('watch')
            <rect x="16" y="5" width="8" height="8" rx="1.5" fill="#78350f" />
            <rect x="16" y="27" width="8" height="8" rx="1.5" fill="#78350f" />
            <circle cx="20" cy="20" r="9.5" fill="#f59e0b" />
            <circle cx="20" cy="20" r="7.5" fill="#fffbeb" />
            <path d="M20 15.5V20l3 2" stroke="#78350f" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
            @break
        @case('menshoes')
            <path d="M7 24c0-3 2-8 5-10l3 3c2 2 5 3 9 3 4 0 8 2 9 5v3H7v-4Z" fill="#1d4ed8" />
            <path d="M7 27h26v2.5a1.5 1.5 0 0 1-1.5 1.5h-23A1.5 1.5 0 0 1 7 29.5V27Z" fill="#e2e8f0" />
            <path d="M16 19l2.5 2M19.5 20.5l2 1.8" stroke="#bfdbfe" stroke-width="1.5" stroke-linecap="round" />
            @break
        @case('appliance')
            <path d="M12 13h14a3 3 0 0 1 3 3v13a3 3 0 0 1-3 3H12a3 3 0 0 1-3-3V16a3 3 0 0 1 3-3Z" fill="#0284c7" />
            <path d="M14 9h10l1.5 4h-13L14 9Z" fill="#0369a1" />
            <path d="M29 16h3a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-3" stroke="#0369a1" stroke-width="2.4" stroke-linecap="round" />
            <rect x="14" y="18" width="10" height="4" rx="1.5" fill="#bae6fd" />
            @break
        @case('sport')
            <circle cx="20" cy="20" r="12" fill="#f8fafc" stroke="#16a34a" stroke-width="2" />
            <polygon points="20,13 25,17 23,23 17,23 15,17" fill="#1e293b" />
            <path d="M20 8v5M29.5 15l-4.5 2M27 29l-4-6M13 29l4-6M10.5 15l4.5 2" stroke="#1e293b" stroke-width="1.5" />
            @break
        @case('vehicle')
            <path d="M9 24h22v-5l-4-6H14l-5 6v5Z" fill="#2563eb" />
            <path d="M15 15h10l2.5 4H12.5L15 15Z" fill="#bfdbfe" />
            <circle cx="13" cy="26.5" r="3.5" fill="#1e293b" />
            <circle cx="27" cy="26.5" r="3.5" fill="#1e293b" />
            <circle cx="13" cy="26.5" r="1.4" fill="#cbd5e1" />
            <circle cx="27" cy="26.5" r="1.4" fill="#cbd5e1" />
            @break
        @case('womenswear')
            <path d="M15 8h10l-1 8 6 15H10l6-15-1-8Z" fill="#f97316" />
            <path d="M17 8c.6 2.5 1.8 3.8 3 3.8S22.4 10.5 23 8" fill="#fed7aa" />
            <path d="M14.8 18h10.4" stroke="#ffedd5" stroke-width="1.6" stroke-linecap="round" />
            @break
        @case('baby')
            <rect x="14" y="14" width="12" height="17" rx="3" fill="#fbbf24" />
            <rect x="16" y="10" width="8" height="4" rx="1" fill="#f97316" />
            <path d="M18 10V7.5a2 2 0 0 1 4 0V10" fill="#fde68a" />
            <path d="M17 19h6M17 23h4M17 27h6" stroke="#fffbeb" stroke-width="1.6" stroke-linecap="round" />
            @break
        @case('home')
            <path d="M10 19h20v9a4 4 0 0 1-4 4H14a4 4 0 0 1-4-4v-9Z" fill="#ee4d2d" />
            <path d="M8 17.5a2 2 0 0 1 2-2h20a2 2 0 0 1 2 2V19H8v-1.5Z" fill="#dc2626" />
            <path d="M17 15.5v-2a3 3 0 0 1 6 0v2" stroke="#991b1b" stroke-width="2" stroke-linecap="round" />
            <path d="M7 22h3M30 22h3" stroke="#b91c1c" stroke-width="2.2" stroke-linecap="round" />
            @break
        @case('beauty')
            <rect x="10" y="22" width="8" height="11" rx="1.5" fill="#be185d" />
            <path d="M11.5 14.5 16.5 11v11h-5v-7.5Z" fill="#f43f5e" />
            <rect x="21" y="14" width="11" height="17" rx="2" fill="#fbcfe8" stroke="#db2777" stroke-width="1.4" />
            <circle cx="24.5" cy="19" r="1.8" fill="#f472b6" />
            <circle cx="28.5" cy="19" r="1.8" fill="#fb7185" />
            <circle cx="24.5" cy="24.5" r="1.8" fill="#fdba74" />
            <circle cx="28.5" cy="24.5" r="1.8" fill="#f43f5e" />
            @break
        @case('health')
            <rect x="11" y="12" width="18" height="20" rx="3" fill="#10b981" />
            <rect x="14" y="8" width="12" height="4" rx="1.5" fill="#047857" />
            <path d="M20 17v10M15 22h10" stroke="#ecfdf5" stroke-width="2.6" stroke-linecap="round" />
            @break
        @case('womenshoes')
            <path d="M9 28v-9c2 0 5 3 9 6 4 2.5 8 1.5 13 3v2H19l-7-4v2H9Z" fill="#ea580c" />
            <path d="M11 24v6" stroke="#9a3412" stroke-width="2.4" stroke-linecap="round" />
            <path d="M19 30h12" stroke="#fdba74" stroke-width="1.6" stroke-linecap="round" />
            @break
        @case('bag')
            <path d="M15 14v-2a5 5 0 0 1 10 0v2" stroke="#c2410c" stroke-width="2.2" stroke-linecap="round" />
            <path d="M9 14h22l2 16a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2l2-16Z" fill="#ea580c" />
            <rect x="17" y="19" width="6" height="4" rx="1.2" fill="#fed7aa" />
            @break
        @case('jewelry')
            <polygon points="20,9 29,17 20,31 11,17" fill="#f59e0b" />
            <polygon points="20,9 24.5,17 20,31 15.5,17" fill="#fde68a" />
            <path d="M11 17h18" stroke="#b45309" stroke-width="1.3" />
            @break
        @case('grocery')
            <rect x="10" y="10" width="20" height="22" rx="2.5" fill="#92400e" />
            <path d="M10 17h20M10 24h20M17 10v22M23 10v22" stroke="#d97706" stroke-width="1.3" />
            <rect x="12" y="12" width="4" height="3.5" rx=".8" fill="#b45309" />
            <rect x="24" y="19" width="4" height="3.5" rx=".8" fill="#b45309" />
            @break
        @case('book')
            <path d="M11 8h16a2 2 0 0 1 2 2v20a2 2 0 0 1-2 2H11a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2Z" fill="#dc2626" />
            <rect x="13" y="8" width="2.5" height="24" fill="#991b1b" />
            <rect x="18" y="13" width="7" height="4" rx=".8" fill="#fecaca" />
            <path d="M18 21h7M18 24.5h5" stroke="#fee2e2" stroke-width="1.5" stroke-linecap="round" />
            @break
        @default
            <circle cx="20" cy="20" r="10" fill="#ee4d2d" />
    @endswitch
</svg>
