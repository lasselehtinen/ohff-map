<?php

namespace Tests\Feature;

use App\Models\Continent;
use App\Models\Dxcc;
use App\Models\Program;
use App\Models\Reference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateActivationsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * Fake the WWFF Logsearch page for the given reference with a saved copy
     */
    private function fakeWwffPage(string $reference): void
    {
        $page = strtolower($reference);

        Http::fake(['logsearch.wwff.co/directory/'.$page.'*' => Http::response(file_get_contents(base_path('tests/fixtures/wwff/'.$page.'.html')))]);
    }

    /**
     * Create a known reference
     */
    private function createReference(string $reference, mixed $latestActivationDate): Reference
    {
        return Reference::factory(['reference' => $reference, 'latest_activation_date' => $latestActivationDate])
            ->for(Program::factory())
            ->for(Dxcc::factory())
            ->for(Continent::factory())
            ->create();
    }

    /**
     * Test that activation is parsed correctly
     *
     * @return void
     */
    public function test_activation_is_parsed_correctly_from_wwff_site()
    {
        $this->fakeWwffPage('OHFF-1079');
        $reference = $this->createReference('OHFF-1079', now());

        $this->assertSame(0, Artisan::call('update:activations'));

        $reference->refresh();
        $this->assertSame('2021-03-07', date('Y-m-d', strtotime($reference->first_activation_date)));
        $this->assertSame('2026-10-17', date('Y-m-d', strtotime($reference->latest_activation_date)));

        // OH2BAV should have three activations
        $user = User::where('callsign', 'OH2BAV')->with('activations')->first();
        $this->assertSame(4, $user->activations->where('reference', 'OHFF-1079')->count());
        $firstActivation = $user->activations->where('reference', 'OHFF-1079')->sortBy('pivot.activation_date')->first();
        $latestActivation = $user->activations->where('reference', 'OHFF-1079')->sortByDesc('pivot.activation_date')->first();
        $this->assertSame('2021-03-07', date('Y-m-d', strtotime($firstActivation->pivot->activation_date)));
        $this->assertSame(72, $firstActivation->pivot->qso_count);
        $this->assertSame(67, $firstActivation->pivot->chaser_count);

        $this->assertSame('2022-08-14', date('Y-m-d', strtotime($latestActivation->pivot->activation_date)));

        // OH2NOS should have one activation
        $user = User::where('callsign', 'OH2NOS')->with('activations')->first();
        $this->assertSame(1, $user->activations->where('reference', 'OHFF-1079')->count());
    }

    /**
     * Test that activation with more complex callsign is parsed correctly
     *
     * @return void
     */
    public function test_getting_activations_with_special_call_sign()
    {
        $this->fakeWwffPage('OHFF-0112');
        $reference = $this->createReference('OHFF-0112', now());

        $this->assertSame(0, Artisan::call('update:activations'));

        //  OH/LA1TPA/P should have one activation
        $user = User::where('callsign', 'LA1TPA')->with('activations')->first();
        $this->assertSame(1, $user->activations->where('reference', 'OHFF-0112')->count());
    }

    /**
     * Test that running the command again does not duplicate activations
     *
     * @return void
     */
    public function test_activations_are_not_duplicated()
    {
        $this->fakeWwffPage('OHFF-1079');
        $this->createReference('OHFF-1079', now());

        Artisan::call('update:activations', ['--all' => true]);
        Artisan::call('update:activations', ['--all' => true]);

        $this->assertDatabaseCount('user_activations', 8);
    }

    /**
     * Test that a reference without activations is not an error
     *
     * @return void
     */
    public function test_reference_without_activations_is_accepted()
    {
        $this->fakeWwffPage('OHFF-0086');
        $this->createReference('OHFF-0086', null);

        $this->assertSame(0, Artisan::call('update:activations', ['--all' => true]));
        $this->assertDatabaseCount('user_activations', 0);
    }

    /**
     * Test that the command fails if the activations are missing from the page, but continues with other references
     *
     * @return void
     */
    public function test_command_fails_if_activations_cannot_be_read()
    {
        Http::fake(['logsearch.wwff.co/directory/ohff-0001*' => Http::response('<html><body><h1>OHFF-0001 - Changed page</h1></body></html>')]);
        $this->fakeWwffPage('OHFF-1079');

        $this->createReference('OHFF-0001', now());
        $this->createReference('OHFF-1079', now());

        $this->artisan('update:activations')
            ->expectsOutputToContain('OHFF-0001: The activations table does not have the column Date')
            ->assertFailed()
            ->run();

        $this->assertDatabaseCount('user_activations', 8);
    }
}
