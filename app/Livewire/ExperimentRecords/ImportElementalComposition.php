<?php

namespace App\Livewire\ExperimentRecords;

use App\Imports\ElementalCompositionImport;
use App\Models\Experiment;
use App\Models\ExperimentRecord;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ElementalCompositionImporter;
use App\Services\ElementalOutlierDetector;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithFileUploads;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Bulk import of ICP-MS multi-element reports in two steps:
 *
 * 1. upload → preview(): every file is parsed (nothing stored yet), outliers are detected per
 *    element across all files together, and the values are shown in a grid.
 * 2. In the preview the user flags values as corrupted (one by one, or all detected outliers at
 *    once), then confirm() stores everything in one transaction — flagged values are stored with
 *    details.corrupted = "yes".
 *
 * Value keys are "{fileIndex}:{sampleIndex}:{symbol}", shared by $outliers, $corrupted and
 * ElementalCompositionImporter::save().
 */
class ImportElementalComposition extends Component
{
    use WithFileUploads;

    public const MAX_FILES = 20;

    public Experiment $experiment;

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $files = [];

    public ?int $performedBy = null;

    public string $step = 'upload';

    /** Parsed reports, see ElementalCompositionImporter::parse(). */
    public array $parsed = [];

    /** @var array<string, array{z: float, median: float}> */
    public array $outliers = [];

    /** @var array<string, bool> */
    public array $corrupted = [];

    /** Sample rows already imported into this experiment for the same date, keyed "{fileIndex}:{sampleIndex}". */
    public array $duplicates = [];

    public ?array $result = null;

    public function mount(Experiment $experiment): void
    {
        abort_unless(Experiment::visibleTo(Auth::user(), 'edit')->whereKey($experiment->id)->exists(), 404);

        $this->experiment = $experiment;
    }

    protected function rules(): array
    {
        return [
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'mimes:csv,txt,xlsx,xls', 'max:10240'],
        ];
    }

    protected function messages(): array
    {
        return [
            'files.required' => 'Choose at least one report file.',
            'files.max' => 'Upload at most '.self::MAX_FILES.' files at once.',
        ];
    }

    public function removeFile(int $index): void
    {
        array_splice($this->files, $index, 1);
    }

    public function preview(): void
    {
        $this->validate();

        $importer = new ElementalCompositionImporter;
        $this->parsed = [];

        foreach ($this->files as $file) {
            $sheet = new ElementalCompositionImport;
            Excel::import($sheet, $file->getRealPath());
            $this->parsed[] = $importer->parse($sheet->rows ?? collect(), $file->getClientOriginalName());
        }

        $this->outliers = (new ElementalOutlierDetector)->detect($this->parsed);
        $this->corrupted = [];
        $this->duplicates = $this->findDuplicates();
        $this->result = null;
        $this->step = 'preview';
    }

    public function toggleCorrupted(string $key): void
    {
        if (! empty($this->corrupted[$key])) {
            unset($this->corrupted[$key]);
        } else {
            $this->corrupted[$key] = true;
        }
    }

    public function flagAllOutliers(): void
    {
        foreach (array_keys($this->outliers) as $key) {
            $this->corrupted[$key] = true;
        }
    }

    public function clearFlags(): void
    {
        $this->corrupted = [];
    }

    public function cancel(): void
    {
        $this->reset(['files', 'parsed', 'outliers', 'corrupted', 'duplicates', 'result']);
        $this->step = 'upload';
        $this->resetValidation();
    }

    public function confirm(): void
    {
        abort_unless($this->step === 'preview', 400);
        abort_unless(Experiment::visibleTo(Auth::user(), 'edit')->whereKey($this->experiment->id)->exists(), 404);

        $corrupted = array_filter($this->corrupted);
        $result = (new ElementalCompositionImporter)->save($this->parsed, $this->experiment, $this->performedBy, $corrupted);

        if ($result['importedSamples'] > 0) {
            ActivityLogger::importElementalComposition(
                $this->experiment,
                $result['importedSamples'],
                $result['total'],
                implode(', ', array_filter(array_column($this->parsed, 'file'))),
            );
        }

        $this->result = $result + [
            'errors' => collect($this->parsed)
                ->flatMap(fn ($p) => array_map(fn ($e) => $e + ['file' => $p['file']], $p['errors']))
                ->all(),
        ];
        $this->reset(['files', 'parsed', 'outliers', 'corrupted', 'duplicates']);
        $this->step = 'done';
    }

    /** Rows whose sample already has elemental composition results in this experiment for that date. */
    private function findDuplicates(): array
    {
        $existing = ExperimentRecord::where('experiment_id', $this->experiment->id)
            ->where('record_type', 'analysis_elemental_composition')
            ->get(['sample_id', 'performed_at'])
            ->map(fn ($r) => $r->sample_id.'|'.$r->performed_at?->toDateString())
            ->flip();

        $duplicates = [];
        $seenInBatch = [];
        foreach ($this->parsed as $fileIndex => $parsed) {
            foreach ($parsed['samples'] as $sampleIndex => $sample) {
                $key = $sample['sample_id'].'|'.$sample['performed_at'];
                if ($existing->has($key)) {
                    $duplicates["{$fileIndex}:{$sampleIndex}"] = 'Already imported into this experiment for this date.';
                } elseif (isset($seenInBatch[$key])) {
                    $duplicates["{$fileIndex}:{$sampleIndex}"] = "Same sample and date also in {$seenInBatch[$key]}.";
                }
                $seenInBatch[$key] ??= $parsed['file'] ?? 'another file';
            }
        }

        return $duplicates;
    }

    public function render()
    {
        return view('livewire.experiment-records.import-elemental-composition', [
            'users' => User::orderBy('name')->get(['id', 'name']),
            'sampleCount' => collect($this->parsed)->sum(fn ($p) => count($p['samples'])),
            'errorCount' => collect($this->parsed)->sum(fn ($p) => count($p['errors'])),
            'flaggedCount' => count(array_filter($this->corrupted)),
        ])->layout('layouts.app');
    }
}
