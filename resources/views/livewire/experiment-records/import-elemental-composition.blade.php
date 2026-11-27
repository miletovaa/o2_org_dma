@php
    // Four significant digits, no scientific notation — same as the results overview.
    $fmt = function ($v) {
        $f = \App\Services\ElementalOutlierDetector::toFloat($v);
        if ($f === null) {
            return $v === null || $v === '' ? '—' : (string) $v;
        }
        if ($f == 0.0) {
            return '0';
        }

        return number_format($f, (int) max(0, min(6, 3 - floor(log10(abs($f))))), '.', '');
    };
@endphp

<div class="max-w-6xl mx-auto px-4 py-8 space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-semibold">Import Elemental Composition Results</h1>
            <p class="text-sm text-gray-500 mt-1">Experiment: {{ $experiment->name }}</p>
        </div>
        <a href="{{ route('experiments.show', $experiment) }}" wire:navigate class="text-sm text-gray-500 hover:underline">Back to experiment</a>
    </div>

    {{-- Step indicator --}}
    <ol class="flex items-center gap-2 text-xs font-medium">
        @foreach(['upload' => '1. Upload', 'preview' => '2. Review & flag', 'done' => '3. Imported'] as $key => $label)
            <li class="px-3 py-1 rounded-full {{ $step === $key ? 'bg-black text-white' : 'bg-gray-100 text-gray-500' }}">{{ $label }}</li>
        @endforeach
    </ol>

    {{-- STEP 1: upload --}}
    @if($step === 'upload')
        <div class="bg-white shadow rounded-2xl p-6 space-y-4">
            <p class="text-sm text-gray-600">
                Upload one or more ICP-MS multi-element analysis reports (up to {{ \App\Livewire\ExperimentRecords\ImportElementalComposition::MAX_FILES }} files;
                each one sheet: a per-element QC header, one or more reference-standard blocks, then a per-sample results table).
                Each sample row must match an existing sample's lab sample ID or external ID.
            </p>
            <p class="text-sm text-gray-600">
                Nothing is saved yet: you'll first see every value in a preview, with statistical outliers highlighted, and can flag
                values as <span class="font-medium text-red-600">corrupted</span>. Flagged values are stored but kept out of the results statistics.
                For every matched sample this creates one Analysis — elemental composition record (with the run's QC/standards data)
                and one Result — elemental composition record per element.
            </p>

            <form wire:submit="preview" class="space-y-4">
                <div>
                    <input type="file" wire:model="files" multiple accept=".csv,.txt,.xlsx,.xls" class="text-sm">
                    @error('files') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    @error('files.*') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    <div wire:loading wire:target="files" class="text-xs text-gray-500 mt-1">Uploading…</div>
                </div>

                @if(count($files) > 0)
                    <ul class="divide-y divide-gray-100 border rounded-lg text-sm">
                        @foreach($files as $i => $file)
                            <li class="flex items-center justify-between px-3 py-2" wire:key="file-{{ $i }}-{{ $file->getFilename() }}">
                                <span class="text-gray-800 truncate">{{ $file->getClientOriginalName() }}</span>
                                <button type="button" wire:click="removeFile({{ $i }})" class="text-xs text-gray-500 hover:text-red-600">Remove</button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <div class="max-w-xs">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Performed by</label>
                    <select wire:model="performedBy" class="w-full border px-3 py-2 rounded-lg text-sm focus:outline-none focus:ring focus:ring-blue-200">
                        <option value="">Select…</option>
                        @foreach($users as $user)
                            <option value="{{ $user->id }}">{{ $user->name }}</option>
                        @endforeach
                    </select>
                </div>

                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="preview,files"
                    class="bg-black text-white px-5 py-2 rounded-lg text-sm hover:opacity-90 disabled:opacity-50"
                >
                    <span wire:loading.remove wire:target="preview">Preview</span>
                    <span wire:loading wire:target="preview">Reading files…</span>
                </button>
            </form>
        </div>
    @endif

    {{-- STEP 2: preview --}}
    @if($step === 'preview')
        <div class="bg-white shadow rounded-2xl p-6 space-y-4">
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-4 text-sm">
                <div><div class="text-gray-500">Files</div><div class="text-lg font-semibold">{{ count($parsed) }}</div></div>
                <div><div class="text-gray-500">Matched samples</div><div class="text-lg font-semibold">{{ $sampleCount }}</div></div>
                <div><div class="text-gray-500">Rows with errors</div><div class="text-lg font-semibold {{ $errorCount ? 'text-red-600' : '' }}">{{ $errorCount }}</div></div>
                <div><div class="text-gray-500">Outliers detected</div><div class="text-lg font-semibold {{ count($outliers) ? 'text-amber-600' : '' }}">{{ count($outliers) }}</div></div>
                <div><div class="text-gray-500">Flagged corrupted</div><div class="text-lg font-semibold {{ $flaggedCount ? 'text-red-600' : '' }}">{{ $flaggedCount }}</div></div>
            </div>

            <p class="text-xs text-gray-500">
                Outliers: robust z-score per element across all files (|z| &gt; {{ \App\Services\ElementalOutlierDetector::THRESHOLD }},
                from median and MAD; below-LOD values and elements with fewer than {{ \App\Services\ElementalOutlierDetector::MIN_VALUES }} values are not checked).
                Click any value to flag or unflag it as corrupted.
            </p>

            <div class="flex flex-wrap items-center gap-2">
                <button wire:click="flagAllOutliers" @disabled(count($outliers) === 0) class="border border-amber-300 text-amber-800 bg-amber-50 px-4 py-2 rounded-lg text-sm hover:bg-amber-100 disabled:opacity-50">
                    Flag all outliers as corrupted
                </button>
                <button wire:click="clearFlags" @disabled($flaggedCount === 0) class="border border-gray-300 text-gray-700 px-4 py-2 rounded-lg text-sm hover:bg-gray-50 disabled:opacity-50">
                    Clear flags
                </button>
                <div class="flex-1"></div>
                <button wire:click="cancel" class="text-sm text-gray-500 hover:underline px-2">Cancel</button>
                <button
                    wire:click="confirm"
                    wire:loading.attr="disabled"
                    wire:target="confirm"
                    @disabled($sampleCount === 0)
                    class="bg-black text-white px-5 py-2 rounded-lg text-sm hover:opacity-90 disabled:opacity-50"
                >
                    <span wire:loading.remove wire:target="confirm">Confirm import ({{ $sampleCount }} sample{{ $sampleCount === 1 ? '' : 's' }})</span>
                    <span wire:loading wire:target="confirm">Importing…</span>
                </button>
            </div>

            <div class="flex flex-wrap gap-4 text-xs text-gray-500">
                <span class="flex items-center gap-1"><span class="inline-block w-3 h-3 rounded bg-amber-100 border border-amber-300"></span> Outlier</span>
                <span class="flex items-center gap-1"><span class="inline-block w-3 h-3 rounded bg-red-100 border border-red-300"></span> Flagged corrupted</span>
                <span class="flex items-center gap-1"><span class="inline-block w-3 h-3 rounded bg-gray-100 border border-gray-300"></span> Below LOD</span>
            </div>
        </div>

        @foreach($parsed as $fileIndex => $report)
            <div class="bg-white shadow rounded-2xl overflow-hidden" wire:key="report-{{ $fileIndex }}">
                <div class="px-6 py-3 bg-gray-50 border-b flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-gray-900">{{ $report['file'] ?? 'Report '.($fileIndex + 1) }}</h2>
                    <span class="text-xs text-gray-500">{{ count($report['samples']) }} of {{ $report['total'] }} row(s) matched · {{ count($report['elements']) }} element(s)</span>
                </div>

                @if(count($report['errors']) > 0)
                    <div class="px-6 py-3 border-b bg-red-50 text-sm">
                        <div class="text-xs font-semibold text-red-700 uppercase tracking-wide mb-1">{{ count($report['errors']) }} row(s) will be skipped</div>
                        <ul class="list-disc list-inside text-red-700">
                            @foreach($report['errors'] as $error)
                                <li>Row {{ $error['row'] }}: {{ implode(' ', $error['messages']) }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if(count($report['samples']) === 0)
                    <div class="px-6 py-6 text-sm text-gray-400">No sample rows to import from this file.</div>
                @else
                    <div class="overflow-x-auto">
                        <table class="text-sm border-collapse">
                            <thead class="border-b text-gray-600">
                                <tr>
                                    <th class="sticky left-0 z-10 bg-white p-2 text-left font-medium whitespace-nowrap border-r">Sample</th>
                                    <th class="p-2 text-left font-medium whitespace-nowrap">Date</th>
                                    @foreach($report['elements'] as $symbol)
                                        <th class="p-2 text-right font-medium whitespace-nowrap">{{ $symbol }}</th>
                                    @endforeach
                                </tr>
                                <tr class="text-[11px] text-gray-400">
                                    <th class="sticky left-0 z-10 bg-white px-2 pb-2 text-left font-normal border-r">LOD (ng/g)</th>
                                    <th></th>
                                    @foreach($report['elements'] as $symbol)
                                        <th class="px-2 pb-2 text-right font-normal tabular-nums">{{ isset($report['qc']['per_element'][$symbol]['lod_ng_g']) ? $fmt($report['qc']['per_element'][$symbol]['lod_ng_g']) : '' }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($report['samples'] as $sampleIndex => $sample)
                                    @php($dup = $duplicates["{$fileIndex}:{$sampleIndex}"] ?? null)
                                    <tr wire:key="row-{{ $fileIndex }}-{{ $sampleIndex }}">
                                        <td class="sticky left-0 z-10 bg-white p-2 font-medium whitespace-nowrap border-r">
                                            {{ $sample['sample_identifier'] }}
                                            @if($dup)
                                                <span class="ml-1 text-amber-600 cursor-help" title="{{ $dup }}">⚠</span>
                                            @endif
                                        </td>
                                        <td class="p-2 text-gray-500 whitespace-nowrap">{{ $sample['performed_at'] ?? '—' }}</td>
                                        @foreach($report['elements'] as $symbol)
                                            @php($key = "{$fileIndex}:{$sampleIndex}:{$symbol}")
                                            @if(!array_key_exists($symbol, $sample['values']))
                                                <td class="p-2 text-right text-gray-300">—</td>
                                            @else
                                                @php($raw = $sample['values'][$symbol])
                                                @php($outlier = $outliers[$key] ?? null)
                                                @php($isFlagged = !empty($corrupted[$key]))
                                                @php($num = \App\Services\ElementalOutlierDetector::toFloat($raw))
                                                @php($lod = \App\Services\ElementalOutlierDetector::toFloat($report['qc']['per_element'][$symbol]['lod_ng_g'] ?? null))
                                                @php($belowLod = (is_string($raw) && str_starts_with(trim($raw), '<')) || ($num !== null && $lod !== null && $num < $lod))
                                                @php($title = collect([
                                                    $outlier ? sprintf('Outlier: z = %.1f (median %s)', $outlier['z'], $fmt($outlier['median'])) : null,
                                                    $belowLod ? 'Below LOD' : null,
                                                    $isFlagged ? 'Flagged corrupted — click to unflag' : 'Click to flag as corrupted',
                                                ])->filter()->implode(' · '))
                                                <td
                                                    wire:click="toggleCorrupted('{{ $key }}')"
                                                    title="{{ $title }}"
                                                    class="p-2 text-right tabular-nums whitespace-nowrap cursor-pointer select-none
                                                        {{ $isFlagged ? 'bg-red-100 text-red-700 line-through' : ($outlier ? 'bg-amber-100 text-amber-900 font-medium' : ($belowLod ? 'bg-gray-50 text-gray-400' : 'text-gray-900 hover:bg-gray-50')) }}"
                                                >{{ $fmt($raw) }}</td>
                                            @endif
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endforeach
    @endif

    {{-- STEP 3: done --}}
    @if($step === 'done' && $result)
        <div class="bg-white shadow rounded-2xl p-6 space-y-4">
            <h2 class="text-sm font-semibold text-gray-900 uppercase tracking-wide">Result</h2>

            <p class="text-sm {{ $result['importedSamples'] > 0 ? 'text-green-700' : 'text-gray-600' }}">
                Imported {{ $result['importedSamples'] }} of {{ $result['total'] }} sample row(s)
                ({{ $result['importedRecords'] }} record(s)).
                @if($result['corruptedValues'] > 0)
                    <span class="text-red-600">{{ $result['corruptedValues'] }} value(s) flagged corrupted.</span>
                @endif
            </p>

            @if(count($result['errors']) > 0)
                <div>
                    <h3 class="text-xs font-semibold text-red-700 uppercase tracking-wide mb-2">{{ count($result['errors']) }} row(s) skipped</h3>
                    <div class="divide-y divide-gray-100 border rounded-lg overflow-hidden">
                        @foreach($result['errors'] as $error)
                            <div class="p-3 text-sm">
                                <span class="font-medium text-gray-900">{{ $error['file'] ?? '' }} — row {{ $error['row'] }}:</span>
                                <span class="text-red-700">{{ implode(' ', $error['messages']) }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="flex items-center gap-4 text-sm">
                @if($result['importedSamples'] > 0)
                    <a href="{{ route('experiments.elemental-results', $experiment) }}" wire:navigate class="bg-black text-white px-4 py-2 rounded-lg">View results overview →</a>
                @endif
                <a href="{{ route('experiments.show', $experiment) }}" wire:navigate class="text-gray-600 hover:underline">Back to experiment</a>
                <button wire:click="cancel" class="text-gray-600 hover:underline">Import more files</button>
            </div>
        </div>
    @endif
</div>
