<?php

namespace App\Console\Commands;

use App\Models\Reference;
use App\Models\User;
use DateTime;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;

class UpdateActivations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'update:activations {--all}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scrapes the activations for each reference';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        // Get references that are activated in the past two months
        if ($this->option('all')) {
            $references = Reference::all();
        } else {
            $references = Reference::where('latest_activation_date', '>=', now()->subDays(60)->startOfDay()->toDateTimeString())->get();
        }

        // Create progress bar
        $bar = $this->output->createProgressBar($references->count());
        $bar->setFormat('very_verbose');
        $bar->start();

        // Update activation dates and activations
        $failures = [];

        $references->each(function ($reference, $key) use ($bar, &$failures) {
            try {
                $activations = $this->getActivations($reference);
            } catch (ConnectionException|RequestException|RuntimeException $exception) {
                $failures[] = $reference->reference.': '.Str::before($exception->getMessage(), "\n");
                $bar->advance();

                return;
            }

            // Set first and latest activation dates
            if ($activations->isNotEmpty()) {
                $reference->first_activation_date = $activations->min('date')->format('Y-m-d');
                $reference->latest_activation_date = $activations->max('date')->format('Y-m-d');
                $reference->save();
            }

            // Add user activations to reference
            $activations->each(function ($activation, $key) use ($reference) {
                // Create / fetch user exists
                $user = User::firstOrCreate(['callsign' => $activation['callsign']], ['password' => Hash::make(Str::random(8))]);

                // Prevent duplicates
                $activationsOnReference = $user->activations()->get()->filter(function ($activationReference, $key) use ($reference, $activation) {
                    /** @phpstan-ignore-next-line */
                    return $activationReference->id === $reference->id && $activationReference->pivot->activation_date === $activation['date']->format('Y-m-d');
                });

                if ($activationsOnReference->count() === 0) {
                    $user->activations()->attach($reference, [
                        'activation_date' => $activation['date']->format('Y-m-d'),
                        'qso_count' => $activation['qso_count'],
                        'chaser_count' => $activation['chaser_count'],
                    ]);
                }
            });

            $bar->advance();
        });

        $bar->finish();

        // Clear the response cache
        Artisan::call('cache:warmup');

        // Fail the command so that the health check alerts if WWFF changes their site again
        if ($failures !== []) {
            $this->newLine();
            $this->error('Could not read the activations for '.count($failures).' reference(s):');
            collect($failures)->each(fn (string $failure) => $this->line($failure));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Get the activations for the reference from WWFF Logsearch
     *
     * @return Collection<int, array{date: DateTime, callsign: string, qso_count: int, chaser_count: int}>
     *
     * @throws ConnectionException|RequestException|RuntimeException
     */
    public function getActivations(Reference $reference): Collection
    {
        $response = Http::timeout(30)
            ->retry(3, 1000)
            ->get('https://logsearch.wwff.co/directory/'.Str::lower($reference->reference), ['embed' => 1]);

        $crawler = new Crawler($response->body());

        if (! Str::contains($crawler->filter('h1')->text(''), $reference->reference)) {
            throw new RuntimeException('The page is not for this reference');
        }

        $rows = collect($crawler->filter('table tr')->each(function (Crawler $tr) {
            return $tr->filter('th, td')->each(fn (Crawler $cell) => trim($cell->text()));
        }));

        // References without any activations do not have the table at all
        if ($rows->isEmpty() && is_null($reference->latest_activation_date)) {
            return collect();
        }

        // Find the columns by their headings, so that new or moved columns are not misread
        $headings = $rows->shift() ?? [];
        $columns = array_flip($headings);

        foreach (['Date', 'Station Call', 'QSOs', 'Chasers'] as $heading) {
            if (! isset($columns[$heading])) {
                throw new RuntimeException('The activations table does not have the column '.$heading);
            }
        }

        return $rows->map(function (array $row) use ($columns, $headings) {
            $date = DateTime::createFromFormat('Y-m-d', $row[$columns['Date']] ?? '');

            if (count($row) !== count($headings) || $date === false) {
                throw new RuntimeException('Unexpected row in the activations table: '.implode(', ', $row));
            }

            // Remove the (op: OHXXXX) and prefixes / suffixes from callsigns
            $callsignParts = explode('/', strtok($row[$columns['Station Call']], ' '));

            return [
                'date' => $date,
                'callsign' => $this->findLongestStringFromArray($callsignParts),
                'qso_count' => intval($row[$columns['QSOs']]),
                'chaser_count' => intval($row[$columns['Chasers']]),
            ];
        });
    }

    /**
     * Find the longest string in array
     *
     * @param  array  $array
     * @return string
     */
    public function findLongestStringFromArray($array)
    {
        $lengths = array_map('strlen', $array);
        $maxLength = max($lengths);
        $key = array_search($maxLength, $lengths);

        return $array[$key];
    }
}
