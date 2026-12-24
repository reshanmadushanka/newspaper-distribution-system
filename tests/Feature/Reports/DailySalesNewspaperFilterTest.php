<?php

namespace Tests\Feature\Reports;

use App\Domain\Invoices\Models\Invoice;
use App\Domain\Invoices\Services\InvoiceService;
use App\Domain\Newspapers\Models\Newspaper;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DailySalesNewspaperFilterTest extends TestCase
{
    private const FROM = '2026-10-01';
    private const TO = '2026-10-31';

    private InvoiceService $service;
    private Newspaper $bilindu;
    private Newspaper $other;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());

        // Several other migrations use PostgreSQL-only SQL, so run only the ones needed here.
        $this->artisan('migrate', ['--path' => array_map(
            fn (string $name) => "database/migrations/{$name}.php",
            [
                '0001_01_01_000000_create_users_table',
                '2026_05_06_000001_create_permission_tables',
                '2026_05_06_125246_create_shops_table',
                '2026_05_07_000001_create_newspapers_and_prices_tables',
                '2026_05_07_131129_add_price_columns_to_newspapers_table',
                '2026_05_08_063933_create_invoices_table',
                '2026_05_08_064008_create_invoice_items_table',
                '2026_05_08_072015_remove_newspaper_prices_table',
                '2026_05_12_000001_create_newspaper_prices_table',
                '2026_05_12_000002_add_price_id_to_invoice_items_table',
                '2026_05_13_000001_add_return_fields_to_invoice_items_table',
                '2026_05_16_174134_add_locale_to_users_table',
                '2026_05_23_000001_add_invoice_type_to_invoices_table',
            ]
        )])->assertSuccessful();

        $this->service = app(InvoiceService::class);
        $this->bilindu = $this->newspaper('Bilindu');
        $this->other = $this->newspaper('Other Paper');

        $user = $this->user = User::factory()->create();
        $shopA = Shop::create(['name' => 'Shop A']);
        $shopB = Shop::create(['name' => 'Shop B']);
        $shopC = Shop::create(['name' => 'Shop C']);

        // Totals differ from the item sum so the unfiltered report is seen to keep using them.
        $this->invoice($user, $shopA, '2026-10-05', 1450, [[$this->bilindu, 10, 100, 2], [$this->other, 10, 50, 1]]);
        $this->invoice($user, $shopA, '2026-10-12', 500, [[$this->bilindu, 5, 100, 0]]);
        $this->invoice($user, $shopB, '2026-10-05', 1300, [[$this->bilindu, 3, 100, 0], [$this->other, 20, 50, 0]]);
        $this->invoice($user, $shopC, '2026-10-05', 200, [[$this->other, 4, 50, 0]]);
        $this->invoice($user, $shopA, '2026-11-01', 900, [[$this->bilindu, 9, 100, 0]]);
    }

    public function test_by_shop_report_counts_only_the_selected_newspaper(): void
    {
        $report = $this->service->getByShopReport(self::FROM, self::TO, newspaperId: $this->bilindu->id);

        $shops = collect($report['by_shop'])->keyBy('shop_name');
        $this->assertEqualsCanonicalizing(['Shop A', 'Shop B'], $shops->keys()->all());

        // Returned copies are not deducted.
        $this->assertEquals(15, $shops['Shop A']['quantity']);
        $this->assertEquals(1500, $shops['Shop A']['total_revenue']);
        $this->assertEquals(3, $shops['Shop B']['quantity']);
        $this->assertEquals(300, $shops['Shop B']['total_revenue']);

        $this->assertSame(3, $report['summary']['total_invoices']);
    }

    public function test_by_shop_totals_match_by_newspaper_totals(): void
    {
        $byShop = $this->service->getByShopReport(self::FROM, self::TO, newspaperId: $this->bilindu->id);
        $byNewspaper = $this->service->getByNewspaperReport(self::FROM, self::TO, newspaperId: $this->bilindu->id);

        foreach (['total_quantity', 'total_revenue'] as $key) {
            $this->assertEquals($byNewspaper['summary'][$key], $byShop['summary'][$key], $key);
        }
    }

    public function test_invoice_list_counts_only_the_selected_newspaper(): void
    {
        $report = $this->service->getInvoiceListReport(self::FROM, self::TO, newspaperId: $this->bilindu->id);

        $this->assertEquals([10, 3, 5], array_column($report['invoices'], 'items_count'));
        $this->assertEquals([1000, 300, 500], array_column($report['invoices'], 'total_amount'));
        $this->assertEquals(18, $report['summary']['total_quantity']);
        $this->assertEquals(1800, $report['summary']['total_revenue']);
    }

    public function test_reports_without_a_newspaper_keep_using_invoice_totals(): void
    {
        $byShop = $this->service->getByShopReport(self::FROM, self::TO);
        $list = $this->service->getInvoiceListReport(self::FROM, self::TO);

        foreach ([$byShop, $list] as $report) {
            $this->assertSame(4, $report['summary']['total_invoices']);
            $this->assertEquals(52, $report['summary']['total_quantity']);
            $this->assertEquals(3450, $report['summary']['total_revenue']);
        }
    }

    public function test_old_links_ignore_the_removed_filters(): void
    {
        $this->withoutVite();
        Permission::create(['name' => 'view daily sales', 'guard_name' => 'web']);
        $this->user->givePermissionTo('view daily sales');

        // All invoices here are daily, so a filter that still applied would return none.
        $query = http_build_query([
            'date_from' => self::FROM,
            'date_to' => self::TO,
            'newspaper_id' => $this->bilindu->id,
            'invoice_type' => 'monthly',
            'show_profit' => 1,
        ]);

        $this->actingAs($this->user)
            ->get("/admin/reports/daily-sales?{$query}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Reports/DailySales')
                ->where('shopReport.summary', ['total_invoices' => 3, 'total_revenue' => 1800, 'total_quantity' => 18])
                ->where('invoiceReport.summary', ['total_invoices' => 3, 'total_quantity' => 18, 'total_revenue' => 1800])
                ->missing('filters.invoice_type')
                ->missing('filters.show_profit'));

        foreach (['by-shop', 'by-newspaper', 'by-invoice'] as $type) {
            $this->get("/admin/reports/daily-sales/pdf?report_type={$type}&{$query}")
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        }
    }

    private function newspaper(string $name): Newspaper
    {
        return Newspaper::create([
            'name' => $name,
            'frequency' => 'daily',
            'status' => 'active',
        ]);
    }

    /** @param array<array{Newspaper, int, float, int}> $items newspaper, quantity, unit price, returned */
    private function invoice(User $user, Shop $shop, string $date, float $total, array $items): void
    {
        $invoice = Invoice::create([
            'invoice_date' => $date,
            'shop_id' => $shop->id,
            'created_by' => $user->id,
            'total_amount' => $total,
        ]);

        foreach ($items as [$newspaper, $quantity, $unitPrice, $returned]) {
            $invoice->items()->create([
                'newspaper_id' => $newspaper->id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $quantity * $unitPrice,
                'return_quantity' => $returned,
                'return_total_price' => $returned * $unitPrice,
            ]);
        }
    }
}
