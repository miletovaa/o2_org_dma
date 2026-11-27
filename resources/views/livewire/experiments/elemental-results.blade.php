@php
    // Four significant digits, no scientific notation — values span ~0.01 to ~10^6 ng/g.
    $fmt = function (?float $v): string {
        if ($v === null) {
            return '—';
        }
        if ($v == 0.0) {
            return '0';
        }
        $decimals = (int) max(0, min(6, 3 - floor(log10(abs($v)))));

        return number_format($v, $decimals, '.', '');
    };
    $sortIcon = fn (string $col) => $sortBy === $col ? ($sortDir === 'asc' ? '▲' : '▼') : '';
    $statRows = [
        'n' => 'n (≥ LOD)',
        'mean' => 'Mean',
        'sd' => 'SD',
        'min' => 'Min',
        'max' => 'Max',
        'below_lod' => 'n < LOD',
        'corrupted' => 'n corrupted',
    ];
@endphp

<div class="max-w-full mx-auto px-4 py-8 space-y-6">
    <div class="flex items-start justify-between gap-4 max-w-6xl">
        <div>
            <a href="{{ route('experiments.show', $experiment) }}" wire:navigate class="text-sm text-gray-500 hover:underline">← Back to {{ $experiment->name }}</a>
            <h1 class="text-2xl font-semibold mt-1">Elemental composition — results overview</h1>
            <p class="text-sm text-gray-500 mt-1">
                {{ $totalRuns }} sample run(s) · {{ $columns->count() }} element(s).
                Values below the run's LOD (grey) and values flagged corrupted (red, struck through) are left out of the statistics.
            </p>
        </div>
        <a href="{{ route('experiment-records.import-elemental-composition', $experiment) }}" wire:navigate class="border border-gray-300 text-gray-700 px-4 py-2 rounded-lg text-sm whitespace-nowrap hover:bg-gray-50 shrink-0">
            Import Elemental Composition
        </a>
    </div>

    @if($columns->isEmpty())
        <div class="bg-white shadow rounded-2xl px-6 py-10 text-sm text-gray-400 max-w-6xl">
            No elemental composition results in this experiment yet.
        </div>
    @else
        <div class="flex flex-wrap items-center gap-4">
            <input
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Filter by sample ID…"
                class="border border-gray-300 rounded-lg px-3 py-2 text-sm w-64"
            >
            <label class="flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" wire:model.live="maskBelowLod" class="rounded border-gray-300">
                Show values below LOD as “&lt; LOD”
            </label>
        </div>

        <div class="bg-white shadow rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="text-sm border-collapse">
                    <thead class="bg-gray-50 border-b text-gray-600">
                        <tr>
                            <th class="sticky left-0 z-10 bg-gray-50 p-3 text-left font-medium whitespace-nowrap border-r">
                                <button wire:click="sort('sample')" class="hover:text-gray-900">Sample {{ $sortIcon('sample') }}</button>
                            </th>
                            <th class="p-3 text-left font-medium whitespace-nowrap">
                                <button wire:click="sort('date')" class="hover:text-gray-900">Date {{ $sortIcon('date') }}</button>
                            </th>
                            @foreach($columns as $column)
                                <th class="p-3 text-right font-medium whitespace-nowrap" wire:key="col-{{ $column['key'] }}">
                                    <button wire:click="sort(@js($column['key']))" class="hover:text-gray-900">
                                        {{ $column['symbol'] }} {{ $sortIcon($column['key']) }}
                                    </button>
                                    @if($column['unit'])
                                        <div class="text-[11px] font-normal text-gray-400">{{ $column['unit'] }}</div>
                                    @endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($rows as $row)
                            @php($url = route('experiment-records.show', [$experiment, $row['record_id']]))
                            <tr wire:key="row-{{ $row['key'] }}" class="group hover:bg-gray-50">
                                <td class="sticky left-0 z-10 bg-white group-hover:bg-gray-50 p-3 font-medium whitespace-nowrap border-r">
                                    <a href="{{ $url }}" wire:navigate class="text-gray-900 hover:underline">{{ $row['sample_label'] }}</a>
                                </td>
                                <td class="p-3 text-gray-500 whitespace-nowrap">{{ $row['performed_at']?->format('Y-m-d') ?? '—' }}</td>
                                @foreach($columns as $key => $column)
                                    @php($cell = $row['cells'][$key] ?? null)
                                    @if(!$cell)
                                        <td class="p-3 text-right text-gray-300">—</td>
                                    @elseif($cell['corrupted'])
                                        <td class="p-3 text-right text-red-500 line-through tabular-nums whitespace-nowrap" title="Flagged corrupted">
                                            {{ $cell['numeric'] !== null ? $fmt($cell['numeric']) : $cell['raw'] }}
                                        </td>
                                    @elseif($cell['below_lod'])
                                        <td class="p-3 text-right text-gray-400 tabular-nums whitespace-nowrap" title="Below LOD{{ $cell['lod'] !== null ? ' ('.$fmt($cell['lod']).')' : '' }}">
                                            @if($maskBelowLod)
                                                &lt; LOD
                                            @else
                                                {{ $cell['numeric'] !== null ? $fmt($cell['numeric']) : $cell['raw'] }}
                                            @endif
                                        </td>
                                    @else
                                        <td class="p-3 text-right text-gray-900 tabular-nums whitespace-nowrap">
                                            {{ $cell['numeric'] !== null ? $fmt($cell['numeric']) : $cell['raw'] }}
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $columns->count() + 2 }}" class="p-6 text-sm text-gray-400">No samples match “{{ $search }}”.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-gray-50 border-t-2 border-gray-200 text-gray-600">
                        @foreach($statRows as $stat => $label)
                            <tr>
                                <th class="sticky left-0 z-10 bg-gray-50 px-3 py-2 text-left font-medium whitespace-nowrap border-r">{{ $label }}</th>
                                <td class="px-3 py-2"></td>
                                @foreach($columns as $key => $column)
                                    @php($value = $stats[$key][$stat])
                                    <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">
                                        @if(in_array($stat, ['n', 'below_lod', 'corrupted'], true))
                                            {{ $value }}
                                        @else
                                            {{ $fmt($value) }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tfoot>
                </table>
            </div>
        </div>
        <p class="text-xs text-gray-400">Statistics cover all runs in the experiment, regardless of the sample filter.</p>
    @endif
</div>
