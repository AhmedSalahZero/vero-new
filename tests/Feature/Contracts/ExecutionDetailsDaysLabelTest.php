<?php

namespace Tests\Feature\Contracts;

use App\Http\Middleware\CashManagementMiddleware;
use App\Http\Middleware\CheckIfAccountExpired;
use App\Models\Company;
use App\Models\CompanySystem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The days column of the Execution Details popup counts until the money
 * moves. On a customer contract the company collects it, on a supplier
 * contract the company pays it, so the column name follows the type.
 */
class ExecutionDetailsDaysLabelTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    protected function setUpTraits()
    {
        config(['database.connections.mysql.database' => env('SMOKE_DB', 'veroanalysis')]);
        DB::purge('mysql');

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection('mysql')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Development database not reachable: '.$e->getMessage());
        }

        $this->company = Company::create(['name' => ['en' => 'Days Label Co', 'ar' => 'Days Label Co']]);
        CompanySystem::create(['company_id' => $this->company->id, 'system_name' => CASH_VERO]);
        $this->company = $this->company->fresh('systems');

        /** @var User $user */
        $user = User::create([
            'name' => 'Days Label '.uniqid(),
            'email' => 'days-label-'.uniqid().'@example.test',
            'password' => bcrypt('secret-for-tests'),
            'company_id' => $this->company->id,
        ]);
        $user->assignRole('user');
        $user->companies()->attach($this->company->id);
        $user->load('roles', 'permissions', 'companies');
        app()->forgetInstance(Company::class);
        $this->actingAs($user);
    }

    private function createPage(string $type): string
    {
        return $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
            CheckIfAccountExpired::class,
            CashManagementMiddleware::class,
        ])
            ->get(route('contracts.create', ['company' => $this->company->id, 'type' => $type]))
            ->assertOk()
            ->getContent();
    }

    public function test_a_supplier_contract_names_the_column_payment_days(): void
    {
        $page = $this->createPage('Supplier');

        $this->assertStringContainsString('<th class="text-center">Payment Days</th>', $page);
        $this->assertStringNotContainsString('<th class="text-center">Collection Days</th>', $page);
    }

    public function test_a_customer_contract_keeps_the_column_collection_days(): void
    {
        $page = $this->createPage('Customer');

        $this->assertStringContainsString('<th class="text-center">Collection Days</th>', $page);
        $this->assertStringNotContainsString('<th class="text-center">Payment Days</th>', $page);
    }
}
