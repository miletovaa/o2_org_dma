<?php

namespace Tests\Feature;

use App\Livewire\ExperimentRecords\ImportElementalComposition;
use App\Livewire\Experiments\ElementalResults;
use App\Models\Experiment;
use App\Models\ExperimentRecord;
use App\Models\Sample;
use App\Models\User;
use App\Services\ElementalCompositionImporter;
use App\Services\ElementalOutlierDetector;
use Database\Seeders\OptionListSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class ElementalBulkImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Experiment $experiment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(OptionListSeeder::class);
        $this->user = User::factory()->create(['role' => 'admin']);
        $this->experiment = Experiment::create(['name' => 'ICP run', 'created_by' => $this->user->id]);
    }

    /** @param array<string, array<string, mixed>> $samples sampleId => [symbol => value] */
    private function report(array $samples, array $lods, string $date = '2026-08-01'): string
    {
        $symbols = array_keys($lods);
        $lines = [
            ',Element,'.implode(',', $symbols),
            ',LOD vz (ng/g),'.implode(',', $lods),
            ',id vzorca,'.implode(',', $symbols),
        ];
        foreach ($samples as $id => $values) {
            $lines[] = "{$date},{$id},".implode(',', array_map(fn ($s) => $values[$s] ?? '', $symbols));
        }

        return implode("\n", $lines)."\n";
    }

    private function parsed(array $samples, array $lods): array
    {
        $values = collect($samples)->values()->map(fn ($v, $i) => [
            'row' => $i + 1, 'performed_at' => '2026-08-01', 'sample_identifier' => "S{$i}", 'sample_id' => 0, 'values' => $v,
        ])->all();

        return [
            'file' => 'a.csv', 'elements' => array_keys($lods), 'note' => null, 'total' => count($values), 'errors' => [],
            'qc' => ['elements' => array_keys($lods), 'per_element' => collect($lods)->map(fn ($l) => ['lod_ng_g' => $l])->all(), 'standards' => []],
            'samples' => $values,
        ];
    }

    public function test_detector_flags_obvious_outlier_and_ignores_below_lod_values(): void
    {
        $samples = [
            ['Fe' => 100, 'Pb' => 0.01], ['Fe' => 102, 'Pb' => 2.0], ['Fe' => 98, 'Pb' => 2.1],
            ['Fe' => 101, 'Pb' => 1.9], ['Fe' => 99, 'Pb' => 2.0], ['Fe' => 1000, 'Pb' => 2.05],
        ];

        $outliers = (new ElementalOutlierDetector)->detect([$this->parsed($samples, ['Fe' => 1, 'Pb' => 1])]);

        $this->assertSame(['0:5:Fe'], array_keys($outliers));
        $this->assertGreaterThan(3.5, $outliers['0:5:Fe']['z']);
    }

    public function test_detector_skips_elements_with_too_few_values(): void
    {
        $samples = [['Fe' => 100], ['Fe' => 101], ['Fe' => 10000]];

        $this->assertSame([], (new ElementalOutlierDetector)->detect([$this->parsed($samples, ['Fe' => 1])]));
    }

    public function test_save_stores_flagged_values_as_corrupted(): void
    {
        $sample = Sample::create(['sample_group' => 'plant', 'lab_sample_id' => 'S0']);
        $parsed = $this->parsed([['Fe' => 100, 'Zn' => 5]], ['Fe' => 1, 'Zn' => 1]);
        $parsed['samples'][0]['sample_id'] = $sample->id;

        $result = (new ElementalCompositionImporter)->save([$parsed], $this->experiment, $this->user->id, ['0:0:Fe' => true]);

        $this->assertSame(1, $result['corruptedValues']);
        $results = ExperimentRecord::where('record_type', 'result_elemental_composition')->get()->keyBy(fn ($r) => $r->details['element']);
        $this->assertSame('yes', $results['Fe']->details['corrupted']);
        $this->assertArrayNotHasKey('corrupted', $results['Zn']->details);
        $this->assertSame('a.csv', ExperimentRecord::where('record_type', 'analysis_elemental_composition')->sole()->details['source_file']);
    }

    public function test_bulk_preview_flag_outliers_and_confirm(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $id) {
            Sample::create(['sample_group' => 'plant', 'lab_sample_id' => $id]);
        }

        $fileOne = UploadedFile::fake()->createWithContent('run1.csv', $this->report(
            ['A' => ['Fe' => 100], 'B' => ['Fe' => 102], 'C' => ['Fe' => 98], 'NOPE' => ['Fe' => 50]],
            ['Fe' => 1],
        ));
        $fileTwo = UploadedFile::fake()->createWithContent('run2.csv', $this->report(
            ['D' => ['Fe' => 101], 'E' => ['Fe' => 99], 'F' => ['Fe' => 5000]],
            ['Fe' => 1],
        ));

        $component = Livewire::actingAs($this->user)
            ->test(ImportElementalComposition::class, ['experiment' => $this->experiment])
            ->set('files', [$fileOne, $fileTwo])
            ->call('preview')
            ->assertHasNoErrors()
            ->assertSet('step', 'preview')
            ->assertSee('run1.csv')
            ->assertSee('No sample found matching id');

        // Preview writes nothing.
        $this->assertSame(0, ExperimentRecord::count());
        $this->assertSame(['1:2:Fe'], array_keys($component->get('outliers')));

        $component->call('flagAllOutliers')
            ->assertSet('corrupted', ['1:2:Fe' => true])
            ->call('toggleCorrupted', '0:0:Fe')
            ->call('toggleCorrupted', '0:0:Fe')
            ->call('confirm')
            ->assertSet('step', 'done');

        $result = $component->get('result');
        $this->assertSame(6, $result['importedSamples']);
        $this->assertSame(7, $result['total']);
        $this->assertSame(1, $result['corruptedValues']);
        $this->assertCount(1, $result['errors']);

        $flagged = ExperimentRecord::where('record_type', 'result_elemental_composition')->get()
            ->filter(fn ($r) => ($r->details['corrupted'] ?? null) === 'yes');
        $this->assertSame(['F'], $flagged->map(fn ($r) => $r->sample->lab_sample_id)->values()->all());

        // Overview leaves the corrupted value out of the statistics.
        $stats = Livewire::actingAs($this->user)
            ->test(ElementalResults::class, ['experiment' => $this->experiment])
            ->viewData('stats');
        $this->assertSame(5, $stats['Fe|ng/g']['n']);
        $this->assertSame(1, $stats['Fe|ng/g']['corrupted']);
        $this->assertEqualsWithDelta(100, $stats['Fe|ng/g']['mean'], 1e-9);
    }

    public function test_preview_warns_about_rows_already_imported(): void
    {
        Sample::create(['sample_group' => 'plant', 'lab_sample_id' => 'A']);
        $csv = $this->report(['A' => ['Fe' => 100]], ['Fe' => 1]);

        $component = Livewire::actingAs($this->user)
            ->test(ImportElementalComposition::class, ['experiment' => $this->experiment])
            ->set('files', [UploadedFile::fake()->createWithContent('r.csv', $csv)])
            ->call('preview')
            ->call('confirm')
            ->call('cancel')
            ->set('files', [UploadedFile::fake()->createWithContent('r.csv', $csv)])
            ->call('preview');

        $this->assertSame(['0:0' => 'Already imported into this experiment for this date.'], $component->get('duplicates'));
    }
}
