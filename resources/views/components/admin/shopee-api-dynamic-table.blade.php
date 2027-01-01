@props(['rows' => [], 'renderCell', 'target', 'hostKey', 'show'])

{{-- This is the actual dynamic response table, not a loading replica. Before a
     response exists no column keys are known, so no table is rendered. --}}
@if ($rows !== [])
    @php $keys = array_slice(array_keys($rows[0]), 0, 10); @endphp
    <div wire:key="{{ $hostKey }}" x-cloak x-show="{{ $show }}" class="alt-table-wrap overflow-x-auto">
        <table class="alt-table">
            <thead>
                <tr>
                    @foreach ($keys as $key)<th scope="col">{{ $key }}</th>@endforeach
                </tr>
            </thead>
            <tbody x-bind:aria-hidden="(checking || requestRejected) ? 'true' : null" x-bind:inert="checking || requestRejected">
                @foreach ($rows as $row)
                    <tr>
                        @foreach ($keys as $key)
                            <td class="text-xs">
                                <x-admin.pending-value :target="$target" :intrinsic-neutral="true" pending="checking" visible="showPending">{{ $renderCell($row[$key] ?? null) }}</x-admin.pending-value>
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
