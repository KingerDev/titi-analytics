<?php

namespace Tests\Feature;

use App\Services\AiCrawlers;
use App\Services\AiJourneys;
use App\Services\AiSales;
use App\Services\AiSearch;
use App\Services\AiVisibilityMeasurement;
use App\Services\AiVisibilityReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Príkaz portal:publish: čo uloží do titi_ai_report pre modul TITI AI na TSV portáli.
 * Samotné výpočty majú testy pri stránkach analytiky, tu sú preto nahradené.
 */
class PortalReportsTest extends TestCase
{
    private const SINCE = '2026-12-26 15:34:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 10:00:00');
        config()->set('ai_visibility.questions', ['Kde kúpiť' => [1 => 'Kde kúpim pero?', 5 => 'Kde kúpim zošit?']]);
        config()->set('ai_visibility.own_domains', ['titi.shopweb.sk']);
    }

    private function createTable(): void
    {
        Schema::create('titi_ai_report', function (Blueprint $t) {
            $t->string('report', 20);
            $t->string('variant', 10);
            $t->mediumText('data');
            $t->dateTime('updated_at');
            $t->primary(['report', 'variant']);
        });
    }

    /** @param list<string> $measurements */
    private function mockReports(bool $tracking = true, array $measurements = []): void
    {
        $this->mock(AiSales::class, function (MockInterface $mock) use ($tracking): void {
            $mock->shouldReceive('ready')->andReturn($tracking);
            $mock->shouldReceive('trackingSince')->andReturn(self::SINCE);
            $mock->shouldReceive('aiTotals')->andReturnUsing(fn (string $from, string $to): array => ['od' => $from, 'do' => $to]);
            $mock->shouldReceive('report')->andReturnUsing(fn (string $from, string $to): array => ['od' => $from, 'do' => $to, 'nazov' => 'Školská taška']);
            $mock->shouldReceive('months')->andReturnUsing(fn (string $from): array => [['od' => $from]]);
        });
        $this->mock(AiJourneys::class)->shouldReceive('report')->andReturnUsing(fn (string $from): array => ['od' => $from]);
        $this->mock(AiCrawlers::class)->shouldReceive('report')->andReturnUsing(fn (string $from): array => ['od' => $from]);
        $this->mock(AiSearch::class)->shouldReceive('report')->andReturnUsing(fn (string $from): array => ['ready' => true, 'od' => $from]);
        $this->mock(AiVisibilityMeasurement::class)->shouldReceive('ready')->andReturn($measurements !== []);
        $this->mock(AiVisibilityReport::class, function (MockInterface $mock) use ($measurements): void {
            $mock->shouldReceive('measurements')->andReturn($measurements);
            $mock->shouldReceive('weeks')->andReturnUsing(fn (array $dates): array => $dates);
            $mock->shouldReceive('report')->andReturnUsing(fn (string $date, ?string $previous): array => ['datum' => $date, 'predtym' => $previous]);
        });
    }

    /** @return array<string, mixed> */
    private function published(string $report, string $variant): array
    {
        return json_decode(DB::table('titi_ai_report')->where(['report' => $report, 'variant' => $variant])->value('data'), true);
    }

    public function test_without_the_table_it_only_says_what_is_missing(): void
    {
        $this->artisan('portal:publish')->expectsOutputToContain('titi_ai_report')->assertFailed();
    }

    public function test_every_period_is_stored_and_the_next_run_replaces_it(): void
    {
        $this->createTable();
        $this->mockReports();

        $this->artisan('portal:publish')->assertSuccessful();
        Carbon::setTestNow('2026-12-30 10:00:00');
        $this->artisan('portal:publish')->assertSuccessful();

        $this->assertSame(
            ['predaj' => ['30', '365', '7', '90'], 'prehlad' => ['30', '365', '7', '90'], 'viditelnost' => ['vyvoj'], 'vyhladavanie' => ['30', '365', '7', '90']],
            DB::table('titi_ai_report')->orderBy('report')->orderBy('variant')->get()->groupBy('report')->map(fn ($rows) => $rows->pluck('variant')->all())->all()
        );
        $this->assertSame(['2026-12-30 10:00:00'], DB::table('titi_ai_report')->distinct()->pluck('updated_at')->all());
        $this->assertSame('2026-12-24 00:00:00', $this->published('vyhladavanie', '7')['od']); // 7 dní vrátane dneška
        $this->assertStringContainsString('Školská taška', DB::table('titi_ai_report')->where(['report' => 'predaj', 'variant' => '7'])->value('data'));
    }

    public function test_sales_start_with_the_measurement_but_robots_and_costs_do_not(): void
    {
        $this->createTable();
        $this->mockReports();

        $this->artisan('portal:publish')->assertSuccessful();

        $sales = $this->published('predaj', '30');
        $this->assertSame(self::SINCE, $sales['meranieOd']);
        $this->assertSame([self::SINCE, '2026-12-29 23:59:59'], [$sales['predaj']['od'], $sales['predaj']['do']]);
        $this->assertSame(self::SINCE, $sales['cesty']['od']);
        $this->assertSame(self::SINCE, $sales['mesiace'][0]['od']);
        $this->assertSame('2026-11-30 00:00:00', $sales['crawlery']['od']);

        $overview = $this->published('prehlad', '30');
        $this->assertSame(self::SINCE, $overview['zdroj']['od']);
        $this->assertEquals(0, $overview['spolu']['naklady']);
        $this->assertCount(3, $overview['funkcie']);
        $this->assertCount(6, $overview['mesiace']);
    }

    public function test_before_tracking_starts_there_are_no_sales(): void
    {
        $this->createTable();
        $this->mockReports(tracking: false);

        $this->artisan('portal:publish')->assertSuccessful();

        $sales = $this->published('predaj', '30');
        $this->assertFalse($sales['ready']);
        $this->assertNull($sales['meranieOd']);
        $this->assertNull($sales['predaj']);
        $this->assertNull($sales['cesty']);
        $this->assertSame([], $sales['mesiace']);
        $this->assertNull($this->published('prehlad', '30')['zdroj']);
    }

    public function test_each_visibility_measurement_is_compared_with_the_one_before(): void
    {
        $this->createTable();
        $dates = array_map(fn (int $week): string => Carbon::parse('2027-04-05')->subWeeks($week)->toDateString(), range(0, 12));
        $this->mockReports(measurements: $dates);

        $this->artisan('portal:publish')->assertSuccessful();

        $progress = $this->published('viditelnost', 'vyvoj');
        $this->assertSame(array_slice($dates, 0, 12), $progress['merania']);
        $this->assertSame(['Kde kúpim pero?', 'Kde kúpim zošit?'], $progress['stale']);
        $this->assertSame(['titi.shopweb.sk'], $progress['nase_domeny']);
        $this->assertSame(['datum' => $dates[11], 'predtym' => $dates[12]], $this->published('viditelnost', $dates[11]));
        $this->assertSame(13, DB::table('titi_ai_report')->where('report', 'viditelnost')->count());
    }

    public function test_without_measurements_the_portal_still_gets_the_questions(): void
    {
        $this->createTable();
        $this->mockReports();

        $this->artisan('portal:publish')->assertSuccessful();

        $progress = $this->published('viditelnost', 'vyvoj');
        $this->assertSame([], $progress['merania']);
        $this->assertSame([], $progress['tyzdne']);
        $this->assertCount(2, $progress['stale']);
    }
}
