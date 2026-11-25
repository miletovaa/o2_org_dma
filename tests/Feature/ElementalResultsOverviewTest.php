<?php

namespace Tests\Feature;

use App\Livewire\Experiments\ElementalResults;
use App\Models\Experiment;
use App\Models\ExperimentRecord;
use App\Models\Sample;
use App\Models\User;
use Database\Seeders\OptionListSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ElementalResultsOverviewTest extends TestCase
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

    private function addRun(string $sampleId, array $values, array $lods = []): void
    {
        $sample = Sample::create(['sample_group' => 'plant', 'lab_sample_id' => $sampleId]);
        $analysis = ExperimentRecord::create([
            'experiment_id' => $this->experiment->id,
            'sample_id' => $sample->id,
            'record_type' => 'analysis_elemental_composition',
            'performed_at' => '2026-08-01',
            'details' => ['elemental_qc' => [
                'elements' => array_keys($values),
                'per_element' => collect($lods)->map(fn ($lod) => ['lod_ng_g' => $lod])->all(),
                'standards' => [],
            ]],
        ]);
        foreach ($values as $symbol => $value) {
            ExperimentRecord::create([
                'experiment_id' => $this->experiment->id,
                'sample_id' => $sample->id,
                'parent_record_id' => $analysis->id,
                'record_type' => 'result_elemental_composition',
                'performed_at' => '2026-08-01',
                'details' => ['element' => $symbol, 'value' => $value, 'unit' => 'ng/g'],
            ]);
        }
    }

    public function test_grid_has_one_row_per_run_and_flags_values_below_lod(): void
    {
        $this->addRun('S1', ['Fe' => 100, 'Pb' => 0.5], ['Pb' => 1]);
        $this->addRun('S2', ['Fe' => 300, 'Pb' => 2], ['Pb' => 1]);

        $component = Livewire::actingAs($this->user)->test(ElementalResults::class, ['experiment' => $this->experiment]);

        $rows = $component->viewData('rows');
        $stats = $component->viewData('stats');

        $this->assertSame(['S1', 'S2'], $rows->pluck('sample_label')->all());
        $this->assertSame(['Fe|ng/g', 'Pb|ng/g'], $component->viewData('columns')->keys()->all());
        $this->assertTrue($rows[0]['cells']['Pb|ng/g']['below_lod']);
        $this->assertFalse($rows[1]['cells']['Pb|ng/g']['below_lod']);

        $this->assertSame(2, $stats['Fe|ng/g']['n']);
        $this->assertEqualsWithDelta(200, $stats['Fe|ng/g']['mean'], 1e-9);
        $this->assertSame(1, $stats['Pb|ng/g']['n']);
        $this->assertSame(1, $stats['Pb|ng/g']['below_lod']);
    }

    public function test_sorting_by_element_and_filtering_by_sample(): void
    {
        $this->addRun('A', ['Fe' => 300]);
        $this->addRun('B', ['Fe' => 100]);
        $this->addRun('C', ['Zn' => 5]);

        $component = Livewire::actingAs($this->user)
            ->test(ElementalResults::class, ['experiment' => $this->experiment])
            ->call('sort', 'Fe|ng/g');
        $this->assertSame(['B', 'A', 'C'], $component->viewData('rows')->pluck('sample_label')->all());

        $component->call('sort', 'Fe|ng/g');
        $this->assertSame(['A', 'B', 'C'], $component->viewData('rows')->pluck('sample_label')->all());

        $component->set('search', 'b');
        $this->assertSame(['B'], $component->viewData('rows')->pluck('sample_label')->all());
    }

    public function test_page_renders_and_hides_experiments_the_user_cannot_see(): void
    {
        $this->addRun('S1', ['Fe' => '12,5']);

        $this->actingAs($this->user)
            ->get(route('experiments.elemental-results', $this->experiment))
            ->assertOk()
            ->assertSee('12.50');

        $outsider = User::factory()->create(['role' => 'user']);
        $this->actingAs($outsider)
            ->get(route('experiments.elemental-results', $this->experiment))
            ->assertNotFound();
    }
}
