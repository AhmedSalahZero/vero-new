<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use App\Models\CompanySystem;
use App\Models\FinancialInstitution;
use App\Models\MoneyPayment;
use App\Models\MoneyReceived;
use App\Models\Partner;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * "Due After Days" on the cheques in safe and the payable cheques lists counts from today
 * to the due date, so it goes down every day. A cheque past its due date shows how many
 * days late it is, and a paid payable cheque shows "-".
 *
 * Every row is written inside a transaction that is rolled back.
 * Run with SMOKE_DB=cashvero_test_source, never against veroanalysis.
 */
class DueAfterDaysFromTodayTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    private User $user;

    private int $bankId;

    public function createApplication()
    {
        // The Arabic test opens the /ar/ screens: the locale prefix is fixed while the app boots.
        $locale = str_contains($this->name(), 'arabic') ? 'ar' : 'en';
        putenv('ROUTING_LOCALE='.$locale);
        $_ENV['ROUTING_LOCALE'] = $locale;
        $_SERVER['ROUTING_LOCALE'] = $locale;

        return parent::createApplication();
    }

    protected function setUpTraits()
    {
        config(['database.connections.mysql.database' => env('SMOKE_DB', 'veroanalysisb_dev')]);
        DB::purge('mysql');

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection('mysql')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Test database not reachable: '.$e->getMessage());
        }

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        // Afternoon on purpose: the time of day must not change the count.
        Carbon::setTestNow('2026-12-09 15:30:00');

        $this->company = Company::create(['name' => ['en' => 'Due Days Co', 'ar' => 'Due Days Co']]);
        CompanySystem::create(['company_id' => $this->company->id, 'system_name' => CASH_VERO]);
        $this->company = $this->company->fresh('systems');

        $bankId = DB::table('banks')->insertGetId(['name_en' => 'Due Days Bank', 'name_ar' => 'Due Days Bank', 'view_name' => 'Due Days Bank']);
        $this->bankId = DB::table('financial_institutions')->insertGetId([
            'type' => 'bank',
            'bank_id' => $bankId,
            'company_id' => $this->company->id,
            'updated_by' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->user = User::create([
            'name' => 'Due Days '.uniqid(),
            'email' => 'due-days-'.uniqid().'@example.test',
            'password' => bcrypt('secret-for-tests'),
            'company_id' => $this->company->id,
        ]);
        // The test database may hold no roles or permissions: made here, rolled back after.
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('user', 'web'));
        foreach (['view money received', 'view supplier payment'] as $permission) {
            $this->user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web'));
        }
        $this->user->companies()->attach($this->company->id);
        $this->user->load('roles', 'permissions', 'companies');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('ROUTING_LOCALE');
        unset($_ENV['ROUTING_LOCALE'], $_SERVER['ROUTING_LOCALE']);
        parent::tearDown();
    }

    public function test_cheques_in_safe_count_the_days_from_today(): void
    {
        $this->receivedCheque('DUE-NOT-YET', receivedOn: '2026-12-07', dueOn: '2027-01-01');
        $this->receivedCheque('DUE-TODAY', receivedOn: '2026-12-01', dueOn: '2026-12-09');
        $this->receivedCheque('DUE-LATE', receivedOn: '2026-11-20', dueOn: '2026-12-02');
        $this->receivedCheque('DUE-ONE-DAY-LATE', receivedOn: '2026-11-20', dueOn: '2026-12-08');

        $page = $this->page('view.money.receive', MoneyReceived::CHEQUE);

        $this->assertSame('23', $this->dueAfterDays($page, 'DUE-NOT-YET'), 'from today, not from the receiving date (that gave 25)');
        $this->assertSame('0', $this->dueAfterDays($page, 'DUE-TODAY'));
        $this->assertSame('Overdue by 7 days', $this->dueAfterDays($page, 'DUE-LATE'));
        $this->assertSame('Overdue by 1 day', $this->dueAfterDays($page, 'DUE-ONE-DAY-LATE'));
    }

    public function test_payable_cheques_count_the_days_from_today_and_a_paid_one_shows_a_dash(): void
    {
        $this->payableCheque('PAY-NOT-YET', deliveredOn: '2026-12-07', dueOn: '2027-01-01');
        $this->payableCheque('PAY-LATE', deliveredOn: '2026-11-20', dueOn: '2026-12-02');
        $this->payableCheque('PAY-PAID', deliveredOn: '2026-10-20', dueOn: '2026-11-01', status: 'paid');

        $page = $this->page('view.money.payment', MoneyPayment::PAYABLE_CHEQUE);

        $this->assertSame('23', $this->dueAfterDays($page, 'PAY-NOT-YET'), 'from today, not from the delivery date (that gave 25)');
        $this->assertSame('Overdue by 7 days', $this->dueAfterDays($page, 'PAY-LATE'));
        $this->assertSame('-', $this->dueAfterDays($page, 'PAY-PAID'));
    }

    public function test_the_late_text_is_in_arabic_on_the_arabic_screen(): void
    {
        // The noun follows the number, as in formal Arabic: 1, 2, 3-10, 11-99, 100.
        $expected = [
            '2026-12-08' => 'متأخر يومًا واحدًا',
            '2026-12-07' => 'متأخر يومين',
            '2026-12-02' => 'متأخر 7 أيام',
            '2026-11-24' => 'متأخر 15 يومًا',
            '2026-08-31' => 'متأخر 100 يوم',
            '2026-08-11' => 'متأخر 120 يومًا',
        ];
        foreach (array_keys($expected) as $dueOn) {
            $this->receivedCheque('DUE-AR-'.$dueOn, receivedOn: '2026-01-01', dueOn: $dueOn);
        }
        $this->payableCheque('PAY-LATE-AR', deliveredOn: '2026-11-20', dueOn: '2026-12-02');

        $this->assertStringStartsWith('/ar/', parse_url(route('view.money.receive', ['company' => $this->company->id]), PHP_URL_PATH));
        $page = $this->page('view.money.receive', MoneyReceived::CHEQUE);
        foreach ($expected as $dueOn => $text) {
            $this->assertSame($text, $this->dueAfterDays($page, 'DUE-AR-'.$dueOn), 'due on '.$dueOn);
        }
        $this->assertSame('متأخر 7 أيام', $this->dueAfterDays($this->page('view.money.payment', MoneyPayment::PAYABLE_CHEQUE), 'PAY-LATE-AR'));
    }

    private function page(string $route, string $tab): string
    {
        app()->forgetInstance(Company::class);
        // AppServiceProvider shares the company from the URL while the app boots, which in a
        // test is before the request: share it the same way here.
        \Illuminate\Support\Facades\View::share('company', $this->company);

        return $this->actingAs($this->user)
            ->get(route($route, ['company' => $this->company->id, 'active' => $tab]))
            ->assertOk()
            ->getContent();
    }

    /** The "Due After Days" cell of the row that shows this cheque number: the cell after the due date. */
    private function dueAfterDays(string $page, string $chequeNumber): string
    {
        $this->assertSame(1, preg_match('#<tr>(?:(?!</tr>).)*?<td>'.preg_quote($chequeNumber, '#').'</td>(?:(?!</tr>).)*</tr>#s', $page, $row), 'no row for '.$chequeNumber);
        $this->assertSame(1, preg_match('#<td class="text-nowrap">\d\d-\d\d-\d{4}</td>\s*<td class="text-nowrap">([^<]*)</td>#s', $this->afterNumber($row[0], $chequeNumber), $cell), 'no due after days cell for '.$chequeNumber);

        return trim($cell[1]);
    }

    private function afterNumber(string $row, string $chequeNumber): string
    {
        return substr($row, strpos($row, '<td>'.$chequeNumber.'</td>'));
    }

    private function receivedCheque(string $number, string $receivedOn, string $dueOn): int
    {
        $customer = Partner::create(['company_id' => $this->company->id, 'name' => 'Due Days Customer '.uniqid(), 'is_customer' => 1]);
        $moneyId = DB::table('money_received')->insertGetId([
            'company_id' => $this->company->id,
            'partner_id' => $customer->id,
            'type' => MoneyReceived::CHEQUE,
            'receiving_date' => $receivedOn,
            'received_amount' => 1000,
            'currency' => 'EGP',
            'receiving_currency' => 'EGP',
        ]);
        DB::table('cheques')->insert([
            'money_received_id' => $moneyId,
            'company_id' => $this->company->id,
            'cheque_number' => $number,
            'status' => 'in-safe',
            'drawee_bank_id' => FinancialInstitution::find($this->bankId)->bank_id,
            'account_type' => 'current',
            'due_date' => $dueOn,
        ]);

        return $moneyId;
    }

    private function payableCheque(string $number, string $deliveredOn, string $dueOn, string $status = 'pending'): int
    {
        $supplier = Partner::create(['company_id' => $this->company->id, 'name' => 'Due Days Supplier '.uniqid(), 'is_supplier' => 1]);
        $moneyId = DB::table('money_payments')->insertGetId([
            'company_id' => $this->company->id,
            'partner_id' => $supplier->id,
            'type' => MoneyPayment::PAYABLE_CHEQUE,
            'delivery_date' => $deliveredOn,
            'paid_amount' => 1000,
            'currency' => 'EGP',
            'payment_currency' => 'EGP',
        ]);
        DB::table('payable_cheques')->insert([
            'money_payment_id' => $moneyId,
            'company_id' => $this->company->id,
            'cheque_number' => $number,
            'status' => $status,
            'delivery_bank_id' => $this->bankId,
            'account_type' => 'current',
            'due_date' => $dueOn,
        ]);

        return $moneyId;
    }
}
