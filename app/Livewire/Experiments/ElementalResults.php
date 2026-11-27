<?php

namespace App\Livewire\Experiments;

use App\Models\Experiment;
use App\Models\ExperimentRecord;
use App\Models\OptionList;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Overview of every elemental composition result in an Experiment as one grid: one row per
 * analysis run of a sample (the analysis_elemental_composition record the results hang off,
 * or — for results entered without a parent — the sample/date/analyst group), one column per
 * element + unit, plus per-element summary statistics.
 *
 * A value is flagged "below LOD" when it is a "<…" string, or when the parent run's QC block
 * (details.elemental_qc.per_element.{symbol}.lod_ng_g, written by ElementalCompositionImporter)
 * gives an LOD and the value is under it. Below-LOD values, and values flagged corrupted
 * (details.corrupted = "yes"), are left out of the statistics.
 */
class ElementalResults extends Component
{
    public Experiment $experiment;

    #[Url]
    public string $search = '';

    #[Url]
    public string $sortBy = 'sample';

    #[Url]
    public string $sortDir = 'asc';

    #[Url]
    public bool $maskBelowLod = false;

    public function mount(Experiment $experiment): void
    {
        abort_unless(Experiment::visibleTo(Auth::user())->whereKey($experiment->id)->exists(), 404);

        $this->experiment = $experiment;
    }

    public function sort(string $column): void
    {
        if ($this->sortBy === $column) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';

            return;
        }

        $this->sortBy = $column;
        $this->sortDir = 'asc';
    }

    public function render()
    {
        $results = $this->experiment->records()
            ->where('record_type', 'result_elemental_composition')
            ->with(['sample', 'parentRecord', 'performedBy'])
            ->orderBy('id')
            ->get();

        $columns = $this->buildColumns($results);
        $rows = $this->buildRows($results);
        $stats = $this->buildStats($rows, $columns);

        $needle = mb_strtolower(trim($this->search));
        if ($needle !== '') {
            $rows = $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['sample_label']), $needle))->values();
        }

        $rows = $this->sortRows($rows, $columns);

        return view('livewire.experiments.elemental-results', [
            'columns' => $columns,
            'rows' => $rows,
            'stats' => $stats,
            'totalRuns' => $results->groupBy(fn ($r) => $this->rowKey($r))->count(),
        ])->layout('layouts.app');
    }

    /**
     * One column per element + unit, ordered as in the "elements" option list (the ICP-MS
     * panel order); elements not in the list go last, alphabetically.
     *
     * @return Collection<string, array{key: string, symbol: string, unit: ?string, label: string}>
     */
    private function buildColumns(Collection $results): Collection
    {
        $elementOptions = OptionList::optionsFor('elements');
        $order = array_flip(array_keys($elementOptions));

        return $results
            ->map(fn (ExperimentRecord $r) => [
                'symbol' => (string) ($r->details['element'] ?? '?'),
                'unit' => ($r->details['unit'] ?? null) ?: null,
            ])
            ->unique(fn ($c) => $this->columnKey($c['symbol'], $c['unit']))
            ->sort(function ($a, $b) use ($order) {
                $oa = $order[$a['symbol']] ?? PHP_INT_MAX;
                $ob = $order[$b['symbol']] ?? PHP_INT_MAX;

                return [$oa, $a['symbol'], (string) $a['unit']] <=> [$ob, $b['symbol'], (string) $b['unit']];
            })
            ->mapWithKeys(function ($c) {
                $key = $this->columnKey($c['symbol'], $c['unit']);

                return [$key => [
                    'key' => $key,
                    'symbol' => $c['symbol'],
                    'unit' => $c['unit'],
                    'label' => $c['symbol'],
                ]];
            });
    }

    /**
     * @return Collection<int, array{
     *     key: string,
     *     sample_label: string,
     *     sample_id: ?int,
     *     performed_at: ?\Illuminate\Support\Carbon,
     *     performed_by: ?string,
     *     record_id: int,
     *     cells: array<string, array{raw: mixed, corrupted: bool, numeric: ?float, below_lod: bool, lod: ?float}>,
     * }>
     */
    private function buildRows(Collection $results): Collection
    {
        return $results
            ->groupBy(fn (ExperimentRecord $r) => $this->rowKey($r))
            ->map(function (Collection $group, string $key) {
                /** @var ExperimentRecord $first */
                $first = $group->first();
                $parent = $first->parentRecord;
                $qc = $parent?->details['elemental_qc']['per_element'] ?? [];
                $sample = $first->sample;

                $cells = [];
                foreach ($group as $record) {
                    $symbol = (string) ($record->details['element'] ?? '?');
                    $unit = ($record->details['unit'] ?? null) ?: null;
                    $raw = $record->details['value'] ?? null;
                    $lod = $this->toFloat($qc[$symbol]['lod_ng_g'] ?? null);
                    // The run's LOD is in ng/g; only compare it against ng/g values.
                    if ($unit !== null && $unit !== 'ng/g') {
                        $lod = null;
                    }
                    $numeric = $this->toFloat($raw);
                    $belowLod = (is_string($raw) && str_starts_with(trim($raw), '<'))
                        || ($numeric !== null && $lod !== null && $numeric < $lod);

                    $cells[$this->columnKey($symbol, $unit)] = [
                        'raw' => $raw,
                        'corrupted' => ($record->details['corrupted'] ?? null) === 'yes',
                        'numeric' => $numeric,
                        'below_lod' => $belowLod,
                        'lod' => $lod,
                    ];
                }

                return [
                    'key' => $key,
                    'sample_label' => $sample?->lab_sample_id ?: ($sample?->external_id ?: ($sample ? "#{$sample->id}" : '—')),
                    'sample_id' => $sample?->id,
                    'performed_at' => $first->performed_at,
                    'performed_by' => $first->performedBy?->name,
                    'record_id' => $parent?->id ?? $first->id,
                    'cells' => $cells,
                ];
            })
            ->values();
    }

    /**
     * Per column: count, mean, SD, min, max over numeric values at or above LOD and not flagged
     * corrupted, and how many values were below LOD / corrupted.
     *
     * @return array<string, array{n: int, below_lod: int, corrupted: int, mean: ?float, sd: ?float, min: ?float, max: ?float}>
     */
    private function buildStats(Collection $rows, Collection $columns): array
    {
        $stats = [];

        foreach ($columns as $key => $column) {
            $cells = $rows->pluck("cells.{$key}")->filter();
            $values = $cells
                ->filter(fn ($c) => ! $c['below_lod'] && ! $c['corrupted'] && $c['numeric'] !== null)
                ->pluck('numeric');
            $n = $values->count();
            $mean = $n ? $values->avg() : null;
            $sd = $n > 1
                ? sqrt($values->sum(fn ($v) => ($v - $mean) ** 2) / ($n - 1))
                : null;

            $stats[$key] = [
                'n' => $n,
                'below_lod' => $cells->where('below_lod', true)->count(),
                'corrupted' => $cells->where('corrupted', true)->count(),
                'mean' => $mean,
                'sd' => $sd,
                'min' => $n ? $values->min() : null,
                'max' => $n ? $values->max() : null,
            ];
        }

        return $stats;
    }

    private function sortRows(Collection $rows, Collection $columns): Collection
    {
        $dir = $this->sortDir === 'desc' ? -1 : 1;

        $sorted = match (true) {
            $this->sortBy === 'date' => $rows->sort(fn ($a, $b) => [$a['performed_at']?->timestamp, $a['sample_label']] <=> [$b['performed_at']?->timestamp, $b['sample_label']]),
            $columns->has($this->sortBy) => $rows->sort(function ($a, $b) {
                $va = $a['cells'][$this->sortBy]['numeric'] ?? null;
                $vb = $b['cells'][$this->sortBy]['numeric'] ?? null;
                // Missing values always sink to the bottom, whatever the direction.
                if ($va === null || $vb === null) {
                    return ($va === null) <=> ($vb === null);
                }

                return $va <=> $vb;
            }),
            default => $rows->sort(fn ($a, $b) => strnatcasecmp($a['sample_label'], $b['sample_label'])
                ?: ($a['performed_at']?->timestamp <=> $b['performed_at']?->timestamp)),
        };

        if ($dir === -1) {
            // Reverse while keeping missing element values at the bottom.
            if ($columns->has($this->sortBy)) {
                [$present, $missing] = $sorted->partition(fn ($r) => ($r['cells'][$this->sortBy]['numeric'] ?? null) !== null);

                return $present->reverse()->concat($missing)->values();
            }

            return $sorted->reverse()->values();
        }

        return $sorted->values();
    }

    private function rowKey(ExperimentRecord $record): string
    {
        return $record->parent_record_id
            ? "run:{$record->parent_record_id}"
            : 'group:'.$record->groupKey();
    }

    private function columnKey(string $symbol, ?string $unit): string
    {
        return $symbol.'|'.($unit ?? '');
    }

    private function toFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $normalized = str_replace(',', '.', trim($value));

        return is_numeric($normalized) ? (float) $normalized : null;
    }
}
