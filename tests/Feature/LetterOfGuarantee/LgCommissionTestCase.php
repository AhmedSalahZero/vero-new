<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\Company;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitutionAccount;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\User;
use App\Services\Api\LetterOfGuaranteeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Fixtures\Odoo\FakeLetterOfGuaranteeService;
use Tests\TestCase;

/**
 * * أساس تستات عمولة خطاب الضمان
 *
 * * بيشتغل على قاعدة التستات الافتراضية (property_managements_test) اللي
 * * بتبدأ فاضية ، و كل تست بيبني الداتا بتاعته و بترجع في الآخر
 * * (DatabaseTransactions). أودو متبدّل بـ FakeLetterOfGuaranteeService
 */
abstract class LgCommissionTestCase extends TestCase
{
    use DatabaseTransactions;

    protected Company $company;

    protected FinancialInstitutionAccount $account;

    protected User $user;

    protected int $bankId;

    protected int $partnerId;

    protected FakeLetterOfGuaranteeService $odoo;

    /** ROUTING_LOCALE لازم يتظبط قبل ما التطبيق يقوم */
    public function createApplication()
    {
        putenv('ROUTING_LOCALE=en');
        $_ENV['ROUTING_LOCALE'] = 'en';
        $_SERVER['ROUTING_LOCALE'] = 'en';

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        putenv('ROUTING_LOCALE');
        unset($_ENV['ROUTING_LOCALE'], $_SERVER['ROUTING_LOCALE']);

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->odoo = new FakeLetterOfGuaranteeService();
        $this->app->bind(LetterOfGuaranteeService::class, fn () => $this->odoo);

        $this->seedReferenceData();
        $this->buildCompany(withOdoo: true);
        $this->user = $this->makeUser(withOdooCredentials: true);
        $this->actingAs($this->user);
    }

    /* ───────────────────────── fixtures ───────────────────────── */

    private function seedReferenceData(): void
    {
        if (! DB::table('account_types')->where('id', 27)->exists()) {
            DB::table('account_types')->insert([
                'id' => 27,
                'name_en' => 'Current Account',
                'name_ar' => 'الحساب الجاري',
                'type' => 'debit',
                'slug' => 'current-account',
                'model_name' => 'FinancialInstitutionAccount',
            ]);
        }
        if (! DB::table('currencies')->where('name', 'EGP')->exists()) {
            DB::table('currencies')->insert(['name' => 'EGP', 'odoo_id' => 74]);
        }
    }

    protected function buildCompany(bool $withOdoo): void
    {
        $companyId = (int) DB::table('companies')->insertGetId([
            'name' => json_encode(['en' => 'LG Commission Test Co', 'ar' => 'LG Commission Test Co']),
            'main_functional_currency' => 'EGP',
            'odoo_db_url' => $withOdoo ? 'https://odoo.invalid' : null,
            'odoo_db_name' => $withOdoo ? 'fake-db' : null,
            'odoo_integration_start_date' => '2025-01-01',
        ]);
        DB::table('company_systems')->insert(['company_id' => $companyId, 'system_name' => CASH_VERO]);

        if ($withOdoo) {
            $settings = ['company_id' => $companyId, 'letter_of_guarantee_commission_fees_id' => 501, 'letter_of_guarantee_issuance_fees_id' => 502];
            foreach (['advanced_lg_cash_cover', 'bid_lg_cash_cover', 'cheques_payable', 'cheques_receivable', 'deferred_lc_cash_cover', 'dividend_payable_account', 'employee_loans_account', 'final_lg_cash_cover', 'insurance_from_account', 'insurance_to_account', 'interest_revenue', 'liquidity_transfer_account', 'performance_lg_cash_cover', 'shareholder_account', 'sight_lc_cash_cover'] as $prefix) {
                $settings[$prefix.'_code'] = '0';
                $settings[$prefix.'_id'] = 0;
            }
            DB::table('odoo_settings')->insert($settings);
        }

        $this->company = Company::findOrFail($companyId);

        $this->bankId = (int) DB::table('financial_institutions')->insertGetId([
            'company_id' => $companyId,
            'type' => 'bank',
            'name' => 'Test Bank',
            'created_at' => now(),
            'updated_at' => now(),
            'updated_by' => 0,
        ]);

        $this->account = FinancialInstitutionAccount::create([
            'company_id' => $companyId,
            'financial_institution_id' => $this->bankId,
            'account_number' => 'LG-COMMISSION-'.uniqid(),
            'currency' => 'EGP',
            'balance_amount' => 0,
            'balance_date' => '2024-01-01',
            'exchange_rate' => 1,
            'is_active' => 1,
            'odoo_id' => 301,
            'journal_id' => 302,
        ]);

        $this->partnerId = (int) DB::table('partners')->insertGetId([
            'company_id' => $companyId,
            'name' => 'Beneficiary',
            'is_customer' => 1,
            'odoo_id' => 401,
        ]);
    }

    protected function makeUser(bool $withOdooCredentials): User
    {
        /** @var User $user */
        $user = User::create([
            'name' => 'LG Commission '.uniqid(),
            'email' => 'lg-commission-'.uniqid().'@example.test',
            'password' => bcrypt('secret-for-tests'),
            'company_id' => $this->company->id,
        ]);
        if ($withOdooCredentials) {
            // odoo_id متسجل عشان AuthTrait مايعملش authenticate
            $user->forceFill(['odoo_username' => 'tester', 'odoo_db_password' => 'secret', 'odoo_id' => 7])->save();
        }
        $user->assignRole('company-admin');
        $user->companies()->attach($this->company->id);
        $user->load('companies', 'roles');

        return $user;
    }

    protected function makeLg(array $attributes = []): LetterOfGuaranteeIssuance
    {
        $id = (int) DB::table('letter_of_guarantee_issuances')->insertGetId(array_merge([
            'company_id' => $this->company->id,
            'partner_id' => $this->partnerId,
            'financial_institution_id' => $this->bankId,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
            'lg_code' => 'LG-'.uniqid(),
            'transaction_name' => 'Commission Test',
            'lg_type' => 'final-lgs',
            'category_name' => LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'status' => LetterOfGuaranteeIssuance::RUNNING,
            'issuance_date' => '2026-01-10',
            'renewal_date' => '2027-01-10',
            'lg_duration_months' => 12,
            'lg_amount' => 1000000,
            'lg_currency' => 'EGP',
            'lg_commission_rate' => 0.5,
            'lg_commission_amount' => 5000,
            'min_lg_commission_fees' => 0,
            'lg_commission_interval' => 'quarterly',
            'issuance_fees' => 0,
            'lg_fees_and_commission_account_type' => 27,
            'lg_fees_and_commission_account_id' => $this->account->id,
        ], $attributes));

        return LetterOfGuaranteeIssuance::findOrFail($id);
    }

    /**
     * * بيبني صفوف العمولة بالكود الحقيقي (HasCommissionStatements)
     */
    protected function storeCommissionRows(LetterOfGuaranteeIssuance $lg, ?int $renewalHistoryId = null, ?string $fromDate = null, ?int $durationMonths = null): void
    {
        $months = $durationMonths ?? (int) $lg->lg_duration_months;
        $lg->storeCommissionAmountCreditBankStatement(
            (string) $lg->getLgCommissionInterval(),
            (int) ceil($months / 3),
            $fromDate ?? $lg->getIssuanceDate(),
            $this->account->getOpeningBalanceDate(),
            max((float) $lg->getMinLgCommissionFees(), (float) $lg->getLgCommissionAmount()),
            $this->account->id,
            'Commission Test',
            $lg->getLgType(),
            $lg->isOpeningBalance(),
            $renewalHistoryId
        );
    }

    /**
     * @return Collection<int, CurrentAccountBankStatement>
     */
    protected function commissionRows(LetterOfGuaranteeIssuance $lg): Collection
    {
        return CurrentAccountBankStatement::withoutGlobalScope('only_active')
            ->where('letter_of_guarantee_issuance_id', $lg->id)
            ->where('is_commission_fees', 1)
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }
}
